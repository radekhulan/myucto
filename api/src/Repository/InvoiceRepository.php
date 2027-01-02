<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\ItemPostingAccounts;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Invoice\CzkRecap;
use MyInvoice\Service\Invoice\InvoiceCalendar;
use MyInvoice\Service\Invoice\InvoiceRounding;
use MyInvoice\Service\Invoice\InvoiceCalculator;
use MyInvoice\Service\Invoice\InvoiceHeaderDiscount;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\InvoiceTexts;
use MyInvoice\Service\Invoice\OverduePolicy;
use MyInvoice\Service\Invoice\TimeBilling;
use MyInvoice\Service\Report\VatLedgerService;
use MyInvoice\Service\SalesQuote\QuoteInvoiceOrigin;
use MyInvoice\Support\PaymentMethods;
use MyInvoice\Service\Accounting\Bulk\BulkTransaction;
use MyInvoice\Service\DocumentList\DocumentListInsights;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use PDO;
use MyInvoice\Support\Sql\AdvanceDrawSql;
use MyInvoice\Support\Sql\AdvanceSettledSql;
use MyInvoice\Support\Sql\RetentionSql;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;
use MyInvoice\Support\Sql\NothingToPostSql;


/**
 * CRUD pro faktury + položky + listing s grupováním po měsících (DUZP).
 *
 * Konvence řazení/grupování:
 *   "month bucket" = COALESCE(tax_date, issue_date) → "YYYY-MM"
 *   pro proformu (tax_date NULL) tedy padá na issue_date
 */
final class InvoiceRepository
{
    private function gatewayNameSql(): string
    {
        if (!$this->db->hasColumn('supplier', 'payment_gateway_name')) {
            return 'NULL AS payment_gateway_name';
        }
        return "CASE WHEN i.payment_method = 'card_online' THEN
                    CASE WHEN i.status = 'draft' THEN (SELECT s.payment_gateway_name FROM supplier s WHERE s.id = i.supplier_id)
                         ELSE JSON_VALUE(i.supplier_snapshot, '$.payment_gateway_name') END
                END AS payment_gateway_name";
    }

    /**
     * Jednotka řádku, který klíč `unit` vůbec nepošle (nebo pošle null). Sdílí ji
     * kontrola desetinných míst ({@see \MyInvoice\Service\Codebook\UnitPrecision}),
     * aby kontrolovala tutéž jednotku, se kterou se řádek uloží.
     */
    public const DEFAULT_ITEM_UNIT = 'ks';

    public function __construct(
        private readonly Connection $db,
        private readonly TaxConstantsRepository $taxConstants,
        private readonly OverduePolicy $overduePolicy,
    ) {}

    /**
     * Cache existence sloupce income_tax_exempt (migrace 0087). Instalace nasazená
     * s kódem ≥ v4.9.3, ale pozadu s migracemi, sloupce nemá → bez této detekce
     * by každé uložení faktury spadlo na PDOException. S detekcí se faktura uloží
     * (jen bez příznaku osvobození), dokud migrace 0087 neproběhne.
     */
    private ?bool $hasIncomeTaxExempt = null;

    private function supportsIncomeTaxExempt(): bool
    {
        if ($this->hasIncomeTaxExempt === null) {
            $col = $this->db->pdo()->query("SHOW COLUMNS FROM invoices LIKE 'income_tax_exempt'")->fetch();
            $this->hasIncomeTaxExempt = $col !== false;
        }
        return $this->hasIncomeTaxExempt;
    }

    /**
     * Cache existence sloupce auto_send_reminders (migrace 0088). Stejná obrana jako
     * u income_tax_exempt — instalace s kódem, ale pozadu s migrací sloupec nemá;
     * bez detekce by uložení faktury spadlo. Výchozí chování (upomínky zapnuté) drží
     * DB default 1, takže vynechání sloupce při INSERT/UPDATE nic nerozbije.
     */
    private ?bool $hasAutoSendReminders = null;

    private function supportsAutoSendReminders(): bool
    {
        if ($this->hasAutoSendReminders === null) {
            $col = $this->db->pdo()->query("SHOW COLUMNS FROM invoices LIKE 'auto_send_reminders'")->fetch();
            $this->hasAutoSendReminders = $col !== false;
        }
        return $this->hasAutoSendReminders;
    }

    /**
     * Cache existence sloupce is_simplified (migrace 1170, § 30 ZDPH). Stejná obrana jako
     * u income_tax_exempt: instalace pozadu s migrací sloupec nemá a bez detekce by
     * každé uložení faktury spadlo. Bez sloupce se doklad uloží jako běžný — příznak je
     * úleva od náležitostí, jeho absence tedy nic nerozbije.
     */
    private ?bool $hasSimplified = null;

    private function supportsSimplified(): bool
    {
        if ($this->hasSimplified === null) {
            $col = $this->db->pdo()->query("SHOW COLUMNS FROM invoices LIKE 'is_simplified'")->fetch();
            $this->hasSimplified = $col !== false;
        }
        return $this->hasSimplified;
    }

    /**
     * Volba „netisknout odběratele" na zjednodušeném dokladu (migrace 2037). Bez sloupce
     * se odběratel tiskne jako dosud.
     */
    private function supportsHideCustomer(): bool
    {
        return $this->db->hasColumn('invoices', 'hide_customer_on_pdf');
    }

    /**
     * Výchozí hodnota volby pro nový doklad: platí jen pro zjednodušený doklad a bere se
     * z nastavení firmy, pokud ji volající neposlal sám.
     *
     * @param array<string,mixed> $data
     */
    private function hideCustomerForNewDraft(array $data, int $supplierId): int
    {
        // Běžná faktura odběratele nést musí (§ 29), volba se u ní neukládá.
        if (empty($data['is_simplified'])) {
            return 0;
        }
        if (array_key_exists('hide_customer_on_pdf', $data)) {
            return !empty($data['hide_customer_on_pdf']) ? 1 : 0;
        }
        if (!$this->db->hasColumn('supplier', 'simplified_hide_customer_default')) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare('SELECT simplified_hide_customer_default FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return (int) (bool) $stmt->fetchColumn();
    }

    /**
     * Cache existence sloupce price_level_id (migrace 1880, cenová hladina dokladu). Bez
     * sloupce se doklad uloží bez hladiny; ceny řádků jsou uložené samostatně, hladina
     * je jen pomůcka pro nacenění v editoru.
     */
    private ?bool $hasPriceLevel = null;

    /** Popis faktury (migrace 2479, #522); guard pro instalace pozadu s migrací. */
    private ?bool $hasInvoiceDescription = null;

    public function supportsInvoiceDescription(): bool
    {
        if ($this->hasInvoiceDescription === null) {
            $this->hasInvoiceDescription = $this->db->hasColumn('invoices', 'invoice_description');
        }
        return $this->hasInvoiceDescription;
    }

    /** Interní poznámka (migrace 2479, #389); guard pro instalace pozadu s migrací. */
    private ?bool $hasInternalNote = null;

    public function supportsInternalNote(): bool
    {
        if ($this->hasInternalNote === null) {
            $this->hasInternalNote = $this->db->hasColumn('invoices', 'internal_note');
        }
        return $this->hasInternalNote;
    }

    private function supportsPriceLevel(): bool
    {
        if ($this->hasPriceLevel === null) {
            $this->hasPriceLevel = $this->db->hasColumn('invoices', 'price_level_id');
        }
        return $this->hasPriceLevel;
    }

    private static function normalizePriceLevelId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private ?bool $hasOssItemColumns = null;

    private ?bool $hasItemTracking = null;

    private ?bool $hasRecyclingFees = null;

    private ?bool $hasLineDiscount = null;

    /** Stabilní vazby pásmového účtování; běžné položky fungují i před příslušnou migrací. */
    public function supportsWorkReportBilling(): bool
    {
        return $this->db->hasColumn('invoice_items', 'linked_work_report_id')
            && $this->db->hasColumn('invoice_items', 'work_report_billing_key');
    }

    /** Ceníková cena a sleva řádku (migrace 2035); starší instance je nemají. */
    private function supportsLineDiscount(): bool
    {
        if ($this->hasLineDiscount === null) {
            $this->hasLineDiscount = $this->db->hasColumn('invoice_items', \MyInvoice\Service\Invoice\LineDiscount::LIST_COLUMN);
        }
        return $this->hasLineDiscount;
    }

    private ?bool $hasManualPrice = null;

    /** Záloha čerpaná odpočtovým řádkem (migrace 2298); starší instance sloupec nemají. */
    private ?bool $hasAdvanceDraw = null;

    private function supportsAdvanceDraw(): bool
    {
        return $this->hasAdvanceDraw ??= $this->db->hasColumn('invoice_items', 'advance_invoice_id');
    }

    /** Příznak „cenu zadá člověk" (migrace 2274); starší instance ho nemají. */
    private function supportsManualPrice(): bool
    {
        return $this->hasManualPrice ??= $this->db->hasColumn('invoice_items', 'manual_price');
    }

    /** Sloupec výběru sériových čísel a šarží na řádku (migrace 2016); starší instance ho nemají. */
    /** Řádky recyklačního příspěvku (2408): typ poplatku, vazba na řádek zboží, snímek sazby. */
    private function supportsRecyclingFees(): bool
    {
        if ($this->hasRecyclingFees === null) {
            $this->hasRecyclingFees = $this->db->hasColumn('invoice_items', 'fee_type_id');
        }
        return $this->hasRecyclingFees;
    }

    private function supportsItemTracking(): bool
    {
        if ($this->hasItemTracking === null) {
            $this->hasItemTracking = $this->db->hasColumn('invoice_items', 'tracking_json');
        }
        return $this->hasItemTracking;
    }

    private function supportsOssItemColumns(): bool
    {
        if ($this->hasOssItemColumns === null) {
            $this->hasOssItemColumns = $this->db->hasColumn('invoice_items', 'oss_applicable');
        }
        return $this->hasOssItemColumns;
    }

    private ?bool $hasOssManualReview = null;

    /**
     * Guard pro `oss_needs_manual_review` je VLASTNÍ, ne společný se zbytkem OSS sloupců:
     * mezi migracemi 0137 (základ OSS) a 1293 (příznak) je řada verzí, takže instance
     * s OSS schématem a bez příznaku je běžný stav, ne teoretický. Shodně s
     * {@see \MyInvoice\Service\Import\InvoiceImportService::insertItems()} — import
     * i uložení dokladu zapisují do týchž sloupců a nesmí se rozejít v tom, kdy je vidí.
     */
    private function supportsOssManualReview(): bool
    {
        if ($this->hasOssManualReview === null) {
            $this->hasOssManualReview = $this->supportsOssItemColumns()
                && $this->db->hasColumn('invoice_items', 'oss_needs_manual_review');
        }
        return $this->hasOssManualReview;
    }

    /**
     * Detail faktury podle PK. Vlastnictví se ověřuje v Action vrstvě
     * (SupplierGuard::owns nad vráceným řádkem) — tady jde jen o read-back.
     *
     * Druhá vrstva proti BOLA (security report 2026-08, R2 b): JOINy na klienta,
     * projekt a kategorii tržby jsou kotvené na `i.supplier_id`, takže i kdyby
     * v řádku uvízl cizí FK (starší data, chybějící guard v nějaké Action), cizí
     * popisky se do odpovědi nedostanou. `projects` vlastní `supplier_id` NEMÁ —
     * scope se odvozuje přes `clients.supplier_id` (FK fk_proj_client), proto
     * EXISTS místo prostého AND.
     *
     * `currencies` je schválně ve DVOU JOINech, ne v jednom scoped:
     *   - `cur` (nescoped) dodává identitu měny — kód, symbol, počet desetinných
     *     míst. Bez nich doklad nespočítáš ani nevykreslíš a podle BOLA sweepu
     *     (§3) je to údaj bez citlivosti (ISO kód měny).
     *   - `curown` (scoped na `i.supplier_id`) dodává BANKOVNÍ ÚDAJE, které na
     *     témže řádku `currencies` leží. Ty citlivé jsou — a při rozpadlé vazbě
     *     se vrátí NULL místo účtu cizí firmy.
     * Kdyby byl scoped rovnou `cur`, celý doklad by při rozpadlé vazbě zmizel
     * (404) — a testovací fixtures napříč repem legitimně staví izolovaného
     * dodavatele nad sdílený řádek měny. Rozpad vazby má zhasnout bankovní údaje,
     * ne celý doklad.
     */
    public function find(int $id, bool $includeImportedCzk = false): ?array
    {
        $pdo = $this->db->pdo();

        $stmt = $pdo->prepare(
            'SELECT i.*, ' . $this->gatewayNameSql() . ',
                    c.company_name AS client_company_name, c.main_email AS client_main_email,
                    c.ic AS client_ic, c.dic AS client_dic, c.is_vat_payer AS client_current_is_vat_payer,
                    c.language AS client_language,
                    c.reverse_charge AS client_reverse_charge, c.is_walk_in AS client_is_walk_in,
                    c.simplified_only AS client_simplified_only,
                    u.name AS created_by_name,
                    p.name AS project_name, p.hourly_rate AS project_hourly_rate,
                    p.billing_template_id AS project_billing_template_id,
                    p.payment_due_days AS project_payment_due_days,
                    p.project_number AS project_number, p.contract_number AS contract_number,
                    p.requires_work_report_approval AS project_requires_approval,
                    cur.code AS currency, cur.symbol AS currency_symbol, cur.decimals AS currency_decimals,
                    cur.label AS currency_label,
                    curown.account_number AS bank_account_number, curown.bank_code AS bank_code,
                    curown.bank_name AS bank_name, curown.iban AS bank_iban, curown.bic AS bank_bic,
                    rcat.label AS revenue_category_label, rcat.code AS revenue_category_code
               FROM invoices i
               JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
          LEFT JOIN users u ON u.id = i.created_by
          LEFT JOIN projects p ON p.id = i.project_id
                    AND EXISTS (SELECT 1 FROM clients pc
                                 WHERE pc.id = p.client_id AND pc.supplier_id = i.supplier_id)
               JOIN currencies cur ON cur.id = i.currency_id
          LEFT JOIN currencies curown ON curown.id = i.currency_id
                    AND curown.supplier_id = i.supplier_id
          LEFT JOIN revenue_categories rcat ON rcat.id = i.revenue_category_id
                    AND rcat.supplier_id = i.supplier_id
              WHERE i.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;

        $row = $this->castInvoice($row);
        // Odkaz ke schválení výkazu je bearer oprávnění: kdo zná token, schválí výkaz
        // za zákazníka a tím fakturu vystaví a odešle. Detail faktury čte i role jen
        // pro čtení a token se scope `read`, proto token ani jeho otisk z detailu
        // nevychází. Zákazník ho dostane e-mailem, volající request-approval
        // v odpovědi; připomínky si ho čtou vlastním dotazem.
        unset($row['approval_token'], $row['approval_receipt_hash'], $row['pdf_payment_breakdown_hash']);
        $hasImportedCzk = isset($row['import_total_with_vat_czk']);
        $row['items'] = $this->itemsFor($id, $includeImportedCzk || $hasImportedCzk);
        $row['is_zero_invoice'] = \MyInvoice\Service\Validation\InvoiceAmountPolicy::isZeroInvoice($row);
        $row['nothing_to_pay'] = $row['is_zero_invoice'] && \MyInvoice\Service\Invoice\InvoicePaidState::nothingToPay($row);
        $row['nothing_to_post'] = $row['is_zero_invoice'] && isset($this->zeroInvoicesWithoutPosting([$id])[$id]);

        // Fakturační emaily projektu (jen popisky, používané v UI hlavičce)
        if (!empty($row['project_id'])) {
            $stmt2 = $pdo->prepare(
                'SELECT email, label FROM project_billing_emails WHERE project_id = ? ORDER BY position'
            );
            $stmt2->execute([(int) $row['project_id']]);
            $row['project_billing_emails'] = $stmt2->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $row['project_billing_emails'] = [];
        }

        // VAT breakdown
        $row['vat_breakdown'] = $this->buildVatBreakdown($row['items']);
        // Sleva: discount_percent je header zdroj pravdy, discount_amount je KLADNÁ
        // magnituda slevy (= -součet záporných slevových položek item_kind='discount').
        $discountAmount = 0.0;
        foreach ($row['items'] as $it) {
            if (($it['item_kind'] ?? 'standard') === 'discount') {
                $discountAmount -= (float) $it['total_without_vat'];
            }
        }
        // Efektivní platební VS (#249): payment_variable_symbol, jinak z čísla dokladu.
        $row['payment_varsymbol'] = VariableSymbolNormalizer::forInvoicePayment($row);
        $row['totals'] = [
            'without_vat'        => $row['total_without_vat'],
            'vat'                => $row['total_vat'],
            'with_vat'           => $row['total_with_vat'],
            'rounding'           => $row['rounding'],
            'advance_paid_amount'=> $row['advance_paid_amount'],
            'amount_to_pay'      => $row['amount_to_pay'],
            'discount_percent'   => $row['discount_percent'],
            'discount_amount'    => round($discountAmount, 2),
        ];

        // CZK přepočet — jen pokud měna != CZK a faktura má zafixovaný kurz.
        // rate_date není uložené přímo na faktuře (kurz odpovídá issue_date — nebo
        // nejbližšímu dříve dostupnému dni); pro zobrazení použijeme issue_date faktury.
        if (
            !empty($row['exchange_rate'])
            && (string) ($row['currency'] ?? '') !== 'CZK'
        ) {
            $rateDate = (string) ($row['exchange_rate_date'] ?? $row['issue_date']);
            $fallback = $rateDate !== (string) $row['issue_date'];
            $row['czk_recap'] = CzkRecap::build(
                $row['vat_breakdown'],
                (float) $row['exchange_rate'],
                $rateDate,
                $fallback,
                $row['items'],
                isset($row['import_total_with_vat_czk']) ? (float) $row['import_total_with_vat_czk'] : null,
            );
        } else {
            $row['czk_recap'] = null;
        }

        // Související doklady (pro cross-link v detailu):
        //  - u proformy: vystavený daňový doklad k záloze (dítě, invoice_type='invoice')
        //  - u dokladu s parent_invoice_id: rodič (proforma / původní faktura u storna/dobropisu)
        $row['final_invoice'] = null;
        if (($row['invoice_type'] ?? '') === 'proforma') {
            // Vazba dokladu i faktura čerpající zálohu odpočtovým řádkem (AdvanceDrawSql).
            $ch = $pdo->prepare(
                'SELECT i.id, i.varsymbol, i.status FROM (' . AdvanceDrawSql::finalIds('?', '?') . ') fx
                   JOIN invoices i ON i.id = fx.id
                  ORDER BY i.id LIMIT 1'
            );
            $sid = (int) $row['supplier_id'];
            $ch->execute([$sid, $id, $id, $sid]);
            $c = $ch->fetch(PDO::FETCH_ASSOC);
            $row['final_invoice'] = $c === false ? null : [
                'id' => (int) $c['id'], 'varsymbol' => $c['varsymbol'], 'status' => $c['status'],
            ];
        }
        $row['parent_invoice'] = null;
        if (!empty($row['parent_invoice_id'])) {
            $par = $pdo->prepare('SELECT id, varsymbol, status, invoice_type FROM invoices WHERE id = ?');
            $par->execute([(int) $row['parent_invoice_id']]);
            $p = $par->fetch(PDO::FETCH_ASSOC);
            $row['parent_invoice'] = $p === false ? null : [
                'id' => (int) $p['id'], 'varsymbol' => $p['varsymbol'],
                'status' => $p['status'], 'invoice_type' => $p['invoice_type'],
            ];
        }

        // Čerpání záloh odpočtovými řádky (AdvancePartialDrawdown): plnění faktury a čerpání
        // po zálohách. Řádek bez vyznačené zálohy patří záloze z hlavičky.
        $row['advance_drawdown'] = null;
        if (($row['invoice_type'] ?? '') === 'invoice') {
            $parentProforma = ($row['parent_invoice']['invoice_type'] ?? null) === 'proforma'
                ? (int) $row['parent_invoice']['id'] : null;
            $summary = \MyInvoice\Service\Invoice\AdvancePartialDrawdown::summarize($row['items'], $parentProforma);
            if ($summary['drawdowns'] !== []) {
                $ids = array_map(static fn (array $d): int => $d['proforma_id'], $summary['drawdowns']);
                $vs = $pdo->prepare(
                    'SELECT id, varsymbol FROM invoices WHERE supplier_id = ? AND id IN (' . implode(',', $ids) . ')'
                );
                $vs->execute([(int) $row['supplier_id']]);
                $numbers = $vs->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ($summary['drawdowns'] as &$d) {
                    $d['varsymbol'] = isset($numbers[$d['proforma_id']]) ? (string) $numbers[$d['proforma_id']] : null;
                }
                unset($d);
            }
            $row['advance_drawdown'] = $summary;
        }

        // Existují u tohoto odběratele nespárované zálohy (proforma) k propojení?
        // Počítáme jen pro daňové doklady bez vazby — jinak nemá nabídka „spárovat" smysl.
        // UI tlačítko se schová, když je false (stejná podmínka jako advanceCandidates()).
        $row['has_advance_candidates'] = false;
        if (($row['invoice_type'] ?? '') === 'invoice' && empty($row['parent_invoice_id'])
            && ($row['advance_drawdown']['drawdowns'] ?? []) === []) {
            $cand = $pdo->prepare(
                "SELECT EXISTS (
                          SELECT 1 FROM invoices i
                           WHERE i.supplier_id = ? AND i.client_id = ?
                             AND i.invoice_type = 'proforma' AND i.status != 'cancelled'
                             AND i.id <> ?
                             AND NOT " . AdvanceSettledSql::proforma('i') . "
                             -- Záloha s vystavenými daňovými doklady k platbě (#89) se ručně
                             -- nepáruje (finál by neměl § 37a odpočty) — linkAdvance ji odmítá.
                             AND NOT EXISTS (SELECT 1 FROM invoices td
                                              WHERE td.parent_invoice_id = i.id AND td.invoice_type = 'tax_document'
                                                AND td.status NOT IN ('draft', 'cancelled'))
                        )"
            );
            $cand->execute([(int) $row['supplier_id'], (int) $row['client_id'], $id]);
            $row['has_advance_candidates'] = (bool) $cand->fetchColumn();
        }

        // Opačný směr: u nepropojené proformy — existují nepropojené daňové doklady
        // téhož odběratele, se kterými ji lze spárovat? (řídí tlačítko v detailu zálohy)
        $row['has_final_candidates'] = false;
        if (($row['invoice_type'] ?? '') === 'proforma' && empty($row['final_invoice'])) {
            $fcand = $pdo->prepare(
                "SELECT EXISTS (
                          SELECT 1 FROM invoices i
                           WHERE i.supplier_id = ? AND i.client_id = ?
                             AND i.invoice_type = 'invoice' AND i.status != 'cancelled'
                             AND i.parent_invoice_id IS NULL AND i.id <> ?
                        )"
            );
            $fcand->execute([(int) $row['supplier_id'], (int) $row['client_id'], $id]);
            $row['has_final_candidates'] = (bool) $fcand->fetchColumn();
        }

        if (!$includeImportedCzk) {
            unset($row['import_total_without_vat_czk'], $row['import_total_vat_czk'], $row['import_total_with_vat_czk'],
                $row['import_amount_to_pay_czk'], $row['import_advance_paid_czk']);
            if ($hasImportedCzk) {
                foreach ($row['items'] as &$item) {
                    unset($item['import_tax_base_czk'], $item['import_tax_vat_czk']);
                }
                unset($item);
            }
        }

        return $row;
    }

    /**
     * Zafixuje exchange_rate + exchange_rate_date na faktuře (CZK / 1 jednotka cizí
     * měny + den, ke kterému kurz patří — viz fallback logiku CnbExchangeRateClient).
     * Volá se z ExchangeRateApplier po fetch z ČNB. NULL = vyresetuje (např. při
     * změně na CZK měnu).
     */
    public function setExchangeRate(int $invoiceId, ?float $rate, ?string $rateDate = null): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices SET exchange_rate = ?, exchange_rate_date = ? WHERE id = ?'
        )->execute([$rate, $rateDate, $invoiceId]);
    }

    /**
     * Volba „inkasovat hotově do této pokladny" (migrace 1327). Samostatný setter, ne
     * další sloupec v pozičním UPDATE updateDraft() — zápis je nezávislý na zbytku
     * dokladu a vlastnictví pokladny váže volající (TenantReferenceGuard).
     * NULL = volba zrušena; {@see \MyInvoice\Service\Accounting\Cash\CashSettlementService}
     * na to reaguje smazáním dřív založeného pokladního dokladu.
     */
    public function setCashRegisterId(int $invoiceId, int $supplierId, ?int $registerId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices SET cash_register_id = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$registerId !== null && $registerId > 0 ? $registerId : null, $invoiceId, $supplierId]);
    }

    // ── Propojení zálohové faktury (proforma) s vyúčtovacím daňovým dokladem ──
    // Symetrické s PurchaseInvoiceRepository::linkAdvance — u vydaných je „záloha"
    // = invoice_type='proforma', vazba se ukládá NA finální fakturu (parent_invoice_id),
    // shodně s flow „vystavit daňový doklad ze zálohy". Zaplacení (status) se nemění.

    /**
     * Kandidáti k propojení: nespárované zálohové faktury (invoice_type='proforma')
     * stejného odběratele a dodavatele jako finální faktura $finalId, které ještě
     * nejsou navázané na žádný daňový doklad. Řazení: stejná měna → nejbližší hrubá
     * částka → nejnovější.
     *
     * @return list<array<string,mixed>>
     */
    public function advanceCandidates(int $finalId, int $supplierId): array
    {
        $final = $this->find($finalId);
        if ($final === null || (int) ($final['supplier_id'] ?? 0) !== $supplierId) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.varsymbol, i.invoice_type, i.status, i.issue_date,
                    i.total_with_vat, cur.code AS currency
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.client_id = ?
                AND i.invoice_type = 'proforma'
                AND i.status != 'cancelled'
                AND i.id <> ?
                AND NOT " . AdvanceSettledSql::proforma('i') . "
                -- Záloha s vystavenými daňovými doklady k platbě (#89) — viz has_advance_candidates.
                AND NOT EXISTS (SELECT 1 FROM invoices td
                                 WHERE td.parent_invoice_id = i.id AND td.invoice_type = 'tax_document'
                                   AND td.status NOT IN ('draft', 'cancelled'))
              ORDER BY (i.currency_id = ?) DESC,
                       ABS(i.total_with_vat - ?) ASC,
                       i.issue_date DESC, i.id DESC
              LIMIT 50"
        );
        $stmt->execute([
            $supplierId, (int) $final['client_id'], $finalId,
            (int) $final['currency_id'], (float) $final['total_with_vat'],
        ]);
        return array_map(fn (array $r) => [
            'id'             => (int) $r['id'],
            'varsymbol'      => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'invoice_type'   => (string) $r['invoice_type'],
            'status'         => (string) $r['status'],
            'issue_date'     => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat' => (float) $r['total_with_vat'],
            'currency'       => (string) $r['currency'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Propojí daňový doklad ($finalId) se zálohovou fakturou ($advanceId) — uloží
     * parent_invoice_id na finální fakturu. Pokud finální nemá vyplněnou zálohu
     * (advance_paid_amount = 0), doplní ji = total_with_vat proformy, aby amount_to_pay
     * ukázal zbývající úhradu (amount_to_pay je generated column). Status NEMĚNÍ.
     *
     * Validace: oba doklady patří dodavateli, oba mají stejného odběratele,
     * $advanceId je proforma, $finalId je běžný daňový doklad (invoice) bez rodiče.
     *
     * @throws \RuntimeException při porušení validace
     */
    public function linkAdvance(int $finalId, int $advanceId, int $supplierId): void
    {
        if ($finalId === $advanceId) {
            throw new \RuntimeException('Nelze propojit doklad sám se sebou.');
        }
        // Vazba přiřadí proformě celou stranu čerpání faktury na 324; nesmí se potkat
        // s čerpáním po dvojicích (invoice_advance_deductions). Zámky dokladů jako čerpání.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            AdvanceDeductionRepository::assertLinkAllowed($pdo, $supplierId, 'invoice', $finalId, $advanceId);
            $this->linkAdvanceLocked($finalId, $advanceId, $supplierId);
            if ($ownTx) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function linkAdvanceLocked(int $finalId, int $advanceId, int $supplierId): void
    {
        $final   = $this->find($finalId, includeImportedCzk: true);
        $advance = $this->find($advanceId);
        if ($final === null || $advance === null
            || (int) ($final['supplier_id'] ?? 0) !== $supplierId
            || (int) ($advance['supplier_id'] ?? 0) !== $supplierId) {
            throw new \RuntimeException('Doklad nenalezen.');
        }
        if ($final['import_total_with_vat_czk'] !== null) {
            throw new \RuntimeException('Na převzatém dokladu s částkami ze zdroje nelze změnit vazbu na zálohu.');
        }
        if (($advance['invoice_type'] ?? '') !== 'proforma') {
            throw new \RuntimeException('Propojit lze jen se zálohovou fakturou (proforma).');
        }
        if (($final['invoice_type'] ?? '') !== 'invoice') {
            throw new \RuntimeException('Zálohu lze vyúčtovat jen běžným daňovým dokladem.');
        }
        if (!empty($final['parent_invoice_id'])) {
            throw new \RuntimeException('Faktura už je propojena s jiným dokladem.');
        }
        if (($final['advance_drawdown']['drawdowns'] ?? []) !== []) {
            throw new \RuntimeException('Faktura už čerpá zálohy odpočtovými řádky. Další zálohu přidejte v detailu konceptu faktury (Odečíst zálohu).');
        }
        if ((int) $final['client_id'] !== (int) $advance['client_id']) {
            throw new \RuntimeException('Záloha i finální faktura musí mít stejného odběratele.');
        }
        if (($advance['status'] ?? '') === 'cancelled') {
            throw new \RuntimeException('Stornovanou zálohovou fakturu nelze propojit.');
        }
        if ((int) $final['currency_id'] !== (int) $advance['currency_id']) {
            throw new \RuntimeException('Záloha i finální faktura musí být ve stejné měně.');
        }

        // Záloha s vystavenými daňovými doklady k přijaté platbě (#89) se ručně
        // párovat nedá — finál by musel nést § 37a záporné odpočtové řádky (snižují
        // základ i daň), které ruční link nepřidává → už zdaněná úplata by se na
        // finálu zdanila podruhé. Správná cesta: „Vystavit daňový doklad" přímo
        // z proformy (FinalFromProformaCreator řádky vygeneruje).
        $tdStmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM invoices
              WHERE parent_invoice_id = ? AND invoice_type = 'tax_document'
                AND status NOT IN ('draft', 'cancelled')"
        );
        $tdStmt->execute([$advanceId]);
        if ((int) $tdStmt->fetchColumn() > 0) {
            throw new \RuntimeException(
                'K záloze existují daňové doklady k přijaté platbě, ruční propojení by daň zdvojilo. Konečnou fakturu '
                . 'vystavte tlačítkem „Vystavit fakturu k záloze" v detailu zálohy, nebo na konceptu faktury použijte '
                . '„Odečíst zálohu" (doplní odpočtové řádky podle daňového dokladu).'
            );
        }

        // Výše odpočtu zálohy (#89): primárně SKUTEČNĚ přijaté platby proformy
        // (paid_total); legacy fallback pro proformy bez evidence plateb
        // (paid_total = 0, status paid z dob před #89) → celý total.
        // advance_paid_amount nesmí překročit částku dokladu — jinak by amount_to_pay
        // (generated = total_with_vat − advance_paid_amount) spadl do mínusu. Když je
        // záloha větší než faktura, odečteme jen do výše faktury (zbytek = 0 k úhradě).
        $finalTotal   = (float) $final['total_with_vat'];
        $paidTotal    = (float) ($advance['paid_total'] ?? 0);
        $advanceBase  = $paidTotal > 0 ? $paidTotal : (float) $advance['total_with_vat'];
        $advanceTotal   = min($advanceBase, $finalTotal);
        $setAdvancePaid = ((float) ($final['advance_paid_amount'] ?? 0)) == 0.0;

        $sql = 'UPDATE invoices SET parent_invoice_id = ?'
             . ($setAdvancePaid ? ', advance_paid_amount = ?' : '')
             . ' WHERE id = ? AND supplier_id = ? AND parent_invoice_id IS NULL';
        $params = $setAdvancePaid
            ? [$advanceId, $advanceTotal, $finalId, $supplierId]
            : [$advanceId, $finalId, $supplierId];
        $this->db->pdo()->prepare($sql)->execute($params);
        if ($setAdvancePaid && ($final['rounding_mode'] ?? 'none') !== 'none') {
            (new InvoiceCalculator($this->db))->recompute($finalId);
        }
    }

    /**
     * Zruší propojení daňového dokladu se zálohovou fakturou (parent_invoice_id = NULL).
     * Odpočet úhrady v hlavičce, který doplnilo propojení ({@see linkAdvanceLocked()}), se vrátí
     * na 0, jinak by faktura bez vazby dál vypadala jako uhrazená zálohou. Jinou částku
     * (ruční korekci) ponecháme. Odpojí jen vazbu na proformu —
     * původní fakturu storna/dobropisu (non-proforma parent) se nedotkne.
     *
     * Jen pro invoice_type='invoice' (ručně párovatelný finál). Vazbu DDKP na zálohu
     * obsluhuje \MyInvoice\Service\Invoice\TaxDocumentAdvanceLink::unlink().
     */
    public function unlinkAdvance(int $finalId, int $supplierId): void
    {
        $type = $this->db->pdo()->prepare(
            'SELECT invoice_type, parent_invoice_id, import_total_with_vat_czk FROM invoices WHERE id = ? AND supplier_id = ?'
        );
        $type->execute([$finalId, $supplierId]);
        $row = $type->fetch(PDO::FETCH_ASSOC);
        if (($row['import_total_with_vat_czk'] ?? null) !== null) {
            throw new \RuntimeException('Na převzatém dokladu s částkami ze zdroje nelze změnit vazbu na zálohu.');
        }
        if (($row['invoice_type'] ?? null) === 'tax_document') {
            throw new \RuntimeException(
                'Daňový doklad k přijaté platbě je vázaný na platbu zálohové faktury — propojení nelze zrušit. '
                . 'Pokud doklad nemá existovat, smaž koncept nebo ho stornuj.'
            );
        }
        if (($row['invoice_type'] ?? null) === 'invoice' && !empty($row['parent_invoice_id'])) {
            $taxDocs = $this->db->pdo()->prepare(
                "SELECT 1 FROM invoices
                  WHERE supplier_id = ? AND invoice_type = 'tax_document'
                    AND status NOT IN ('draft', 'cancelled')
                    AND (parent_invoice_id = ? OR id IN (
                        SELECT tax_document_invoice_id FROM invoice_payments
                         WHERE invoice_id = ? AND tax_document_invoice_id IS NOT NULL
                    ))
                  LIMIT 1"
            );
            $taxDocs->execute([
                $supplierId,
                (int) $row['parent_invoice_id'],
                (int) $row['parent_invoice_id'],
            ]);
            if ($taxDocs->fetchColumn() !== false) {
                throw new \RuntimeException(
                    'Finální faktura obsahuje odpočty záloh podle § 37a — propojení nelze zrušit. '
                    . 'Chybný finál nejdřív stornujte.'
                );
            }
        }
        // Částku odpočtu počítá stejně jako propojení: přijaté platby proformy, jinak její celek,
        // nejvýš do částky faktury. Odpočtové řádky (čerpání § 37a) hlavičku nepoužívají.
        $this->db->pdo()->prepare(
            "UPDATE invoices f
                JOIN invoices p ON p.id = f.parent_invoice_id
                SET f.advance_paid_amount = IF(
                        NOT EXISTS (SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = f.id AND " . AdvanceDrawSql::deductionLine('ii') . ")
                        AND ABS(f.advance_paid_amount - LEAST(IF(p.paid_total > 0, p.paid_total, p.total_with_vat), f.total_with_vat)) < 0.005,
                        0, f.advance_paid_amount),
                    f.parent_invoice_id = NULL
              WHERE f.id = ? AND f.supplier_id = ? AND f.invoice_type = 'invoice'
                AND f.import_total_with_vat_czk IS NULL
                AND p.invoice_type = 'proforma'"
        )->execute([$finalId, $supplierId]);
        if (($row['invoice_type'] ?? null) === 'invoice') {
            // Zaokrouhlení dokladu se počítá z částky k úhradě, jako po propojení.
            (new InvoiceCalculator($this->db))->recompute($finalId);
        }
    }

    /**
     * Opačný směr párování — z detailu zálohové faktury ($proformaId) nabídneme
     * nepropojené daňové doklady (invoice_type='invoice', bez parent_invoice_id)
     * stejného odběratele a dodavatele. Vlastní propojení pak proběhne přes
     * linkAdvance($finalId, $proformaId). Řazení: stejná měna → nejbližší částka → nejnovější.
     *
     * @return list<array<string,mixed>>
     */
    public function finalCandidates(int $proformaId, int $supplierId): array
    {
        $proforma = $this->find($proformaId);
        if ($proforma === null || (int) ($proforma['supplier_id'] ?? 0) !== $supplierId) {
            return [];
        }
        // Proformu čerpanou konečnou fakturou v saldokontu linkAdvance odmítne
        // ({@see AdvanceDeductionRepository::assertLinkAllowed()}), nabídka by jen zklamala.
        if (AdvanceDeductionRepository::advanceHasDeductions($this->db->pdo(), 'invoice', $proformaId)) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.varsymbol, i.invoice_type, i.status, i.issue_date,
                    i.total_with_vat, cur.code AS currency
               FROM invoices i
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND i.client_id = ?
                AND i.invoice_type = 'invoice'
                AND i.status != 'cancelled'
                AND i.parent_invoice_id IS NULL
                AND i.id <> ?
                -- Faktura, která už čerpá zálohu v saldokontu, se vazbou nepáruje (linkAdvance ji odmítne).
                AND NOT EXISTS (SELECT 1 FROM invoice_advance_deductions iad
                                 WHERE iad.supplier_id = i.supplier_id AND iad.final_invoice_id = i.id)
                -- Ani faktura čerpající zálohy odpočtovými řádky (AdvanceDrawSql).
                AND NOT EXISTS (SELECT 1 FROM invoice_items dii
                                 WHERE dii.invoice_id = i.id AND dii.advance_invoice_id IS NOT NULL)
              ORDER BY (i.currency_id = ?) DESC,
                       ABS(i.total_with_vat - ?) ASC,
                       i.issue_date DESC, i.id DESC
              LIMIT 50"
        );
        $stmt->execute([
            $supplierId, (int) $proforma['client_id'], $proformaId,
            (int) $proforma['currency_id'], (float) $proforma['total_with_vat'],
        ]);
        return array_map(fn (array $r) => [
            'id'             => (int) $r['id'],
            'varsymbol'      => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'invoice_type'   => (string) $r['invoice_type'],
            'status'         => (string) $r['status'],
            'issue_date'     => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat' => (float) $r['total_with_vat'],
            'currency'       => (string) $r['currency'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function messageContextSummary(int $invoiceId, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.varsymbol, i.payment_variable_symbol, i.issue_date, i.total_with_vat,
                    i.supplier_snapshot, i.client_snapshot, cur.code AS currency,
                    s.company_name AS supplier_name,
                    COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS customer_name,
                    c.is_walk_in, i.imported_pdf_path IS NOT NULL AND i.imported_pdf_path <> '' AS has_original_pdf
               FROM invoices i
               JOIN supplier s ON s.id = i.supplier_id
               JOIN clients c ON c.id = i.client_id AND c.supplier_id = i.supplier_id
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ? AND i.id = ?"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function itemsForSupplier(int $invoiceId, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        return $stmt->fetchColumn() === false ? null : $this->itemsFor($invoiceId);
    }

    public function itemsFor(int $invoiceId, bool $includeImportedCzk = false): array
    {
        $ossSelect = $this->supportsOssItemColumns()
            ? ', ii.oss_applicable, ii.oss_consumer_country, ii.oss_rate_type, ii.oss_supply_type,
                    ii.oss_exchange_rate, ii.oss_exchange_rate_date, ii.oss_taxable_amount_return,
                    ii.oss_vat_amount_return, ii.oss_original_period'
            : '';
        // Příznak „k ručnímu posouzení" se musí ČÍST, ne jen zapisovat: kdyby ho detail
        // dokladu nevracel, editor by ho neměl co poslat zpět a replaceItems() (DELETE +
        // INSERT) by ho při prvním uložení faktury zahodil — sloupec by byl mrtvý a
        // kategorie „místo plnění neurčeno" by po zavření reportu importu zanikla.
        if ($this->supportsOssManualReview()) {
            $ossSelect .= ', ii.oss_needs_manual_review';
        }
        // Výběr sériových čísel se musí číst, jinak by ho editor nemohl poslat zpět
        // a replaceItems() (DELETE + INSERT) by ho při uložení zahodil.
        if ($this->supportsItemTracking()) {
            $ossSelect .= ', ii.tracking_json';
        }
        // Ceníková cena řádku taky: editor ji posílá zpět i po ruční změně ceny.
        if ($this->supportsLineDiscount()) {
            $ossSelect .= ', ii.list_unit_price, ii.line_discount_pct';
        }
        if ($this->supportsWorkReportBilling()) {
            $ossSelect .= ', ii.linked_work_report_id, ii.work_report_billing_key';
        }
        if ($this->supportsManualPrice()) {
            $ossSelect .= ', ii.manual_price';
        }
        // Záloha odpočtového řádku: editor ji posílá zpět, replaceItems() ji jinak zahodí.
        if ($this->supportsAdvanceDraw()) {
            $ossSelect .= ', ii.advance_invoice_id';
        }
        if ($includeImportedCzk && $this->db->hasColumn('invoice_items', 'import_tax_base_czk')) {
            $ossSelect .= ', ii.import_tax_base_czk, ii.import_tax_vat_czk';
        }
        // Řádek recyklačního příspěvku (2408): typ, vazba na řádek zboží a snímek sazby se
        // musí ČÍST, jinak by je replaceItems() (DELETE + INSERT) při uložení zahodil.
        $feeJoin = '';
        if ($this->supportsRecyclingFees()) {
            $ossSelect .= ', ii.fee_type_id, ii.parent_item_id, ii.fee_rate_basis, ii.fee_weight_kg, ii.fee_rate,
                    ii.fee_rate_currency, ii.fee_exchange_rate, ft.name AS fee_type_name, ft.code AS fee_type_code,
                    ft.collective_category AS fee_collective_category';
            $feeJoin = ' LEFT JOIN invoices fi ON fi.id = ii.invoice_id
          LEFT JOIN stock_fee_types ft ON ft.id = ii.fee_type_id AND ft.supplier_id = fi.supplier_id';
        }
        $stmt = $this->db->pdo()->prepare(
             'SELECT ii.id, ii.invoice_id, ii.description, ii.quantity, ii.duration_minutes, ii.unit,
                    ii.unit_price_without_vat, ii.vat_rate_id, ii.vat_rate_snapshot,
                    ii.total_without_vat, ii.total_vat, ii.total_with_vat,
                    ii.order_index, ii.item_kind,
                    ii.vat_classification_code, ii.stock_item_id, ii.warehouse_id,
                    ii.small_asset_id, ii.asset_id, ii.accrual_from, ii.accrual_to, ii.revenue_account_code,
                    ii.counter_account_code, ii.posting_rule_key,
                    ii.seller_item_code, ii.stock_item_code, ii.stock_item_ean,
                    sa.name AS small_asset_name, a.name AS asset_name,
                    sa.status AS small_asset_status, a.status AS asset_status' . $ossSelect . ',
                    vr.code AS vat_code, vr.label_cs AS vat_label_cs, vr.label_en AS vat_label_en
               FROM invoice_items ii
               JOIN vat_rates vr ON vr.id = ii.vat_rate_id
          LEFT JOIN small_assets sa ON sa.id = ii.small_asset_id
          LEFT JOIN assets a        ON a.id  = ii.asset_id' . $feeJoin . '
              WHERE ii.invoice_id = ?
              ORDER BY ii.order_index, ii.id'
        );
        $stmt->execute([$invoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $r) => $this->castItem($r), $rows);
    }

    /**
     * Vrátí faktury seskupené po měsíci podle COALESCE(tax_date, issue_date).
     *
     * Output: ['data' => [{month: '2026-04', total_*, count, items: [...]} ...], 'meta' => ...]
     *
     * Pokud je $perPage > 0, vrací jen daný řez řádků (LIMIT/OFFSET); meta obsahuje
     * total/page/per_page/pages. Pro export CSV / sumy přes celý dataset volat s $perPage = 0.
     *
     * Filtr `unpaid_as_of` (YYYY-MM-DD) — neuhrazeno K DATU X, ne dnešní status; stejný
     * zdroj pravdy o úhradě jako SaldoRepository::fetchOpenInvoices, viz komentář u filtru.
     */
    /**
     * Rychlé hledání vystavených faktur podle čísla dokladu (varsymbol) pro globální
     * search box. Malý limit (dropdown).
     *
     * @return list<array{id:int, varsymbol:?string, invoice_type:string, status:string,
     *                    issue_date:?string, total_with_vat:float, currency:string, company_name:string}>
     */
    public function searchQuick(string $q, int $supplierId, int $limit = 6): array
    {
        $q = trim($q);
        if ($q === '') return [];
        $esc = addcslashes($q, '%_\\');
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.varsymbol, i.invoice_type, i.status, i.issue_date,
                    i.total_with_vat, COALESCE(cur.code, 'CZK') AS currency,
                    c.company_name
               FROM invoices i
               JOIN clients c ON c.id = i.client_id
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              WHERE i.supplier_id = ?
                AND (i.varsymbol LIKE ? OR i.payment_variable_symbol LIKE ? OR i.supplier_order_number LIKE ?)
              ORDER BY i.issue_date DESC, i.id DESC
              LIMIT " . (int) $limit
        );
        $stmt->execute([$supplierId, '%' . $esc . '%', $esc . '%', '%' . $esc . '%']);
        return array_map(static fn (array $r) => [
            'id'             => (int) $r['id'],
            'varsymbol'      => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'invoice_type'   => (string) $r['invoice_type'],
            'status'         => (string) $r['status'],
            'issue_date'     => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat' => (float) $r['total_with_vat'],
            'currency'       => (string) $r['currency'],
            'company_name'   => (string) $r['company_name'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Rychlé hledání vystavených faktur ve více firmách naráz, když je aktivní firma
     * nenašla. O tom, zda smí uživatel výsledek firmy vidět, rozhoduje VOLAJÍCÍ.
     *
     * Číslo dokladu a variabilní symbol se porovnávají od začátku, aby obě větve šly
     * po indexech (supplier_id, varsymbol) a (supplier_id, payment_variable_symbol).
     * Podřetězec by znamenal projít doklady všech firem uživatele.
     *
     * @param list<int> $supplierIds
     * @return list<array{id:int, supplier_id:int, varsymbol:?string, invoice_type:string, status:string,
     *                    issue_date:?string, total_with_vat:float, currency:string, company_name:string}>
     */
    public function searchQuickAcrossSuppliers(array $supplierIds, string $q, int $limit): array
    {
        $supplierIds = array_values(array_unique(array_filter($supplierIds, static fn (int $id): bool => $id > 0)));
        $q = trim($q);
        if ($q === '' || $supplierIds === []) return [];
        $prefix = addcslashes($q, '%_\\') . '%';
        $in = implode(',', array_fill(0, count($supplierIds), '?'));
        $limit = max(1, min(100, $limit));
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.supplier_id, i.varsymbol, i.invoice_type, i.status, i.issue_date,
                    i.total_with_vat, COALESCE(cur.code, 'CZK') AS currency,
                    c.company_name
               FROM (
                     (SELECT id FROM invoices WHERE supplier_id IN ($in) AND varsymbol LIKE ? LIMIT $limit)
                     UNION
                     (SELECT id FROM invoices WHERE supplier_id IN ($in) AND payment_variable_symbol LIKE ? LIMIT $limit)
                    ) hit
               JOIN invoices i ON i.id = hit.id
               JOIN clients c ON c.id = i.client_id
          LEFT JOIN currencies cur ON cur.id = i.currency_id
              ORDER BY i.issue_date DESC, i.id DESC
              LIMIT $limit"
        );
        $stmt->execute([...$supplierIds, $prefix, ...$supplierIds, $prefix]);
        return array_map(static fn (array $r) => [
            'id'             => (int) $r['id'],
            'supplier_id'    => (int) $r['supplier_id'],
            'varsymbol'      => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'invoice_type'   => (string) $r['invoice_type'],
            'status'         => (string) $r['status'],
            'issue_date'     => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat' => (float) $r['total_with_vat'],
            'currency'       => (string) $r['currency'],
            'company_name'   => (string) $r['company_name'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Normalizace `filter[oss_review]` na rozsah {@see VatLedgerService::MANUAL_REVIEW_SCOPES}.
     *
     * `true` / `'1'` musí zůstat funkční: přesně tuhle hodnotu nesou uložené filtry
     * (SavedFilters ukládají query string) i odkazy vytvořené dřív, než filtr rozsah
     * uměl. Mapují se na `any`, tedy na ROZŠÍŘENÍ původního významu — to je celý smysl
     * opravy, uživateli se nemá nic schovat.
     */
    private static function ossReviewScope(mixed $raw): string
    {
        $scope = is_string($raw) ? strtolower(trim($raw)) : '';

        return in_array($scope, VatLedgerService::MANUAL_REVIEW_SCOPES, true)
            ? $scope
            : VatLedgerService::MANUAL_REVIEW_SCOPE_ANY;
    }

    /**
     * Sentinel pro doklad BEZ kategorie tržby v `filter[revenue_category_id]`
     * i `filter[revenue_category_exclude]`. Číselné ID by to vyjádřit nešlo —
     * `revenue_category_id` je NULL a NULL se do IN/NOT IN nechytá.
     */
    public const REVENUE_CATEGORY_NONE = 'none';

    /**
     * Rozparsuje čárkou oddělený seznam kategorií tržby na vlastněná ID + sentinel `none`.
     *
     * Vrací `null`, když filtr nebyl zadaný (nebo v něm nebyl JEDINÝ použitelný token) —
     * to je no-op, ne prázdný výsledek. Naopak zadané, ale CIZÍ ID zmizí až tady, takže
     * volajícímu zbude prázdný seznam a on ho umí odlišit od nezadaného filtru; cizí
     * tenant tak nezjistí ani to, jestli ID existuje.
     *
     * @return array{ids: list<int>, none: bool}|null
     */
    private function revenueCategorySelection(mixed $raw, int $supplierId): ?array
    {
        if (is_array($raw)) {
            $tokens = $raw;
        } elseif (is_scalar($raw)) {
            $tokens = explode(',', (string) $raw);
        } else {
            return null;
        }

        $none = false;
        $ids = [];
        foreach ($tokens as $token) {
            if (!is_scalar($token)) continue;
            $token = trim((string) $token);
            if ($token === '') continue;
            if (strcasecmp($token, self::REVENUE_CATEGORY_NONE) === 0) {
                $none = true;
                continue;
            }
            if (ctype_digit($token) && (int) $token > 0) {
                $ids[] = (int) $token;
            }
        }
        if (!$none && $ids === []) return null;

        $ids = array_values(array_unique($ids));
        if ($ids !== []) {
            // Bez tenanta nelze vlastnictví ověřit → nic není vlastní (raději prázdno než únik).
            if ($supplierId <= 0) return ['ids' => [], 'none' => $none];
            $place = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT id FROM revenue_categories WHERE supplier_id = ? AND id IN ($place)"
            );
            $stmt->execute(array_merge([$supplierId], $ids));
            $owned = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $ids = array_values(array_intersect($ids, $owned));
        }

        return ['ids' => $ids, 'none' => $none];
    }

    /**
     * Id faktur, které vybírá filtr seznamu ({@see listWhere()}), pro hromadné akce:
     * nejvýš `$limit` id a celkový počet. Bez firmy nevybere nic.
     *
     * @param array<string,mixed> $filters
     * @return array{total:int, ids:list<int>}
     */
    public function listIds(array $filters, int $limit): array
    {
        if ((int) ($filters['supplier_id'] ?? 0) <= 0) {
            return ['total' => 0, 'ids' => []];
        }
        [$whereSql, $params] = $this->listWhere($filters);
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, COUNT(*) OVER() AS total FROM invoices i
               JOIN clients c ON c.id = i.client_id
          LEFT JOIN projects p ON p.id = i.project_id
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE $whereSql
              ORDER BY i.id
              LIMIT " . max(1, $limit)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return [
            'total' => $rows === [] ? 0 : (int) $rows[0]['total'],
            'ids'   => array_map(static fn (array $r): int => (int) $r['id'], $rows),
        ];
    }

    /**
     * WHERE seznamu faktur nad aliasy `i` (invoices), `c` (clients) a `cur` (currencies).
     * Sdílí ho seznam i kniha vystavených faktur, aby export vybral totéž co obrazovka.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string, 1:list<mixed>}
     */
    public function listWhere(array $filters): array
    {
        $where = ['1=1'];
        $params = [];

        if (!empty($filters['supplier_id'])) {
            $where[] = 'i.supplier_id = ?';
            $params[] = (int) $filters['supplier_id'];
        }

        EntityTagRepository::filter(TagTarget::Invoice, 'i.id', $filters['tag_ids'] ?? '', $where, $params);

        if (!empty($filters['type'])) {
            $types = is_array($filters['type']) ? $filters['type'] : [$filters['type']];
            $place = implode(',', array_fill(0, count($types), '?'));
            $where[] = "i.invoice_type IN ($place)";
            foreach ($types as $t) $params[] = $t;
        }
        if (!empty($filters['status'])) {
            $statuses = is_array($filters['status']) ? $filters['status'] : [$filters['status']];
            $place = implode(',', array_fill(0, count($statuses), '?'));
            $where[] = "i.status IN ($place)";
            foreach ($statuses as $s) $params[] = $s;
        }
        if (!empty($filters['client_id'])) {
            $where[] = 'i.client_id = ?';
            $params[] = (int) $filters['client_id'];
        }
        if (!empty($filters['project_id'])) {
            $where[] = 'i.project_id = ?';
            $params[] = (int) $filters['project_id'];
        }
        // Kategorie tržby — dvě nezávislé množiny: `revenue_category_id` ponechá JEN vybrané,
        // `revenue_category_exclude` vybrané skryje. Typický důvod pro exclude: drobné faktury
        // za předplatné mají vlastní kategorii a v seznamu jen překáží. Zadané obojí = include
        // vybere množinu a exclude ji zúží (obojí je AND ve WHERE).
        $supplierId = (int) ($filters['supplier_id'] ?? 0);
        $catInclude = $this->revenueCategorySelection($filters['revenue_category_id'] ?? null, $supplierId);
        if ($catInclude !== null) {
            $parts = [];
            if ($catInclude['ids'] !== []) {
                $place = implode(',', array_fill(0, count($catInclude['ids']), '?'));
                $parts[] = "i.revenue_category_id IN ($place)";
                foreach ($catInclude['ids'] as $id) $params[] = $id;
            }
            if ($catInclude['none']) $parts[] = 'i.revenue_category_id IS NULL';
            // Zbyla-li po ověření vlastnictví prázdná množina (cizí / smazané ID), je správná
            // odpověď PRÁZDNO. Tiché „nefiltrovat" by ukázalo všechno a uživatel by věřil, že
            // vidí výběr.
            $where[] = $parts === [] ? '1=0' : '(' . implode(' OR ', $parts) . ')';
        }
        $catExclude = $this->revenueCategorySelection($filters['revenue_category_exclude'] ?? null, $supplierId);
        if ($catExclude !== null) {
            // NULL sémantika: `revenue_category_id NOT IN (…)` je u dokladu BEZ kategorie
            // UNKNOWN, takže by ho exclude vyhodil taky — a to nikdo nečeká. Doklady bez
            // kategorie proto zůstávají, dokud uživatel nevyloučí i sentinel `none`.
            if ($catExclude['ids'] !== []) {
                $place = implode(',', array_fill(0, count($catExclude['ids']), '?'));
                $where[] = $catExclude['none']
                    ? "(i.revenue_category_id IS NOT NULL AND i.revenue_category_id NOT IN ($place))"
                    : "(i.revenue_category_id IS NULL OR i.revenue_category_id NOT IN ($place))";
                foreach ($catExclude['ids'] as $id) $params[] = $id;
            } elseif ($catExclude['none']) {
                $where[] = 'i.revenue_category_id IS NOT NULL';
            }
            // Prázdné ids bez `none` = vyloučené kategorie tenantovi nepatří → nevylučuje se nic.
        }
        // Hodnota dimenze na hlavičce, položce nebo v rozpadu (DimensionFilter::documentSql).
        if (($filters['dimension'] ?? null) instanceof DimensionFilter) {
            [$dimensionSql, $dimensionParams] = $filters['dimension']->documentSql('i', 'invoice', $supplierId);
            $where[] = $dimensionSql;
            array_push($params, ...$dimensionParams);
        }
        if (!empty($filters['year'])) {
            // Sargovatelný půlotevřený rozsah místo YEAR(...) — využije idx_inv_supplier_efftax.
            $y = (int) $filters['year'];
            $where[] = 'i.effective_tax_date >= ? AND i.effective_tax_date < ?';
            $params[] = sprintf('%04d-01-01', $y);
            $params[] = sprintf('%04d-01-01', $y + 1);
        }
        if (!empty($filters['month'])) {
            // MONTH() napříč roky nelze převést na souvislý rozsah — ponecháno na gen-col.
            $where[] = 'MONTH(i.effective_tax_date) = ?';
            $params[] = (int) $filters['month'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'i.effective_tax_date >= ?';
            $params[] = (string) $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'i.effective_tax_date <= ?';
            $params[] = (string) $filters['date_to'];
        }
        if (!empty($filters['currency'])) {
            $where[] = 'cur.code = ?';
            $params[] = strtoupper((string) $filters['currency']);
        }
        if (!empty($filters['cashflow_draft_unscheduled'])) {
            $where[] = \MyInvoice\Service\Crm\DraftCashFlow::eligibleSql();
            $where[] = '(i.due_date IS NULL OR i.due_date < CURDATE())';
        }
        if (!empty($filters['unpaid_only'])) {
            $where[] = "i.status IN ('issued','sent','reminded')";
            // Pohledávky = vše kromě proforem + NEZAPLACENÉ NESPÁROVANÉ proformy
            // (zálohovky bez dceřiného ostrého dokladu) — ty jsou reálný dluh.
            // Dřív filtr proformy zcela vynechával (IN invoice,credit_note), takže
            // nezaplacené zálohové faktury se v "nezaplacené" vůbec neukázaly.
            // Spárovaná proforma se vynechá, dluh nese ostrý doklad. Zrcadlí dashboard
            // (receivableDocTypeSql) a InvoiceAmountPolicy.
            $where[] = "(i.invoice_type != 'proforma'"
                . ' OR NOT ' . AdvanceSettledSql::proforma('i') . ')';
            // Finální daňový doklad k zaplacené proformě má amount_to_pay = 0 by design
            // (záloha pokryla celek) — není nezaplacený, jen status zůstal 'issued'.
            // Dobropisy (záporný total) ponecháváme. Částečné úhrady (#89): dlužná
            // částka = amount_to_pay - paid_total.
            $where[] = "(i.invoice_type NOT IN ('rent_calendar','advance_calendar','cancellation') AND (i.invoice_type NOT IN ('invoice','proforma','tax_document') OR i.amount_to_pay - i.paid_total > 0))";
            // Kladně zadaný dobropis pohledávkou není (druh dokladu, ne znaménko).
            $where[] = "NOT (i.invoice_type = 'credit_note' AND i.amount_to_pay - i.paid_total > 0)";
        }
        if (!empty($filters['overdue'])) {
            $operator = $this->overduePolicy->comparisonOperator();
            $where[] = "i.status IN ('issued','sent','reminded') AND i.due_date {$operator} CURDATE()";
            // Stejná pohledávková sémantika jako unpaid (vč. nespárovaných proforem).
            $where[] = "(i.invoice_type != 'proforma'"
                . ' OR NOT ' . AdvanceSettledSql::proforma('i') . ')';
            $where[] = "(i.invoice_type NOT IN ('rent_calendar','advance_calendar','cancellation') AND (i.invoice_type NOT IN ('invoice','proforma','tax_document') OR i.amount_to_pay - i.paid_total > 0))";
            // Kladně zadaný dobropis pohledávkou není (druh dokladu, ne znaménko).
            $where[] = "NOT (i.invoice_type = 'credit_note' AND i.amount_to_pay - i.paid_total > 0)";
            // Zbývá-li jen pozastávka ještě nesplatná, doklad po splatnosti není.
            $where[] = RetentionSql::overdueGuard('i', $operator);
        }
        // Pozastávky (migrace 2409): 'open' = neuhrazená pozastávka, 'any' = doklad s pozastávkou.
        if (($filters['retention'] ?? '') === 'open') {
            $where[] = RetentionSql::openRetention('i');
        } elseif (($filters['retention'] ?? '') === 'any') {
            $where[] = "i.retention_amount > 0 AND i.invoice_type = 'invoice'";
        }
        // Neuhrazené K DATU X (task #4, účetní sestava „saldo bez saldokonta") — na rozdíl
        // od `unpaid_only`/`overdue` výše NEJDE o dnešní status/amount_to_pay, ale o stav,
        // jaký doklad měl k historickému dni. Zdroj pravdy o úhradě je STEJNÝ jako
        // v SaldoRepository::fetchOpenInvoices (audit 2026-07, H2): SUM invoice_payments.amount
        // s paid_on <= asOf proti amount_to_pay, stejnoměrně v měně faktury (invoice_payments
        // pokrývá bankovní, hotovostní i ruční platby jednotně — žádný zvláštní gap jako u PF).
        // Díky tomu doklad, který je DNES 'paid' ale platba přišla AŽ PO asOf, správně
        // vypadne jako neuhrazený k asOf (a naopak doklad splacený PŘED asOf zmizí, i když
        // dnešní status ještě 'issued' nestihl překlopit).
        if (!empty($filters['unpaid_as_of'])) {
            $asOf = (string) $filters['unpaid_as_of'];
            // Vystavený do X — koncept ještě není dluh, k X musí existovat jako doklad.
            $where[] = 'i.issue_date <= ?';
            $params[] = $asOf;
            $where[] = "i.status <> 'draft'";
            // Storno platí, jen když k X už proběhlo (H4b — cancelled_at jako den vyrovnání,
            // shodně se SaldoRepository).
            $where[] = "(i.status <> 'cancelled' OR i.cancelled_at IS NULL OR DATE(i.cancelled_at) > ?)";
            $params[] = $asOf;
            // Stejná pohledávková sémantika jako unpaid_only/overdue: spárovaná proforma dluh
            // nenese, dluh nese ostrý doklad.
            $where[] = "i.invoice_type NOT IN ('rent_calendar','advance_calendar','cancellation')";
            $where[] = "(i.invoice_type != 'proforma'"
                . ' OR NOT ' . AdvanceSettledSql::proforma('i') . ')';
            // Guard „amount_to_pay > 0" (viz AGENTS.md) je tu implicitní: je-li amount_to_pay
            // už dnes 0 (finál kryt zálohou), rozdíl proti Σ plateb do asOf nikdy nepřekročí
            // toleranci a doklad se nevybere sám od sebe.
            $where[] = "(i.amount_to_pay - COALESCE((SELECT SUM(ip.amount) FROM invoice_payments ip"
                . " WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id"
                . " AND ip.paid_on <= ?), 0)) > 0.005";
            $params[] = $asOf;
        }
        // Zaúčtováno / nezaúčtováno (podvojné účetnictví) — '1' = zaúčtováno (booked_at IS NOT NULL),
        // '0' = nezaúčtováno (IS NULL). V daňové evidenci je booked_at vždy NULL, filtr tam nemá smysl
        // (FE ho zobrazuje jen pro double_entry firmy).
        // Fronta „k zaúčtování" smí nabízet jen typy, které engine umí zaúčtovat — jinak slibuje akci,
        // která skončí chybou. Proforma není účetní doklad (účtuje se až inkaso zálohy 221/324 a finální
        // faktura), takže booked_at zůstane NULL navždy a bez tohoto filtru by ve frontě visela věčně.
        // Sdílená konstanta místo opisování seznamu — shodně s DocumentBackfill a PendingBackfillCounter.
        if (isset($filters['booked']) && $filters['booked'] !== null && $filters['booked'] !== '') {
            if ((string) $filters['booked'] === '1') {
                $where[] = 'i.booked_at IS NOT NULL';
            } else {
                $types = PostingService::POSTABLE_ISSUED_INVOICE_TYPES;
                $where[] = 'i.booked_at IS NULL AND i.invoice_type IN ('
                    . implode(',', array_fill(0, count($types), '?')) . ') AND NOT ' . NothingToPostSql::issued('i');
                foreach ($types as $t) {
                    $params[] = $t;
                }
            }
        }
        // Nejisté místo plnění (OSS): řádek s příznakem k ručnímu posouzení. Bez tohohle
        // filtru je takový doklad NEDOHLEDATELNÝ — v seznamu vypadá jako každý jiný.
        //
        // Filtr pokrývá OBA konce, ne jen ten tuzemský: řádek v OSS s příznakem je vidět
        // jen ve varování náhledu podání a v reportu importu, který po zavření stránky
        // zmizí. Kdyby ho filtr nechytal, uživatel by si seznam vyčistil a v dobré víře
        // by mu zůstala druhá polovina sporných řádků. Který konec ho zajímá, říká
        // `oss_review` ('any' | 'oss' | 'domestic'); definici vlastní VatLedgerService,
        // ať se filtr a varování v přiznání nemůžou rozejít. `null` = schéma příznak
        // nezná, filtr je pak no-op (nefiltrovat je lepší než vrátit prázdno a tvrdit,
        // že nic takového není).
        if (!empty($filters['oss_review'])) {
            $flagged = VatLedgerService::manualReviewPredicate(
                $this->db,
                'ossii',
                self::ossReviewScope($filters['oss_review']),
            );
            if ($flagged !== null) {
                $where[] = 'EXISTS (SELECT 1 FROM invoice_items ossii'
                    . ' WHERE ossii.invoice_id = i.id AND ' . $flagged . ')';
            }
        }
        if (!empty($filters['q'])) {
            // Escape % a _ wildcards aby uživatelský input nedělal slow-query DoS / nečekanou shodu
            $q = addcslashes((string) $filters['q'], '%_\\');
            // Hledá i v TEXTU POLOŽEK faktury (EXISTS, ne JOIN — JOIN by fakturu znásobil na
            // počet položek a rozbil COUNT i stránkování). $whereSql je sdílený mezi count
            // i hlavním dotazem, takže stačí doplnit tady jednou.
            $or = [
                'i.varsymbol LIKE ?',
                'i.payment_variable_symbol LIKE ?',
                'c.company_name LIKE ?',
                'i.supplier_order_number LIKE ?',
                'i.note_above_items LIKE ?',
                'i.note_below_items LIKE ?',
                'EXISTS (SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = i.id AND ii.description LIKE ?)',
            ];
            $contains = '%' . $q . '%';
            array_push($params, $q . '%', $q . '%', $contains, $contains, $contains, $contains, $contains);
            // Popis faktury (#522) je textová náhrada zakázky, hledá se jako poznámky.
            if ($this->supportsInvoiceDescription()) {
                $or[] = 'i.invoice_description LIKE ?';
                $params[] = $contains;
            }
            // Interní poznámka (#389) slouží právě k dohledání dokladu podle vlastního popisu.
            if ($this->supportsInternalNote()) {
                $or[] = 'i.internal_note LIKE ?';
                $params[] = $contains;
            }
            // Platební VS bez vlastního payment_variable_symbol = číslice z čísla dokladu
            // (VariableSymbolNormalizer::forInvoicePayment) — „20260001" najde „2026-0001".
            $rawQ = trim((string) $filters['q']);
            if (ctype_digit($rawQ)) {
                $or[] = "(i.payment_variable_symbol IS NULL AND REGEXP_REPLACE(i.varsymbol, '[^0-9]', '') LIKE ?)";
                $params[] = $rawQ . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        $documentQuery = $filters['document_list_query'] ?? null;
        if ($documentQuery instanceof DocumentListQuery) {
            [$sql, $extra] = $documentQuery->predicate($supplierId);
            if ($sql !== '') {
                $where[] = $sql;
                array_push($params, ...$extra);
            }
        }
        return [implode(' AND ', $where), $params];
    }

    public function listGroupedByMonth(array $filters = [], int $page = 1, int $perPage = 0): array
    {
        [$whereSql, $params] = $this->listWhere($filters);

        $total = null;
        if ($perPage > 0) {
            $cntStmt = $this->db->pdo()->prepare(
                "SELECT COUNT(*) FROM invoices i
                   JOIN clients c ON c.id = i.client_id
              LEFT JOIN projects p ON p.id = i.project_id
                   JOIN currencies cur ON cur.id = i.currency_id
                  WHERE $whereSql"
            );
            $cntStmt->execute($params);
            $total = (int) $cntStmt->fetchColumn();
        }

        // Který konec nejistoty doklad nese. Bez toho by filtr „vše nejisté" vracel
        // nerozlišený seznam, ve kterém se dvě různé otázky („patří to sem vůbec?" vs.
        // „sedí země a typ sazby?") tváří stejně. Počítá se VŽDY, ne jen při zapnutém
        // filtru: doklad se sporným řádkem má být poznat i při běžném procházení.
        $ossReviewSelect = '';
        $flaggedDomestic = VatLedgerService::manualReviewPredicate(
            $this->db, 'ossii', VatLedgerService::MANUAL_REVIEW_SCOPE_DOMESTIC
        );
        $flaggedOss = VatLedgerService::manualReviewPredicate(
            $this->db, 'ossii', VatLedgerService::MANUAL_REVIEW_SCOPE_OSS
        );
        if ($flaggedDomestic !== null && $flaggedOss !== null) {
            $ossReviewSelect =
                ' EXISTS (SELECT 1 FROM invoice_items ossii WHERE ossii.invoice_id = i.id'
                . ' AND ' . $flaggedDomestic . ') AS oss_review_domestic,'
                . ' EXISTS (SELECT 1 FROM invoice_items ossii WHERE ossii.invoice_id = i.id'
                . ' AND ' . $flaggedOss . ') AS oss_review_oss,';
        }

        $clientIcSql = $this->saleCounterpartyIcExpr('i', 'c');
        $clientDicSql = VatLedgerService::saleCounterpartyDicExpr($this->db, 'i', 'c');
        $sortColumns = [
            'number' => 'i.varsymbol', 'client' => 'c.company_name', 'type' => 'i.invoice_type',
            'client_ic' => "($clientIcSql)", 'client_dic' => "($clientDicSql)",
            'issue_date' => 'i.issue_date', 'issued' => 'COALESCE(i.tax_date, i.issue_date)', 'due' => 'i.due_date', 'amount' => 'i.amount_to_pay',
            'status' => 'i.status', 'payment_vs' => "COALESCE(NULLIF(LEFT(REGEXP_REPLACE(i.payment_variable_symbol, '[^0-9]', ''), 10), ''), LEFT(REGEXP_REPLACE(i.varsymbol, '[^0-9]', ''), 10))",
            'order_number' => 'i.supplier_order_number', 'paid_at' => 'i.paid_at',
            'payment_method' => 'i.payment_method', 'booked_at' => 'i.booked_at',
            'exchange_rate' => 'i.exchange_rate',
            'amount_czk' => "CASE WHEN cur.code = 'CZK' THEN i.total_with_vat ELSE i.total_with_vat * i.exchange_rate END",
            'base' => 'i.total_without_vat', 'vat' => 'i.total_vat', 'total' => 'i.total_with_vat',
            'project' => 'p.name', 'sent_at' => 'i.sent_at', 'paid_total' => 'i.paid_total',
            'remaining_amount' => self::remainingSql('i'),
            'vat_breakdown' => 'i.total_vat',
            'country' => 'co.iso2',
            'note' => "CONCAT_WS(' ', NULLIF(i.note_above_items, ''), NULLIF(i.note_below_items, ''))",
            'journal_notes' => "(SELECT n.body FROM journal_entries je JOIN journal_entry_notes n ON n.entry_id = je.id AND n.supplier_id = je.supplier_id WHERE je.supplier_id = i.supplier_id AND je.source_type = 'invoice' AND je.source_id = i.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL AND n.deleted_at IS NULL ORDER BY n.pinned DESC, n.created_at DESC, n.id DESC LIMIT 1)",
            'debit_accounts' => "(SELECT ca.account_code FROM journal_entries je JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.side = 'debit' JOIN chart_of_accounts ca ON ca.id = jel.account_id WHERE je.supplier_id = i.supplier_id AND je.source_type = 'invoice' AND je.source_id = i.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL ORDER BY CASE WHEN ca.account_code REGEXP '^[56]' THEN 0 WHEN ca.account_code LIKE '343%' THEN 2 ELSE 1 END, ca.account_code LIMIT 1)",
            'credit_accounts' => "(SELECT ca.account_code FROM journal_entries je JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.side = 'credit' JOIN chart_of_accounts ca ON ca.id = jel.account_id WHERE je.supplier_id = i.supplier_id AND je.source_type = 'invoice' AND je.source_id = i.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL ORDER BY CASE WHEN ca.account_code REGEXP '^[56]' THEN 0 WHEN ca.account_code LIKE '343%' THEN 2 ELSE 1 END, ca.account_code LIMIT 1)",
            'locked' => 'i.booked_at',
        ];
        $sortKey = (string) ($filters['sort_key'] ?? '');
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $groupByMonth = ($filters['group_by_month'] ?? true) !== false;
        $sortSql = isset($sortColumns[$sortKey])
            ? $sortColumns[$sortKey] . ' ' . $sortDir . ', i.id DESC'
            : 'i.effective_tax_date DESC, i.id DESC';
        if ($groupByMonth && isset($sortColumns[$sortKey])) {
            $monthDir = $sortKey === 'issued' ? $sortDir : 'DESC';
            $sortSql = "DATE_FORMAT(i.effective_tax_date, '%Y-%m') {$monthDir}, " . $sortSql;
        }

        $simplified = $this->supportsSimplified() ? 'i.is_simplified' : '0 AS is_simplified';
        $consumerSale = $this->db->hasColumn('invoices', 'is_consumer_sale') ? 'i.is_consumer_sale' : '0 AS is_consumer_sale';
        $description = $this->supportsInvoiceDescription() ? 'i.invoice_description' : 'NULL AS invoice_description';
        $internalNote = $this->supportsInternalNote() ? 'i.internal_note' : 'NULL AS internal_note';
        $sql = "SELECT $ossReviewSelect
                       i.id, i.varsymbol, i.payment_variable_symbol, i.supplier_order_number, {$description}, {$internalNote},
                       i.invoice_type, {$simplified}, {$consumerSale}, i.parent_invoice_id, i.calendar_id, i.recurring_template_id,
                       i.client_id, i.project_id, i.supplier_id,
                       i.issue_date, i.tax_date, i.due_date,
                       i.currency_id, cur.code AS currency, cur.symbol AS currency_symbol, cur.decimals AS currency_decimals,
                       i.total_without_vat, i.total_vat, i.total_with_vat,
                       i.note_above_items, i.note_below_items, co.iso2 AS country,
                       i.advance_paid_amount, i.amount_to_pay, i.paid_total,
                       i.retention_amount, i.retention_due_date,
                       " . self::remainingSql('i') . " AS remaining_amount,
                       i.status, i.payment_method, " . $this->gatewayNameSql() . ", i.revenue_category_id, i.exchange_rate,
                       i.sent_at, i.last_reminder_at, i.reminder_count,
                       i.paid_at, i.cancelled_at, i.booked_at,
                       c.company_name AS client_company_name,
                       ($clientIcSql) AS client_ic, ($clientDicSql) AS client_dic,
                       p.name AS project_name,
                       p.requires_work_report_approval AS project_requires_approval,
                       EXISTS (SELECT 1 FROM work_reports wr WHERE wr.invoice_id = i.id) AS has_work_report,
                       DATE_FORMAT(i.effective_tax_date, '%Y-%m') AS month_bucket
                  FROM invoices i
                  JOIN clients c ON c.id = i.client_id
             LEFT JOIN projects p ON p.id = i.project_id
             LEFT JOIN countries co ON co.id = c.country_id
                  JOIN currencies cur ON cur.id = i.currency_id
                 WHERE $whereSql
                 ORDER BY $sortSql";

        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $sql .= " LIMIT ? OFFSET ?";
        }

        // PDO nepodporuje míchání named (:foo) a positional (?) parametrů — vše positional.
        $stmt = $this->db->pdo()->prepare($sql);
        $idx = 1;
        foreach ($params as $v) {
            $stmt->bindValue($idx++, $v);
        }
        if ($perPage > 0) {
            $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
            $stmt->bindValue($idx++, $offset,  PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $zeroItems = [];
        foreach ($rows as $candidate) {
            if ($candidate['invoice_type'] === 'invoice' && (float) $candidate['amount_to_pay'] === 0.0
                && empty($candidate['parent_invoice_id']) && (float) $candidate['advance_paid_amount'] === 0.0) {
                $zeroItems[(int) $candidate['id']] = [];
            }
        }
        if ($zeroItems) {
            $zeroLines = $this->db->pdo()->prepare('SELECT invoice_id, item_kind, quantity, unit_price_without_vat'
                . ($this->supportsManualPrice() ? ', manual_price' : '')
                . ($this->supportsAdvanceDraw() ? ', advance_invoice_id' : '')
                . ' FROM invoice_items WHERE invoice_id IN (' . implode(',', array_fill(0, count($zeroItems), '?')) . ')');
            $zeroLines->execute(array_keys($zeroItems));
            while ($item = $zeroLines->fetch(PDO::FETCH_ASSOC)) {
                $zeroItems[(int) $item['invoice_id']][] = $item;
            }
        }

        $withoutPosting = $this->zeroInvoicesWithoutPosting(array_keys($zeroItems));

        // Grupování po měsíci
        $grouped = [];
        $pageIds = [];
        foreach ($rows as $row) {
            $row = $this->castInvoice($row);
            $row['is_zero_invoice'] = isset($zeroItems[$row['id']])
                && \MyInvoice\Service\Validation\InvoiceAmountPolicy::isZeroInvoice($row + ['items' => $zeroItems[$row['id']]]);
            $row['nothing_to_pay'] = $row['is_zero_invoice'] && \MyInvoice\Service\Invoice\InvoicePaidState::nothingToPay($row);
            $row['nothing_to_post'] = $row['is_zero_invoice'] && isset($withoutPosting[$row['id']]);
            $row['payment_varsymbol'] = VariableSymbolNormalizer::forInvoicePayment($row);
            $month = $groupByMonth ? (string) $row['month_bucket'] : '';
            if (!isset($grouped[$month])) {
                $grouped[$month] = [
                    'month' => $month,
                    'count' => 0,
                    'totals_per_currency' => [],
                    'invoices' => [],
                ];
            }
            $grouped[$month]['invoices'][] = $row;
            $pageIds[] = (int) $row['id'];
        }

        // Počet a součty hlavičky měsíce se berou z databáze za CELÝ měsíc, ne z řádků
        // načtené stránky (#392). Jinak by hlavička ukazovala jen to, co uživatel už
        // doscrolloval. Bez stránkování je načtené všechno, omezení netřeba; v plynulém
        // zobrazení (bez měsíců) se součet drží řádků stránky.
        if ($grouped !== []) {
            $scope = null;
            if ($perPage > 0) {
                $scope = $groupByMonth
                    ? ['months' => array_keys($grouped)]
                    : ['ids' => $pageIds];
            }
            $summaries = $this->monthSummaries($whereSql, $params, $groupByMonth, $scope);
            foreach ($grouped as $month => &$m) {
                $m['count'] = $summaries[$month]['count'] ?? count($m['invoices']);
                $m['totals_per_currency'] = $summaries[$month]['totals_per_currency'] ?? [];
            }
            unset($m);
        }

        $meta = ['total' => $total ?? count($rows)];
        if ($perPage > 0) {
            $meta['page']     = $page;
            $meta['per_page'] = $perPage;
            $meta['pages']    = (int) ceil(($total ?? 0) / max(1, $perPage));
        }

        $result = ['data' => array_values($grouped), 'meta' => $meta];
        $documentQuery = $filters['document_list_query'] ?? null;
        if ($documentQuery instanceof DocumentListQuery) {
            $insights = DocumentListInsights::read($this->db->pdo(), $documentQuery,
                'invoices i JOIN clients c ON c.id = i.client_id JOIN currencies cur ON cur.id = i.currency_id LEFT JOIN projects p ON p.id = i.project_id',
                $whereSql, $params, (int) ($filters['supplier_id'] ?? 0));
            if ($insights !== []) $result['insights'] = $insights;
        }
        return $result;
    }

    /**
     * Počet dokladů a součty po měnách pro hlavičky měsíců seznamu, nad stejným WHERE
     * jako seznam ({@see listWhere()}). Agreguje databáze, takže hlavička ukazuje celý
     * měsíc bez ohledu na to, kolik řádků je načteno (#392).
     *
     * Do obratu jdou jen vystavené faktury, dobropisy a daňové doklady k přijaté platbě
     * (finál k záloze nese jen zbytek přes odpočtové řádky). Vyloučeno: koncepty,
     * proformy, storna a interní storno. Koncepty týchž typů tvoří samostatnou
     * „predikci" (draft_*), k obratu se přičítají až na frontendu.
     *
     * Dobropis obrat vždy SNIŽUJE (§ 4a ZDPH), proto se u něj znaménko vynucuje
     * (-ABS). U dobropisu chybně zadaného s kladným součtem by se jinak obrat NAVÝŠIL,
     * a obrat rozhoduje o limitu registrace k DPH. Pro správně zadaný dobropis no-op.
     *
     * @param list<mixed> $params
     * @param array{months?: list<string>, ids?: list<int>}|null $scope omezení na měsíce
     *        (YYYY-MM) nebo ID dokladů stránky; null = celý výběr
     * @return array<string, array{count:int, totals_per_currency: list<array<string,mixed>>}>
     */
    public function monthSummaries(string $whereSql, array $params, bool $groupByMonth, ?array $scope = null): array
    {
        if (isset($scope['months'])) {
            $months = array_values(array_filter(
                $scope['months'],
                static fn (string $m): bool => preg_match('/^\d{4}-\d{2}$/', $m) === 1,
            ));
            if ($months !== []) {
                sort($months);
                $last = new \DateTimeImmutable(end($months) . '-01');
                $whereSql .= ' AND i.effective_tax_date >= ? AND i.effective_tax_date < ?';
                $params[] = $months[0] . '-01';
                $params[] = $last->modify('+1 month')->format('Y-m-d');
            }
        } elseif (isset($scope['ids'])) {
            if ($scope['ids'] === []) {
                return [];
            }
            $whereSql .= ' AND i.id IN (' . implode(',', array_fill(0, count($scope['ids']), '?')) . ')';
            array_push($params, ...$scope['ids']);
        }

        $bucket = $groupByMonth ? "DATE_FORMAT(i.effective_tax_date, '%Y-%m')" : "''";
        $types = "i.invoice_type IN ('invoice', 'credit_note', 'tax_document')";
        $turnover = "i.status IN ('issued', 'sent', 'reminded', 'paid') AND $types";
        $draft = "i.status = 'draft' AND $types";
        $signed = static fn (string $col): string =>
            "CASE WHEN i.invoice_type = 'credit_note' THEN -ABS(i.$col) ELSE i.$col END";
        $sum = static fn (string $cond, string $col): string =>
            "ROUND(COALESCE(SUM(CASE WHEN $cond THEN " . $signed($col) . " END), 0), 2)";

        // Agregace čte všechny doklady měsíce: klienta, zakázku a měnu připojí jen filtr,
        // který na ně odkazuje, kódy měn se dohledají až pro výsledné skupiny
        // ({@see MonthSummaryCurrencies}). JOIN na každý doklad by znásobil čtení klíčů.
        $joins = (preg_match('/\bc\./', $whereSql) === 1 ? ' JOIN clients c ON c.id = i.client_id' : '')
            . (preg_match('/\bp\./', $whereSql) === 1 ? ' LEFT JOIN projects p ON p.id = i.project_id' : '')
            . (preg_match('/\bcur\./', $whereSql) === 1 ? ' JOIN currencies cur ON cur.id = i.currency_id' : '');
        $stmt = $this->db->pdo()->prepare(
            "SELECT $bucket AS month_bucket, i.currency_id, COUNT(*) AS cnt,
                    " . $sum($turnover, 'total_without_vat') . " AS without_vat,
                    " . $sum($turnover, 'total_vat') . " AS vat,
                    " . $sum($turnover, 'total_with_vat') . " AS with_vat,
                    " . $sum($draft, 'total_without_vat') . " AS draft_without_vat,
                    " . $sum($draft, 'total_vat') . " AS draft_vat,
                    " . $sum($draft, 'total_with_vat') . " AS draft_with_vat
               FROM invoices i{$joins}
              WHERE $whereSql
              GROUP BY month_bucket, i.currency_id"
        );
        $stmt->execute($params);

        $out = [];
        foreach (\MyInvoice\Support\MonthSummaryCurrencies::attach($this->db->pdo(), $stmt->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $month = (string) $r['month_bucket'];
            $out[$month] ??= ['count' => 0, 'totals_per_currency' => []];
            $out[$month]['count'] += (int) $r['cnt'];
            $out[$month]['totals_per_currency'][] = [
                'currency'          => (string) $r['currency'],
                'without_vat'       => (float) $r['without_vat'],
                'vat'               => (float) $r['vat'],
                'with_vat'          => (float) $r['with_vat'],
                'draft_without_vat' => (float) $r['draft_without_vat'],
                'draft_vat'         => (float) $r['draft_vat'],
                'draft_with_vat'    => (float) $r['draft_with_vat'],
            ];
        }
        return $out;
    }

    /**
     * Dávka knihy vystavených faktur: WHERE seznamu ({@see listWhere()}) jen pro doklady
     * s číslem (koncept bez čísla do knihy nepatří), seřazená podle čísla dokladu. Stránkuje se klíčem (číslo, id), ne OFFSETem,
     * takže celý rok dokladů nikdy neskončí v jednom poli. Bez firmy nevybere nic
     * (listWhere sám firmu nevynucuje).
     *
     * @param array<string,mixed> $filters
     * @param array{0:string, 1:int}|null $after klíč posledního řádku předchozí dávky
     * @return list<array<string,mixed>>
     */
    public function listBookBatch(array $filters, ?array $after, int $limit): array
    {
        if ((int) ($filters['supplier_id'] ?? 0) <= 0) {
            return [];
        }
        [$whereSql, $params] = $this->listWhere($filters);
        $whereSql .= " AND i.varsymbol IS NOT NULL AND i.varsymbol <> ''";
        if ($after !== null) {
            $whereSql .= ' AND (i.varsymbol > ? OR (i.varsymbol = ? AND i.id > ?))';
            array_push($params, $after[0], $after[0], $after[1]);
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, i.varsymbol, i.varsymbol AS number, i.payment_variable_symbol,
                    i.invoice_type, i.status, i.issue_date, i.tax_date, i.due_date,
                    cur.code AS currency, cur.decimals AS currency_decimals,
                    i.total_with_vat, i.amount_to_pay,
                    " . self::remainingSql('i') . " AS remaining_amount,
                    i.note_above_items, c.company_name AS partner_name
               FROM invoices i
               JOIN clients c ON c.id = i.client_id
               JOIN currencies cur ON cur.id = i.currency_id
              WHERE $whereSql
              ORDER BY i.varsymbol, i.id
              LIMIT " . max(1, $limit)
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $main = $this->mainItemDescriptions(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['type'] = (string) $row['invoice_type'];
            $row['variable_symbol'] = VariableSymbolNormalizer::forInvoicePayment($row);
            $row['main_item'] = $main[$row['id']] ?? null;
        }
        unset($row);

        return $rows;
    }

    /**
     * Text hlavní položky dokladu: položka s nejvyšší částkou s DPH (v absolutní hodnotě,
     * dobropis má řádky záporné), při shodě ta dřívější.
     *
     * @param list<int> $ids
     * @return array<int,string>
     */
    private function mainItemDescriptions(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT invoice_id, description FROM (
                SELECT ii.invoice_id, ii.description,
                       ROW_NUMBER() OVER (PARTITION BY ii.invoice_id
                                          ORDER BY ABS(ii.total_with_vat) DESC, ii.order_index, ii.id) AS rn
                  FROM invoice_items ii
                 WHERE ii.invoice_id IN ($place) AND TRIM(ii.description) <> ''
             ) ranked WHERE rn = 1"
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['invoice_id']] = (string) $r['description'];
        }
        return $out;
    }

    public function createDraft(array $data, int $userId, bool $consumerSale = false): int
    {
        $pdo = $this->db->pdo();

        // Supplier_id se odvodí z client (immutable per client)
        $clientId = (int) $data['client_id'];
        $stmt = $pdo->prepare(
            'SELECT c.supplier_id, c.default_branding_profile_id, s.default_branding_profile_id AS supplier_branding_profile_id,
                    s.branding_profiles_enabled, c.simplified_only, c.is_walk_in, s.is_vat_payer AS supplier_is_vat_payer
               FROM clients c JOIN supplier s ON s.id = c.supplier_id WHERE c.id = ?'
        );
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($client === false) {
            throw new \InvalidArgumentException("Client #$clientId nenalezen.");
        }
        $supplierId = (int) $client['supplier_id'];
        // Drobný zákazník bez adresy (#310) smí od plátce dostat jen zjednodušený daňový
        // doklad (InvoiceIssueTaxGate::simplifiedOnlyClientRejection), proto ho nový koncept
        // faktury dostane rovnou: pravidelná fakturace, kopie, objednávky i API ho nemusí
        // posílat. Výslovně poslaná hodnota má přednost.
        if (!array_key_exists('is_simplified', $data)
            && !empty($client['simplified_only'])
            && !empty($client['supplier_is_vat_payer'])
            && ($data['invoice_type'] ?? 'invoice') === 'invoice'
        ) {
            $data['is_simplified'] = true;
        }
        $parentInvoiceId = !empty($data['parent_invoice_id']) ? (int) $data['parent_invoice_id'] : null;
        if ($parentInvoiceId !== null) {
            $parent = $pdo->prepare(
                'SELECT 1 FROM invoices WHERE id = ? AND supplier_id = ? LIMIT 1'
            );
            $parent->execute([$parentInvoiceId, $supplierId]);
            if ($parent->fetchColumn() === false) {
                throw new \InvalidArgumentException(
                    "Rodičovský doklad #$parentInvoiceId neexistuje nebo patří jiné firmě."
                );
            }
            // Dobropis drobnému zákazníkovi k zjednodušenému dokladu je zjednodušený
            // opravný daňový doklad (§ 45 odst. 2 ZDPH), stejně jako dobropis z faktury
            // (CancelInvoiceAction). Výslovně poslaná hodnota má přednost.
            if (!array_key_exists('is_simplified', $data)
                && ($data['invoice_type'] ?? 'invoice') === 'credit_note'
                && (!empty($client['simplified_only']) || !empty($client['is_walk_in']))
                && $this->supportsSimplified()
            ) {
                $original = $pdo->prepare('SELECT invoice_type, is_simplified FROM invoices WHERE id = ?');
                $original->execute([$parentInvoiceId]);
                $originalRow = $original->fetch(PDO::FETCH_ASSOC) ?: [];
                if (\MyInvoice\Service\Invoice\InvoiceIssueTaxGate::creditNoteInheritsSimplified(
                    $originalRow + ['client_simplified_only' => $client['simplified_only'], 'client_is_walk_in' => $client['is_walk_in']],
                )) {
                    $data['is_simplified'] = true;
                }
            }
        }
        $brandingProfileId = empty($client['branding_profiles_enabled']) ? null : (array_key_exists('branding_profile_id', $data)
            ? $this->resolveBrandingProfileId($data['branding_profile_id'], $supplierId)
            : ($client['default_branding_profile_id'] !== null
                ? (int) $client['default_branding_profile_id']
                : ($client['supplier_branding_profile_id'] !== null ? (int) $client['supplier_branding_profile_id'] : null)));

        // Výchozí kategorie tržby — explicitní volba vyhrává, jinak default zakázky >
        // klienta (sdílený helper, viz resolveDefaultRevenueCategoryId). Stejnou logiku
        // používají i ostatní cesty zakládání vydané faktury (recurring, import).
        $projectId = isset($data['project_id']) && $data['project_id'] ? (int) $data['project_id'] : null;
        $revenueCategoryId = (isset($data['revenue_category_id']) && $data['revenue_category_id'])
            ? (int) $data['revenue_category_id']
            : self::resolveDefaultRevenueCategoryId($pdo, $clientId, $projectId);

        // Volitelný ručně zadaný varsymbol (override automatického číslování při issue).
        // Trim + null-if-empty, max 20 znaků (DB sloupec varsymbol VARCHAR(20)).
        $manualVarsymbol = trim((string) ($data['varsymbol'] ?? ''));
        if ($manualVarsymbol === '') {
            $manualVarsymbol = null;
        } elseif (strlen($manualVarsymbol) > 20) {
            throw new \InvalidArgumentException('varsymbol má max 20 znaků');
        }

        $paymentMethod = PaymentMethods::normalize($data['payment_method'] ?? null);

        $hasExempt = $this->supportsIncomeTaxExempt();
        $hasReminders = $this->supportsAutoSendReminders();
        $hasSimplified = $this->supportsSimplified();
        $hasHideCustomer = $hasSimplified && $this->supportsHideCustomer();
        $hasPriceLevel = $this->supportsPriceLevel() && array_key_exists('price_level_id', $data);
        $hasDescription = $this->supportsInvoiceDescription() && array_key_exists('invoice_description', $data);
        $hasInternalNote = $this->supportsInternalNote() && array_key_exists('internal_note', $data);
        $sql = 'INSERT INTO invoices
            (invoice_type, parent_invoice_id, client_id, project_id, supplier_id, branding_profile_id,
             issue_date, tax_date, due_date, currency_id, reverse_charge, prices_include_vat, language,
             note_above_items, note_below_items, advance_paid_amount, discount_percent, varsymbol,
             payment_variable_symbol, supplier_order_number,
             payment_method, rounding_mode, status, vat_classification_code, revenue_category, revenue_category_id,'
            . ($hasExempt ? ' income_tax_exempt, income_tax_exempt_reason,' : '')
            . ($hasReminders ? ' auto_send_reminders,' : '')
            . ($hasSimplified ? ' is_simplified,' : '')
            . ($consumerSale ? ' is_consumer_sale,' : '')
            . ($hasHideCustomer ? ' hide_customer_on_pdf,' : '')
            . ($hasPriceLevel ? ' price_level_id,' : '')
            . ($hasDescription ? ' invoice_description,' : '')
            . ($hasInternalNote ? ' internal_note,' : '')
            . ' created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "draft", ?, ?, ?,'
            . ($hasExempt ? ' ?, ?,' : '')
            . ($hasReminders ? ' ?,' : '')
            . ($hasSimplified ? ' ?,' : '')
            . ($consumerSale ? ' 1,' : '')
            . ($hasHideCustomer ? ' ?,' : '')
            . ($hasPriceLevel ? ' ?,' : '')
            . ($hasDescription ? ' ?,' : '')
            . ($hasInternalNote ? ' ?,' : '')
            . ' ?)';

        $params = [
            (string) ($data['invoice_type'] ?? 'invoice'),
            $parentInvoiceId,
            $clientId,
            isset($data['project_id']) && $data['project_id'] ? (int) $data['project_id'] : null,
            $supplierId,
            $brandingProfileId,
            (string) $data['issue_date'],
            in_array($data['invoice_type'] ?? 'invoice', ['proforma', ...InvoiceCalendar::TYPES], true) ? null : (string) ($data['tax_date'] ?? $data['issue_date']),
            (string) $data['due_date'],
            (int) $data['currency_id'],
            !empty($data['reverse_charge']) ? 1 : 0,
            !empty($data['prices_include_vat']) ? 1 : 0,
            (string) ($data['language'] ?? 'cs'),
            $data['note_above_items'] ?? null,
            $data['note_below_items'] ?? null,
            (float) ($data['advance_paid_amount'] ?? 0),
            self::clampDiscountPercent($data['discount_percent'] ?? 0),
            $manualVarsymbol,
            self::normalizePaymentVariableSymbol($data['payment_variable_symbol'] ?? null),
            self::normalizeSupplierOrderNumber($data['supplier_order_number'] ?? null),
            $paymentMethod,
            InvoiceRounding::normalize($data['rounding_mode'] ?? 'auto'),
            !empty($data['vat_classification_code']) ? (string) $data['vat_classification_code'] : null,
            !empty($data['revenue_category']) ? (string) $data['revenue_category'] : null,
            $revenueCategoryId,
        ];
        if ($hasExempt) {
            $params[] = !empty($data['income_tax_exempt']) ? 1 : 0;
            $params[] = self::normalizeExemptReason($data['income_tax_exempt_reason'] ?? null);
        }
        if ($hasReminders) {
            $params[] = array_key_exists('auto_send_reminders', $data) ? ((int) (bool) $data['auto_send_reminders']) : 1;
        }
        if ($hasSimplified) {
            $params[] = !empty($data['is_simplified']) ? 1 : 0;
        }
        if ($hasHideCustomer) {
            $params[] = $this->hideCustomerForNewDraft($data, $supplierId);
        }
        if ($hasPriceLevel) {
            $params[] = self::normalizePriceLevelId($data['price_level_id']);
        }
        if ($hasDescription) {
            $params[] = InvoiceTexts::description($data['invoice_description']);
        }
        if ($hasInternalNote) {
            $params[] = InvoiceTexts::internalNote($data['internal_note']);
        }
        $params[] = $userId;

        $insert = static function () use ($pdo, $sql, $params): int {
            $pdo->prepare($sql)->execute($params);
            return (int) $pdo->lastInsertId();
        };
        if (empty($data['tags'])) return $insert();

        return BulkTransaction::run($pdo, function () use ($insert, $supplierId, $data): int {
            $id = $insert();
            (new EntityTagRepository($this->db))->replace(TagTarget::Invoice, $supplierId, $id, $data['tags']);
            return $id;
        });
    }

    /**
     * POZN.: seznam editovatelných sloupců drž v sync s UpdateInvoiceAction::diffFields()
     * (audit „co se změnilo" v historii faktury). Přidáš-li sem user-facing sloupec,
     * přidej ho i tam, jinak ho audit detail tiše neuvede.
     */
    /**
     * @param bool $requireUnbooked Optimistický zámek (Epic F6, L1): UPDATE podmíněný
     *                              `booked_at IS NULL`. Vrací false, když doklad mezitím
     *                              někdo zaúčtoval (řádek existuje, ale booked_at je set).
     */
    public function updateDraft(int $id, array $data, bool $requireUnbooked = false): bool
    {
        // Varsymbol — měníme jen pokud je v payloadu klíč 'varsymbol' (allow null = vyčištění,
        // missing = nepsát vůbec). UpdateInvoiceAction klíč u vystavené faktury odstraní.
        $hasVarsymbol = array_key_exists('varsymbol', $data);
        $manualVarsymbol = null;
        if ($hasVarsymbol) {
            $manualVarsymbol = trim((string) ($data['varsymbol'] ?? ''));
            if ($manualVarsymbol === '') {
                $manualVarsymbol = null;
            } elseif (strlen($manualVarsymbol) > 20) {
                throw new \InvalidArgumentException('varsymbol má max 20 znaků');
            }
        }

        // Platební VS (#249) — jen když je klíč v payloadu, ať ho importy a jiné cesty
        // ukládající doklad bez tohoto pole tiše nesmažou.
        $hasPaymentVs = array_key_exists('payment_variable_symbol', $data);
        $paymentVs = $hasPaymentVs ? self::normalizePaymentVariableSymbol($data['payment_variable_symbol']) : null;

        $hasRoundingMode = array_key_exists('rounding_mode', $data);
        $roundingMode = $hasRoundingMode ? InvoiceRounding::normalize($data['rounding_mode']) : null;

        $hasPaymentMethod = array_key_exists('payment_method', $data);
        $paymentMethod = null;
        if ($hasPaymentMethod) {
            $paymentMethod = PaymentMethods::normalize($data['payment_method']);
        }

        // Typ dokladu lze měnit jen u draftu (faktura/proforma/dobropis) — viz UpdateInvoiceAction,
        // který u vystavené faktury posílá nezměněný typ. Storno/cancellation se přes update nenastaví.
        $hasType = array_key_exists('invoice_type', $data)
            && in_array((string) $data['invoice_type'], ['invoice', 'proforma', 'credit_note', 'payment_calendar', 'rent_calendar', 'advance_calendar'], true);

        $hasExempt = $this->supportsIncomeTaxExempt();
        $hasReminders = $this->supportsAutoSendReminders();
        // Na rozdíl od `income_tax_exempt` se `is_simplified` zapisuje jen když klíč v
        // payloadu JE. Příznak nastavuje editor faktury, ale doklad ukládají i jiné cesty
        // (import, opakovaná fakturace) — ty by ho bez tohoto rozlišení tiše shodily na 0.
        $hasSimplified = $this->supportsSimplified() && array_key_exists('is_simplified', $data);
        // Stejně jako `is_simplified`: jen když klíč v payloadu je, jinak by ho ostatní cesty
        // ukládající doklad (import, opakovaná fakturace) tiše smazaly.
        $hasPriceLevel = $this->supportsPriceLevel() && array_key_exists('price_level_id', $data);
        // Volba „netisknout odběratele" (migrace 2037), taky jen když klíč v payloadu je,
        // nebo když se mění příznak zjednodušeného dokladu: bez něj se volba ruší.
        $hasHideCustomer = $this->supportsHideCustomer()
            && (array_key_exists('hide_customer_on_pdf', $data) || $hasSimplified);
        // Popis faktury (#522) jen s klíčem v payloadu: importy, opakovaná fakturace ani
        // starší klienti API, kteří pole neznají, ho tak tiše nesmažou.
        $hasDescription = $this->supportsInvoiceDescription() && array_key_exists('invoice_description', $data);
        $description = $hasDescription ? InvoiceTexts::description($data['invoice_description']) : null;
        $hasInternalNote = $this->supportsInternalNote() && array_key_exists('internal_note', $data);
        $internalNote = $hasInternalNote ? InvoiceTexts::internalNote($data['internal_note']) : null;
        $currentStmt = $this->db->pdo()->prepare(
            'SELECT supplier_id, branding_profile_id, client_id, currency_id, prices_include_vat, invoice_type'
            . ($hasHideCustomer ? ', is_simplified, hide_customer_on_pdf' : '')
            . ' FROM invoices WHERE id = ?'
        );
        $currentStmt->execute([$id]);
        $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
        if ($current === false) {
            throw new \InvalidArgumentException("Invoice #$id nenalezena.");
        }
        if (
            ((int) $data['client_id'] !== (int) $current['client_id']
                || (int) $data['currency_id'] !== (int) $current['currency_id']
                || (bool) ($data['prices_include_vat'] ?? false) !== (bool) $current['prices_include_vat']
                || ($hasType && $data['invoice_type'] !== $current['invoice_type']))
            && $this->db->hasTable('sales_quote_documents')
        ) {
            $quoteLink = $this->db->pdo()->prepare(
                'SELECT 1 FROM sales_quote_documents WHERE supplier_id = ? AND invoice_id = ?
                 UNION ALL
                 SELECT 1 FROM invoice_items WHERE invoice_id = ? AND sales_quote_item_key IS NOT NULL
                 LIMIT 1',
            );
            $quoteLink->execute([$current['supplier_id'], $id, $id]);
            if ($quoteLink->fetchColumn() !== false) {
                throw new \InvalidArgumentException('U dokladu z nabídky nelze změnit typ, odběratele, měnu ani režim cen.');
            }
        }
        $brandingProfileId = array_key_exists('branding_profile_id', $data)
            ? $this->resolveBrandingProfileId($data['branding_profile_id'], (int) $current['supplier_id'])
            : ($current['branding_profile_id'] !== null ? (int) $current['branding_profile_id'] : null);

        $sql = 'UPDATE invoices SET
                client_id = ?, project_id = ?, branding_profile_id = ?,
                issue_date = ?, tax_date = ?, due_date = ?,
                currency_id = ?, reverse_charge = ?, prices_include_vat = ?, language = ?,
                note_above_items = ?, note_below_items = ?, supplier_order_number = ?,
                advance_paid_amount = ?, discount_percent = ?,
                vat_classification_code = ?, revenue_category = ?, revenue_category_id = ?'
              . ($hasExempt ? ', income_tax_exempt = ?, income_tax_exempt_reason = ?' : '')
              . ($hasReminders ? ', auto_send_reminders = ?' : '')
              . ($hasSimplified ? ', is_simplified = ?' : '')
              . ($hasHideCustomer ? ', hide_customer_on_pdf = ?' : '')
              . ($hasPriceLevel ? ', price_level_id = ?' : '')
              . ($hasVarsymbol ? ', varsymbol = ?' : '')
              . ($hasPaymentVs ? ', payment_variable_symbol = ?' : '')
              . ($hasPaymentMethod ? ', payment_method = ?' : '')
              . ($hasRoundingMode ? ', rounding_mode = ?' : '')
              . ($hasType ? ', invoice_type = ?' : '')
              . ($hasDescription ? ', invoice_description = ?' : '')
              . ($hasInternalNote ? ', internal_note = ?' : '')
              . ' WHERE id = ?'
              . ($requireUnbooked ? ' AND booked_at IS NULL' : '');

        $params = [
            (int) $data['client_id'],
            isset($data['project_id']) && $data['project_id'] ? (int) $data['project_id'] : null,
            $brandingProfileId,
            (string) $data['issue_date'],
            empty($data['tax_date']) ? null : (string) $data['tax_date'],
            (string) $data['due_date'],
            (int) $data['currency_id'],
            !empty($data['reverse_charge']) ? 1 : 0,
            !empty($data['prices_include_vat']) ? 1 : 0,
            (string) ($data['language'] ?? 'cs'),
            $data['note_above_items'] ?? null,
            $data['note_below_items'] ?? null,
            self::normalizeSupplierOrderNumber($data['supplier_order_number'] ?? null),
            (float) ($data['advance_paid_amount'] ?? 0),
            self::clampDiscountPercent($data['discount_percent'] ?? 0),
            !empty($data['vat_classification_code']) ? (string) $data['vat_classification_code'] : null,
            !empty($data['revenue_category']) ? (string) $data['revenue_category'] : null,
            isset($data['revenue_category_id']) && $data['revenue_category_id'] ? (int) $data['revenue_category_id'] : null,
        ];
        if ($hasExempt) {
            $params[] = !empty($data['income_tax_exempt']) ? 1 : 0;
            $params[] = self::normalizeExemptReason($data['income_tax_exempt_reason'] ?? null);
        }
        if ($hasReminders) {
            $params[] = array_key_exists('auto_send_reminders', $data) ? ((int) (bool) $data['auto_send_reminders']) : 1;
        }
        if ($hasSimplified) $params[] = !empty($data['is_simplified']) ? 1 : 0;
        if ($hasHideCustomer) {
            $finalSimplified = $hasSimplified ? !empty($data['is_simplified']) : !empty($current['is_simplified']);
            $hide = array_key_exists('hide_customer_on_pdf', $data)
                ? !empty($data['hide_customer_on_pdf'])
                : !empty($current['hide_customer_on_pdf']);
            $params[] = $finalSimplified && $hide ? 1 : 0;
        }
        if ($hasPriceLevel) $params[] = self::normalizePriceLevelId($data['price_level_id']);
        if ($hasVarsymbol) $params[] = $manualVarsymbol;
        if ($hasPaymentVs) $params[] = $paymentVs;
        if ($hasPaymentMethod) $params[] = $paymentMethod;
        if ($hasRoundingMode) $params[] = $roundingMode;
        if ($hasType) $params[] = (string) $data['invoice_type'];
        if ($hasDescription) $params[] = $description;
        if ($hasInternalNote) $params[] = $internalNote;
        $params[] = $id;

        $update = function () use ($sql, $params, $requireUnbooked, $id): bool {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);

            if ($requireUnbooked && $stmt->rowCount() === 0) {
                // rowCount 0 = buď booked_at podmínka nesedla, nebo identická data (MySQL
                // počítá changed rows). Rozliš dotazem — locked jen když booked_at není NULL.
                // Vědomě akceptovaný double-race: mezi UPDATE a tímto SELECTem může účetní
                // doklad zase odemknout → falešné 200 u no-op zápisu (ms okno, bez dopadu
                // na data — UPDATE nic nezměnil).
                $check = $this->db->pdo()->prepare('SELECT 1 FROM invoices WHERE id = ? AND booked_at IS NULL');
                $check->execute([$id]);
                return $check->fetchColumn() !== false;
            }
            return true;
        };
        if (!array_key_exists('tags', $data)) return $update();

        return BulkTransaction::run($this->db->pdo(), function () use ($update, $current, $id, $data): bool {
            if (!$update()) return false;
            (new EntityTagRepository($this->db))->replace(TagTarget::Invoice, (int) $current['supplier_id'], $id, $data['tags']);
            return true;
        });
    }

    /**
     * Interní texty dokladu v libovolném stavu ({@see \MyInvoice\Action\Invoice\SetInvoiceTextsAction}).
     * Hodnoty jsou už normalizované přes {@see InvoiceTexts}; zapisují se jen poslané sloupce.
     *
     * @param array<string,?string> $texts
     */
    public function updateTexts(int $invoiceId, int $supplierId, array $texts): void
    {
        $texts = array_intersect_key($texts, array_flip(InvoiceTexts::INTERNAL_FIELDS));
        if ($texts === []) {
            return;
        }
        $sets = implode(', ', array_map(static fn (string $column): string => "{$column} = ?", array_keys($texts)));
        $this->db->pdo()->prepare("UPDATE invoices SET {$sets} WHERE id = ? AND supplier_id = ?")
            ->execute([...array_values($texts), $invoiceId, $supplierId]);
    }

    /**
     * Uloží pozastávku (migrace 2409) ze vstupu {@see \MyInvoice\Service\Invoice\InvoiceRetention::input()}.
     * Částku pozastávky v procentech dopočítá {@see \MyInvoice\Service\Invoice\InvoiceCalculator::recompute()}
     * z celkové částky dokladu, proto se po zápisu musí doklad přepočítat.
     *
     * @param array{mode:?string, percent:?float, amount:float, due_date:?string, note:?string} $input
     */
    public function saveRetention(int $invoiceId, array $input): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices SET retention_mode = ?, retention_percent = ?, retention_amount = ?,
                    retention_due_date = ?, retention_note = ? WHERE id = ?'
        )->execute([
            $input['mode'],
            $input['percent'],
            $input['mode'] === null ? 0 : $input['amount'],
            $input['mode'] === null ? null : $input['due_date'],
            $input['mode'] === null ? null : $input['note'],
            $invoiceId,
        ]);
    }

    public function tagsForInvoices(int $supplierId, array $invoiceIds): array
    {
        return (new EntityTagRepository($this->db))->forEntities(TagTarget::Invoice, $supplierId, $invoiceIds);
    }

    public function delete(int $id): void
    {
        // Pojistka pro všechny cesty mazání: doklad s historií EET jde jen stornovat.
        (new \MyInvoice\Service\Eet\EetHistoryGuard($this->db))->prepareInvoiceDeletion($id);
        // ON DELETE CASCADE smaže invoice_items i work_reports
        $this->db->pdo()->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
    }

    /**
     * Přepíše položky faktury (smaže staré + insertne nové).
     *
     * Pokud má faktura header `discount_percent` > 0, po vložení uživatelských
     * položek se DOPOČÍTÁ záporná slevová položka (item_kind='discount') na každou
     * kombinaci sazba DPH + klasifikační kód — viz `materializeDiscountLines`.
     * Příchozí položky s item_kind='discount' se ignorují (sleva je vždy generovaná
     * z header pole, nikdy se neukládá z UI jako uživatelský řádek → žádné zdvojení).
     */
    /** Kód položky prodávajícího (ISDOC SellersItemIdentification) oříznutý na šířku sloupce. */
    public static function sellerItemCode(mixed $value): ?string
    {
        $code = is_scalar($value) ? trim((string) $value) : '';
        return $code === '' ? null : mb_substr($code, 0, 64);
    }

    /**
     * Snímek kódu skladové karty řádku (`stock_item_code`, migrace 2385) pro PDF. Plní se
     * kódem karty při prvním uložení řádku s kartou a drží se, dokud se karta řádku
     * nezmění: přejmenování karty uložený doklad nezmění, kopie a dobropis si nesou
     * snímek původního dokladu. Payload snímek nenastavuje, `seller_item_code` se nemění.
     *
     * @param array<string,mixed> $item
     * @param array<int,string> $cardCodes id karty => kód (sku)
     * @param array<int,array{card:int|string,stock_item_code:?string}> $storedLines id uloženého řádku => karta a snímek
     */
    private static function stockItemCodeSnapshot(array $item, array $cardCodes, array $storedLines): ?string
    {
        $cardId = (int) ($item['stock_item_id'] ?? 0);
        if ($cardId <= 0) {
            return null;
        }
        $stored = $storedLines[(int) ($item['id'] ?? 0)] ?? null;
        if ($stored !== null && (int) $stored['card'] === $cardId && $stored['stock_item_code'] !== null) {
            return $stored['stock_item_code'];
        }
        return self::sellerItemCode($cardCodes[$cardId] ?? null);
    }

    /**
     * Snímek EAN řádku (`stock_item_ean`, migrace 2480) pro PDF. EAN prodejního balení
     * v jednotce řádku, jinak EAN karty. Drží se, dokud se karta ani jednotka řádku
     * nezmění, takže pozdější změna EAN na kartě uložený doklad nezmění. Payload snímek
     * nenastavuje.
     *
     * @param array<string,mixed> $item
     * @param array<int,array{card:?string,units:array<string,string>}> $cardEans {@see stockItemEans()}
     * @param array<int,array<string,mixed>> $storedLines id uloženého řádku => karta, jednotka a snímky
     */
    private static function stockItemEanSnapshot(array $item, array $cardEans, array $storedLines): ?string
    {
        $cardId = (int) ($item['stock_item_id'] ?? 0);
        if ($cardId <= 0) {
            return null;
        }
        $unit = (string) ($item['unit'] ?? self::DEFAULT_ITEM_UNIT);
        $stored = $storedLines[(int) ($item['id'] ?? 0)] ?? null;
        if ($stored !== null && (int) $stored['card'] === $cardId && ($stored['stock_item_ean'] ?? null) !== null
            && (string) ($stored['ean_unit'] ?? '') === $unit) {
            return (string) $stored['stock_item_ean'];
        }
        $eans = $cardEans[$cardId] ?? null;
        if ($eans === null) {
            return null;
        }
        return $eans['units'][$unit] ?? $eans['card'];
    }

    /**
     * EAN skladových karet firmy a jejich prodejních balení jedním dotazem.
     *
     * @param list<int> $ids
     * @return array<int,array{card:?string,units:array<string,string>}>
     */
    private function stockItemEans(int $supplierId, array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT si.id, si.ean, u.unit_code, u.ean AS unit_ean
               FROM stock_items si
          LEFT JOIN stock_item_units u ON u.supplier_id = si.supplier_id AND u.stock_item_id = si.id
                                      AND u.is_sales_unit = 1 AND u.ean IS NOT NULL AND u.ean <> ''
              WHERE si.supplier_id = ? AND si.id IN ($in)"
        );
        $stmt->execute([$supplierId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $card = trim((string) ($row['ean'] ?? ''));
            $out[$id] ??= ['card' => $card === '' ? null : mb_substr($card, 0, 20), 'units' => []];
            if ($row['unit_code'] !== null) {
                $out[$id]['units'][(string) $row['unit_code']] = mb_substr(trim((string) $row['unit_ean']), 0, 20);
            }
        }
        return $out;
    }

    /**
     * Kódy skladových karet firmy jedním dotazem.
     *
     * @param list<int> $ids
     * @return array<int,string>
     */
    private function stockItemCodes(int $supplierId, array $ids): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, sku FROM stock_items WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$ids]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Kladné id z payloadu, jinak NULL (0, '', null i nesmysly padnou na NULL). */
    private static function positiveIdOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Ověří vazby řádků na prodávané karty majetku (1177) — replaceItems je jediné místo,
     * kde vazba vzniká, takže je to jediné místo, kde ji jde uhlídat.
     *
     * Kontroluje čtyři věci:
     *   1. nejvýš JEDEN druh karty na řádek — DB CHECK to vynutit nemůže, oba sloupce mají
     *      FK ON DELETE SET NULL (MariaDB chyba 1901, narazilo se na to už v 1094),
     *   2. karta patří TÉŽE firmě jako faktura — id přitéká z API jako cizí vstup,
     *   3. karta je prodejná (v užívání) a není prodaná JINOU fakturou — jinak by automat
     *      prodal jednu věc dvakrát a soupis k inventarizaci by lhal,
     *   4. jedna karta nejvýš na jednom řádku dokladu.
     *
     * Vlastní faktura se z bodu 3 vyjímá: po vystavení je karta ve stavu 'sold'/'disposed'
     * právě tímhle dokladem a jeho re-uložení (force-edit, přepočet) nesmí spadnout.
     *
     * @param array<mixed> $items
     * @throws \InvalidArgumentException
     */
    private function assertItemAssetLinks(int $invoiceId, array $items): void
    {
        $smallIds = [];
        $longIds  = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $small = self::positiveIdOrNull($item['small_asset_id'] ?? null);
            $long  = self::positiveIdOrNull($item['asset_id'] ?? null);
            if ($small !== null && $long !== null) {
                throw new \InvalidArgumentException(
                    'Řádek nemůže prodávat drobný i dlouhodobý majetek zároveň — vyberte jednu kartu.'
                );
            }
            if ($small !== null) {
                if (isset($smallIds[$small])) {
                    throw new \InvalidArgumentException(
                        'Tatáž karta majetku je na faktuře na více řádcích — prodat ji lze jen jednou.'
                    );
                }
                $smallIds[$small] = true;
            }
            if ($long !== null) {
                if (isset($longIds[$long])) {
                    throw new \InvalidArgumentException(
                        'Tatáž karta majetku je na faktuře na více řádcích — prodat ji lze jen jednou.'
                    );
                }
                $longIds[$long] = true;
            }
        }
        if ($smallIds === [] && $longIds === []) {
            return;
        }

        $stmt = $this->db->pdo()->prepare('SELECT supplier_id FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $supplierId = (int) ($stmt->fetchColumn() ?: 0);

        $this->assertCardsSellable('small_assets', array_keys($smallIds), $supplierId, $invoiceId, 'drobného');
        $this->assertCardsSellable('assets', array_keys($longIds), $supplierId, $invoiceId, 'dlouhodobého');
    }

    /**
     * @param list<int> $ids
     * @throws \InvalidArgumentException
     */
    private function assertCardsSellable(string $table, array $ids, int $supplierId, int $invoiceId, string $label): void
    {
        if ($ids === []) {
            return;
        }
        // Jména tabulek jsou literály z volajícího (ne user input), id jsou vázané parametry.
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, name, status, sale_invoice_id FROM {$table}
              WHERE id IN ({$placeholders}) AND supplier_id = ?"
        );
        $stmt->execute([...$ids, $supplierId]);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(int) $row['id']] = $row;
        }

        foreach ($ids as $id) {
            $card = $found[$id] ?? null;
            if ($card === null) {
                throw new \InvalidArgumentException(
                    'Karta ' . $label . ' majetku #' . $id . ' nebyla nalezena.'
                );
            }
            $soldBy = $card['sale_invoice_id'] !== null ? (int) $card['sale_invoice_id'] : null;
            if ($soldBy === $invoiceId) {
                continue;   // prodaná právě touhle fakturou — re-uložení dokladu je v pořádku
            }
            $name = (string) $card['name'];
            if ($soldBy !== null) {
                throw new \InvalidArgumentException(
                    'Majetek „' . $name . '" je už prodaný jinou fakturou (#' . $soldBy . ').'
                );
            }
            $status = (string) $card['status'];
            if ($status === 'disposed') {
                throw new \InvalidArgumentException('Majetek „' . $name . '" je vyřazený z evidence.');
            }
            if ($status !== 'in_use') {
                throw new \InvalidArgumentException(
                    'Majetek „' . $name . '" není v užívání (stav ' . $status . ') — prodat lze jen zařazený majetek.'
                );
            }
        }
    }

    /**
     * Období časového rozlišení výnosu řádku (accrual_from/accrual_to, 384). Jen úplná
     * a platná dvojice Y-m-d s from <= to; cokoli jiného = bez rozlišení. Validace na
     * vstupu API ({@see \MyInvoice\Service\Validation\InvoiceValidation}) chybu vrací
     * uživateli, tady je poslední pojistka pro interní cesty.
     *
     * @param array<string,mixed> $item
     * @return array{0:?string,1:?string}
     */
    public static function accrualPeriod(array $item): array
    {
        $pair = \MyInvoice\Service\Accounting\Accrual\AccrualPeriodDetector::normalizePair(
            $item['accrual_from'] ?? null,
            $item['accrual_to'] ?? null,
        );
        return $pair !== null ? [$pair['from'], $pair['to']] : [null, null];
    }

    /**
     * Slevové řádky pro výpočet před uložením, se stejným seskupením a
     * zaokrouhlením jako replaceItems(). Staré systémové slevové řádky ignoruje.
     *
     * @param list<array<string,mixed>> $items normalized source rows, not generated discounts
     * @return list<array{quantity:float,unit_price_without_vat:float,vat_rate_snapshot:float,item_kind:string}>
     */
    public function previewHeaderDiscountItems(array $items, float $discountPercent): array
    {
        $supportsOss = $this->supportsOssItemColumns();
        $supportsManualReview = $this->supportsOssManualReview();
        $vatRates = $this->loadVatRates();
        $discountItems = [];
        foreach (array_values($items) as $item) {
            if (!is_array($item) || InvoiceItemKind::of($item) !== InvoiceItemKind::STANDARD) {
                continue;
            }
            $rateId = (int) ($item['vat_rate_id'] ?? 0);
            $oss = $supportsOss ? self::ossItemParams($item, $supportsManualReview) : [];
            $discountItems[] = array_replace($item, [
                'vat_rate_snapshot' => (float) ($vatRates[$rateId] ?? $item['vat_rate_snapshot'] ?? 0),
                '_header_discount_oss_params' => $oss,
            ]);
        }
        $groups = InvoiceHeaderDiscount::groups($discountItems, $supportsOss);
        return InvoiceHeaderDiscount::calculationItems($groups, self::clampDiscountPercent($discountPercent));
    }

    /**
     * Záloha odpočtového řádku (`advance_invoice_id`, čerpání záloh) přežije uložení položek
     * (DELETE + INSERT). Řádek si smí ponechat jen zálohu, kterou už některý řádek faktury
     * nesl: vazbu na jinou nebo cizí proformu klient nepodstrčí, nové čerpání vzniká jen
     * čerpáním záloh ({@see \MyInvoice\Service\Invoice\AdvancePartialDrawdown}). Klient, který
     * zálohu řádku nevrací (starší API, úprava položek přes MCP), ji dostane podle shodného
     * popisu a sazby uloženého odpočtového řádku. Bez toho by faktura čerpající víc záloh
     * po uložení ztratila čerpání a záporné řádky by se zaúčtovaly jako snížení výnosu.
     *
     * @param array<array-key,mixed> $items
     * @return array<array-key,mixed>
     */
    public function carryAdvanceLinks(int $invoiceId, array $items): array
    {
        if (!$this->supportsAdvanceDraw()) {
            return $items;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT advance_invoice_id, description, vat_rate_id FROM invoice_items
              WHERE invoice_id = ? AND advance_invoice_id IS NOT NULL ORDER BY order_index, id'
        );
        $stmt->execute([$invoiceId]);
        $pool = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $allowed = [];
        foreach ($pool as $row) {
            $allowed[(int) $row['advance_invoice_id']] = true;
        }
        $take = static function (array &$pool, ?int $advance, string $description, int $rateId): ?int {
            foreach ($pool as $i => $row) {
                if ((string) $row['description'] === $description && (int) $row['vat_rate_id'] === $rateId
                    && ($advance === null || (int) $row['advance_invoice_id'] === $advance)) {
                    unset($pool[$i]);
                    return (int) $row['advance_invoice_id'];
                }
            }
            return null;
        };
        $isDeduction = static fn (array $item): bool => !InvoiceItemKind::isText($item)
            && ($item['item_kind'] ?? 'standard') !== 'discount'
            && (float) ($item['unit_price_without_vat'] ?? 0) * (float) ($item['quantity'] ?? 1) < 0;
        $pending = [];
        foreach ($items as $k => $item) {
            if (!is_array($item)) {
                continue;
            }
            $given = (int) ($item['advance_invoice_id'] ?? 0);
            $item['advance_invoice_id'] = null;
            if ($isDeduction($item)) {
                if ($given > 0 && isset($allowed[$given])) {
                    $item['advance_invoice_id'] = $given;
                    $take($pool, $given, (string) ($item['description'] ?? ''), (int) ($item['vat_rate_id'] ?? 0));
                } elseif (!array_key_exists('advance_invoice_id', (array) $items[$k])) {
                    $pending[] = $k;
                }
            }
            $items[$k] = $item;
        }
        foreach ($pending as $k) {
            $items[$k]['advance_invoice_id'] = $take($pool, null, (string) ($items[$k]['description'] ?? ''), (int) ($items[$k]['vat_rate_id'] ?? 0));
        }
        return $items;
    }

    public function replaceItems(int $invoiceId, array $items): void
    {
        $pdo = $this->db->pdo();
        if (!$this->db->hasColumn('invoice_items', 'sales_quote_item_key') || QuoteInvoiceOrigin::rows($pdo, $invoiceId) === []) {
            $this->writeItems($invoiceId, $items);
            return;
        }

        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $lock = $pdo->prepare('SELECT id FROM invoices WHERE id = ? FOR UPDATE');
            $lock->execute([$invoiceId]);
            $existing = $pdo->prepare('SELECT id FROM invoice_items WHERE invoice_id = ? FOR UPDATE');
            $existing->execute([$invoiceId]);
            $keys = QuoteInvoiceOrigin::keepKeys(
                QuoteInvoiceOrigin::rows($pdo, $invoiceId, lock: true),
                $items,
                $existing->fetchAll(PDO::FETCH_COLUMN),
            );
            $this->writeItems($invoiceId, $items);
            QuoteInvoiceOrigin::writeKeys($pdo, $invoiceId, $keys);
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function writeItems(int $invoiceId, array $items): void
    {
        $pdo = $this->db->pdo();

        $supportsBilling = $this->supportsWorkReportBilling();
        if ($supportsBilling) {
            // Vazba výkazu je stabilní i po DELETE + INSERT. Z cizí faktury ji převzít nelze.
            $reportStmt = $pdo->prepare('SELECT id FROM work_reports WHERE invoice_id = ?');
            $reportStmt->execute([$invoiceId]);
            $reportId = (int) ($reportStmt->fetchColumn() ?: 0);
            $storedLinks = array_column($this->itemsFor($invoiceId), null, 'id');
            $seenBillingKeys = [];
            foreach ($items as &$item) {
                $storedItem = $storedLinks[(int) ($item['id'] ?? 0)] ?? [];
                foreach (['linked_work_report_id', 'work_report_billing_key'] as $key) {
                    if (!array_key_exists($key, $item) && array_key_exists($key, $storedItem)) $item[$key] = $storedItem[$key];
                }
                if (!empty($item['linked_work_report_id']) && (int) $item['linked_work_report_id'] !== $reportId) {
                    throw new \InvalidArgumentException('Výkaz položky nepatří této faktuře.');
                }
                $key = $item['work_report_billing_key'] ?? null;
                if ($key !== null && (empty($item['linked_work_report_id']) || !preg_match('/^(fixed|band:[0-9]{1,3})$/D', (string) $key) || isset($seenBillingKeys[$key]))) {
                    throw new \InvalidArgumentException('Neplatná nebo duplicitní vazba účtování výkazu.');
                }
                if ($key !== null) $seenBillingKeys[$key] = true;
            }
            unset($item);

        }

        // Textový řádek (InvoiceItemKind::TEXT) se zapisuje vždy vynulovaný: popis + sazba,
        // nic dalšího. Normalizace před TimeBilling, ať z něj nevznikne časová položka.
        $items = array_map(
            static fn (array $item): array => TimeBilling::normalizeInvoiceItem(InvoiceItemKind::normalize($item)),
            array_values($items),
        );

        // Záloha odpočtového řádku (čerpání záloh): jen ta, kterou už řádky faktury nesly.
        $items = $this->carryAdvanceLinks($invoiceId, $items);

        // Vazby na karty majetku (1177) se ověřují PŘED smazáním starých řádků — chybná vazba
        // tak nechá fakturu netknutou, místo aby ji nechala bez položek.
        $this->assertItemAssetLinks($invoiceId, $items);
        $owner = $pdo->prepare('SELECT supplier_id FROM invoices WHERE id = ?');
        $owner->execute([$invoiceId]);
        $ownerId = (int) $owner->fetchColumn();
        $supportsFees = $this->supportsRecyclingFees();
        $bad = (new \MyInvoice\Http\TenantReferenceGuard($this->db))->itemViolations(
            $ownerId, $items, $supportsFees ? ['stock_item_id', 'warehouse_id', 'fee_type_id'] : ['stock_item_id', 'warehouse_id'],
        );
        if ($bad !== []) {
            throw new \InvalidArgumentException(\MyInvoice\Http\TenantReferenceGuard::message($bad));
        }
        // Účet položky (F1, migrace 1948): v rozvrhu firmy, aktivní, mimo saldokonto.
        // Ověří se PŘED smazáním starých řádků, chyba nechá fakturu netknutou.
        $revenueAccounts = [];
        $productDefaults = new \MyInvoice\Service\Accounting\Product\ProductPostingDefaults($this->db);
        foreach ($items as $i => $item) {
            if (InvoiceItemKind::of($item) !== InvoiceItemKind::STANDARD) {
                continue;   // slevový řádek se generuje níž, účet dědí; textový žádný nemá
            }
            try {
                $revenueAccounts[$i] = $productDefaults->validateIssuedItemAccount(
                    $ownerId,
                    $item['revenue_account_code'] ?? null,
                );
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException('Položka ' . ($i + 1) . ': ' . $e->getMessage(), 0, $e);
            }
        }
        // Protiúčet a předkontace řádku: jen tvar, PŘED smazáním starých řádků.
        $postingFields = [];
        foreach ($items as $i => $item) {
            try {
                $postingFields[$i] = InvoiceItemKind::of($item) === InvoiceItemKind::STANDARD
                    ? ItemPostingAccounts::normalizeInput($item)
                    : ['counter_account_code' => null, 'posting_rule_key' => null];
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException('Položka ' . ($i + 1) . ': ' . $e->getMessage(), 0, $e);
            }
        }
        // Víceúčelový poukaz (§ 37c ZDPH) se při prodeji nedaní: nenulová sazba je chyba
        // vstupu, nic se tiše nepřepočítává. Ověří se PŘED smazáním starých řádků.
        $standardItems = array_filter($items, static fn (array $item): bool => InvoiceItemKind::of($item) === InvoiceItemKind::STANDARD);
        $stockItemIds = array_map(static fn (array $item): int => (int) ($item['stock_item_id'] ?? 0), $standardItems);
        $stockItemIds = array_values(array_unique(array_filter($stockItemIds, static fn (int $id): bool => $id > 0)));
        $voucherCards = \MyInvoice\Service\Invoice\MultiPurposeVoucher::stockItemIds(
            $pdo,
            $ownerId,
            $stockItemIds,
        );
        $vatRates = $this->loadVatRates();
        foreach ($standardItems as $i => $item) {
            if (isset($voucherCards[(int) ($item['stock_item_id'] ?? 0)])
                && (int) round(abs((float) ($vatRates[(int) ($item['vat_rate_id'] ?? 0)] ?? 0)) * 100) !== 0) {
                throw new \InvalidArgumentException('Položka ' . ($i + 1) . ': ' . \MyInvoice\Service\Invoice\MultiPurposeVoucher::TAXED_LINE_MESSAGE);
            }
        }
        $cardCodes = $cardEans = $storedLines = [];
        $storesOrderOrigin = $this->db->hasColumn('invoice_items', 'sales_order_line_uuid');
        if ($stockItemIds !== []) {
            $cardCodes = $this->stockItemCodes($ownerId, $stockItemIds);
            $cardEans = $this->stockItemEans($ownerId, $stockItemIds);
            $storedLinesStmt = $pdo->prepare(
                'SELECT id, stock_item_id AS card, stock_item_code, stock_item_ean, unit AS ean_unit'
                . ($storesOrderOrigin ? ', sales_order_line_uuid, warehouse_id, unit, quantity' : '')
                . ' FROM invoice_items WHERE invoice_id = ? AND (stock_item_code IS NOT NULL OR stock_item_ean IS NOT NULL'
                . ($storesOrderOrigin ? ' OR sales_order_line_uuid IS NOT NULL' : '') . ')',
            );
            $storedLinesStmt->execute([$invoiceId]);
            $storedLines = $storedLinesStmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        }

        // Řádky výdejek ukazují na řádky dokladu (FK ON DELETE SET NULL) a DELETE níž by
        // jejich vazbu vynuloval. Na ní stojí rezervace, prodeje karty i Intrastat.
        $stockLinks = $this->stockLineLinks($invoiceId);
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$invoiceId]);

        $supportsOss = $this->supportsOssItemColumns();
        $supportsManualReview = $this->supportsOssManualReview();

        // Sloupce se skládají místo tří ručně psaných variant SQL: guard na příznak
        // „k ručnímu posouzení" je samostatný (viz supportsOssManualReview()), takže by
        // ručních variant přibývalo s každým dalším OSS sloupcem a počet otazníků by se
        // s nimi rozešel. Pořadí je zároveň pořadím hodnot z ossItemParams().
        $ossColumns = $supportsOss
            ? [
                'oss_applicable', 'oss_consumer_country', 'oss_rate_type', 'oss_supply_type',
                'oss_exchange_rate', 'oss_exchange_rate_date', 'oss_taxable_amount_return',
                'oss_vat_amount_return', 'oss_original_period',
            ]
            : [];
        if ($supportsManualReview) {
            $ossColumns[] = 'oss_needs_manual_review';
        }
        // Výběr sériových čísel / šarží (2016) jde za OSS sloupce, slevové řádky ho nemají.
        $supportsTracking = $this->supportsItemTracking();
        if ($supportsTracking) {
            $ossColumns[] = 'tracking_json';
        }
        // Ceníková cena a sleva řádku (2035), procento dopočítá LineDiscount.
        $supportsLineDiscount = $this->supportsLineDiscount();
        if ($supportsLineDiscount) {
            $ossColumns[] = \MyInvoice\Service\Invoice\LineDiscount::LIST_COLUMN;
            $ossColumns[] = \MyInvoice\Service\Invoice\LineDiscount::PERCENT_COLUMN;
        }
        $supportsManualPrice = $this->supportsManualPrice();
        if ($supportsManualPrice) {
            $ossColumns[] = 'manual_price';
        }

        if ($supportsBilling) array_push($ossColumns, 'linked_work_report_id', 'work_report_billing_key');
        $supportsAdvanceDraw = $this->supportsAdvanceDraw();
        if ($supportsAdvanceDraw) {
            $ossColumns[] = 'advance_invoice_id';
        }

        $stmt = $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, description, quantity, duration_minutes, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index, item_kind, vat_classification_code,
                 stock_item_id, warehouse_id, small_asset_id, asset_id, accrual_from, accrual_to, revenue_account_code, seller_item_code,
                 counter_account_code, posting_rule_key, stock_item_code, stock_item_ean'
            . ($ossColumns !== [] ? ', ' . implode(', ', $ossColumns) : '')
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?'
            . str_repeat(', ?', count($ossColumns))
            . ')'
        );

        $textRateId = InvoiceItemKind::textRowRateId($items, $pdo, $vatRates);

        // Reverse charge + země klienta + jazyk + sleva — z hlavičky.
        //   Klasifikační kód: CZ klient → '1'/'2'/'3' (tuzemsko podle sazby)
        //                     EU klient s 0% → '22' (služby), non-EU s 0% → '26' (vývoz)
        $metaStmt = $pdo->prepare(
            'SELECT i.supplier_id, i.reverse_charge, i.discount_percent, i.language, co.iso2, i.status,
                    COALESCE(i.tax_date, i.issue_date) AS doc_date
               FROM invoices i
               JOIN clients c    ON c.id  = i.client_id
               JOIN countries co ON co.id = c.country_id
              WHERE i.id = ?'
        );
        $metaStmt->execute([$invoiceId]);
        $meta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: ['supplier_id' => 0, 'reverse_charge' => 0, 'discount_percent' => 0, 'language' => 'cs', 'iso2' => 'CZ', 'doc_date' => null];
        $reverseCharge = (bool) $meta['reverse_charge'];
        // Neplátce ani identifikovaná osoba tuzemské plnění do přiznání nedává: řádek bez
        // kódu, pro který výchozí klasifikace nic nenašla (sazba 0 %), dostane „mimo".
        // Bez kódu by ho přiznání hlásilo jako „neklasifikovaný řádek, nezahrnut na ř. 50".
        $tenantOutsideVat = self::tenantSalesOutsideVat(
            $pdo,
            (int) ($meta['supplier_id'] ?? 0),
            !empty($meta['doc_date']) ? (string) $meta['doc_date'] : null,
            $reverseCharge,
            (string) ($meta['iso2'] ?? 'CZ'),
        );
        // Příznak „cenu zadá člověk" (2265) nese jen koncept, viz InvoiceAmountPolicy.
        $isDraft = ($meta['status'] ?? 'draft') === 'draft';
        $countryIso = (string) ($meta['iso2'] ?? 'CZ');
        $discountPercent = self::clampDiscountPercent($meta['discount_percent'] ?? 0);
        $language = (string) ($meta['language'] ?? 'cs');
        // Základní sazba pro ROK DOKLADU z číselníku daňových konstant — určuje, kdy sazba
        // na řádku znamená „tuzemská základní" (ř. 1) a kdy sníženou (ř. 2). Shodně
        // s přijatou stranou ({@see PurchaseInvoiceRepository::replaceItems()}); natvrdo
        // 21 by po změně § 47 ZDPH tiše přeřadilo celý doklad na špatný řádek přiznání.
        $docYear = !empty($meta['doc_date']) ? (int) substr((string) $meta['doc_date'], 0, 4) : (int) date('Y');
        $standardRate = $this->taxConstants->vatRateStandard($docYear);

        // Skupiny slevy připravuje společná čistá kalkulace, kterou používá i preflight limitů.
        $discountSourceItems = [];
        $newItemIds = [];
        $orderLineKeys = [];
        $maxOrder = -1;
        $accrualPeriods = [];

        foreach (array_values($items) as $i => $item) {
            // Systémové slevové řádky z UI ignorujeme — generují se z header pole níže.
            if (($item['item_kind'] ?? 'standard') === 'discount') {
                continue;
            }
            if (InvoiceItemKind::isText($item)) {
                // Textový řádek: jen popis na svém místě. Bez klasifikace, OSS, skladu,
                // majetku, účtu a období; do slevy ani do období slevy nevstupuje.
                $vatRateId = $textRateId;
                $orderIndex = (int) ($item['order_index'] ?? $i);
                $params = [
                    $invoiceId, (string) $item['description'], 0.0, null, '', 0.0,
                    $vatRateId, $vatRates[$vatRateId] ?? 0.0, $orderIndex, InvoiceItemKind::TEXT,
                    null, null, null, null, null, null, null, null, null, null, null, null, null,
                ];
                if ($supportsOss) {
                    $params = array_merge($params, self::ossItemParams($item, $supportsManualReview));
                }
                if ($supportsTracking) {
                    $params[] = null;
                }
                if ($supportsLineDiscount) {
                    array_push($params, null, null);
                }
                if ($supportsManualPrice) {
                    $params[] = 0;
                }
                array_push($params, null, null);
                if ($supportsAdvanceDraw) {
                    $params[] = null;
                }
                $stmt->execute($params);
                $newItemIds[$i] = (int) $pdo->lastInsertId();
                $maxOrder = max($maxOrder, $orderIndex);
                continue;
            }
            $vatRateId = (int) ($item['vat_rate_id'] ?? 0);
            $rate = $vatRates[$vatRateId] ?? 0.0;
            // Auto-klasifikace pro DPH přiznání / KH — bez ní by faktura nedorazila
            // do výkazů (VatClassificationMapper SKIPNE řádky s code=NULL).
            //
            // U OSS řádku se ale TUZEMSKÝ default NEDOSAZUJE. Plnění se vykazuje v OSS
            // podání, ne v českém přiznání ani v KH, takže by kód byl mrtvá metadata —
            // a v okamžiku, kdy někdo `oss_applicable` zhasne, přestane řádek filtr
            // `VatLedgerService` držet a s dosazenou '1' by cizí daň dopadla na ř. 1.
            // Shodně s importem ({@see \MyInvoice\Service\Import\InvoiceImportService}),
            // který tuhle větev řeší stejně; ručně zadaný kód má přednost i tady.
            //
            // Víceúčelový poukaz klasifikaci nenese NIKDY, ani ručně zadanou: jeho převod
            // není plněním (§ 37c ZDPH) a do přiznání ani KH nepatří (MultiPurposeVoucher).
            $isVoucher = isset($voucherCards[(int) ($item['stock_item_id'] ?? 0)]);
            $explicitCode = ($item['vat_classification_code'] ?? null) !== null;
            $code = match (true) {
                $isVoucher                      => null,
                $explicitCode                   => $item['vat_classification_code'],
                !empty($item['oss_applicable']) => null,
                default                         => self::defaultSaleClassificationCode(
                    $rate,
                    $reverseCharge,
                    $countryIso,
                    (string) ($item['unit'] ?? '') ?: null,
                    $standardRate,
                ) ?? self::outsideScopeCodeIf($tenantOutsideVat),
            };
            $assetId = self::positiveIdOrNull($item['asset_id'] ?? null);
            // § 76/4 ZDPH: prodej DLOUHODOBÉHO majetku se vylučuje z výpočtu koeficientu —
            // číselník na to má varianty '1m'/'2m' (tatáž řádka přiznání i sekce KH jako
            // '1'/'2', liší se jen tímhle). Jen když kód NEPŘIŠEL z payloadu: ruční volba
            // účetní má přednost (a `??` sám o sobě ruční '1' od defaultního '1' nerozliší).
            // Drobný majetek se sem NEPOČÍTÁ — pořízením šel do spotřeby (501), dlouhodobým
            // majetkem nikdy nebyl, takže se z koeficientu nevylučuje.
            if (!$explicitCode && $assetId !== null && ($code === '1' || $code === '2')) {
                $code .= 'm';
            }
            $orderIndex = (int) ($item['order_index'] ?? $i);
            $params = [
                $invoiceId,
                (string) ($item['description'] ?? ''),
                (float) ($item['quantity'] ?? 1),
                $item['duration_minutes'],
                (string) ($item['unit'] ?? self::DEFAULT_ITEM_UNIT),
                (float) ($item['unit_price_without_vat'] ?? 0),
                $vatRateId,
                $rate,
                $orderIndex,
                'standard',
                $code !== null ? (string) $code : null,
                // Vazba na skladovou kartu (Epic SKLAD, B5) — řídí auto-výdejku.
                isset($item['stock_item_id']) && (int) $item['stock_item_id'] > 0 ? (int) $item['stock_item_id'] : null,
                isset($item['warehouse_id']) && (int) $item['warehouse_id'] > 0 ? (int) $item['warehouse_id'] : null,
                // Vazba na prodávanou kartu majetku (1177) — řídí výnosový účet i automat prodeje.
                self::positiveIdOrNull($item['small_asset_id'] ?? null),
                $assetId,
                ...self::accrualPeriod($item),
                $revenueAccounts[$i] ?? null,
                self::sellerItemCode($item['seller_item_code'] ?? null),
                // Protiúčet a předkontace řádku (zaúčtování při zadání faktury). Platnost
                // účtů vůči osnově ověřuje PostingService při zaúčtování.
                $postingFields[$i]['counter_account_code'],
                $postingFields[$i]['posting_rule_key'],
                self::stockItemCodeSnapshot($item, $cardCodes, $storedLines),
                self::stockItemEanSnapshot($item, $cardEans, $storedLines),
            ];
            $accrualPeriods[implode('|', self::accrualPeriod($item))] = self::accrualPeriod($item);
            if ($supportsOss) {
                $params = array_merge($params, self::ossItemParams($item, $supportsManualReview));
            }
            if ($supportsTracking) {
                $params[] = \MyInvoice\Service\Stock\InvoiceItemTracking::payloadJson($item);
            }
            if ($supportsLineDiscount) {
                array_push($params, ...\MyInvoice\Service\Invoice\LineDiscount::columns($item));
            }
            if ($supportsManualPrice) {
                // Příznak platí jen dokud cena chybí: první zadaná cena ho zhasne.
                $params[] = $isDraft && !empty($item['manual_price']) && (float) ($item['unit_price_without_vat'] ?? 0) === 0.0 ? 1 : 0;
            }
            if ($supportsBilling) array_push($params, $item['linked_work_report_id'] ?? null, $item['work_report_billing_key'] ?? null);
            if ($supportsAdvanceDraw) {
                $params[] = self::positiveIdOrNull($item['advance_invoice_id'] ?? null);
            }
            $stmt->execute($params);
            $newItemIds[$i] = (int) $pdo->lastInsertId();
            $originKey = \MyInvoice\Service\Stock\SalesOrderInvoiceOrigin::matchingKey($item, $storedLines);
            if ($originKey !== null && !isset($orderLineKeys[$originKey])) {
                $orderLineKeys[$originKey] = $newItemIds[$i];
            }

            $maxOrder = max($maxOrder, $orderIndex);
            if ($discountPercent > 0) {
                $oss = $supportsOss ? self::ossItemParams($item, $supportsManualReview) : [];
                $discountSourceItems[] = array_replace($item, [
                    'vat_rate_snapshot' => $rate,
                    'vat_classification_code' => $code,
                    '_header_discount_oss_params' => $oss,
                ]);
            }
        }

        $discountGroups = InvoiceHeaderDiscount::groups($discountSourceItems, $supportsOss);
        if ($discountPercent > 0 && $discountGroups !== []) {
            $this->materializeDiscountLines(
                $stmt,
                $invoiceId,
                $discountPercent,
                $discountGroups,
                $maxOrder + 1,
                $language,
                $supportsOss,
                count($accrualPeriods) === 1 ? reset($accrualPeriods) : [null, null],
            );
        }
        $this->relinkStockLines($invoiceId, $stockLinks);
        \MyInvoice\Service\Stock\SalesOrderInvoiceOrigin::writeKeys($pdo, $invoiceId, array_flip($orderLineKeys));
        if ($supportsFees) {
            $this->writeRecyclingFeeLinks(array_values($items), $newItemIds);
        }
    }

    /**
     * Řádky recyklačního příspěvku (2408): typ, snímek sazby a vazba na řádek zboží se
     * zapíšou po vložení všech řádků, protože id řádku zboží vzniká až tím INSERTem.
     * Vazba přichází indexem v payloadu, nebo id uloženého řádku
     * ({@see \MyInvoice\Service\Invoice\RecyclingFeeLines::parentIndexes()}).
     *
     * @param list<mixed> $items
     * @param array<int,int> $newItemIds index v payloadu => nové id řádku
     */
    private function writeRecyclingFeeLinks(array $items, array $newItemIds): void
    {
        $links = \MyInvoice\Service\Invoice\RecyclingFeeLines::parentIndexes($items);
        $stmt = null;
        foreach ($items as $i => $item) {
            if (!is_array($item) || !isset($newItemIds[$i]) || InvoiceItemKind::of($item) !== InvoiceItemKind::STANDARD) {
                continue;
            }
            $cols = \MyInvoice\Service\Invoice\RecyclingFeeLines::feeColumns($item);
            if ($cols === null) {
                continue;
            }
            $stmt ??= $this->db->pdo()->prepare(
                'UPDATE invoice_items SET fee_type_id = ?, fee_rate_basis = ?, fee_weight_kg = ?, fee_rate = ?,
                        fee_rate_currency = ?, fee_exchange_rate = ?, parent_item_id = ?
                  WHERE id = ?'
            );
            $parent = isset($links[$i]) ? ($newItemIds[$links[$i]] ?? null) : null;
            $stmt->execute([...array_values($cols), $parent, $newItemIds[$i]]);
        }
    }

    /**
     * Řádky skladových dokladů navázané na řádky faktury, s pořadím skladového řádku
     * mezi řádky se stejnou kartou, jednotkou a množstvím ({@see stockItemSlots()}).
     *
     * @return array<string,list<int>> slot => id řádků skladových dokladů
     */
    private function stockLineLinks(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT l.id, l.invoice_item_id
               FROM stock_document_lines l
               JOIN invoice_items ii ON ii.id = l.invoice_item_id
              WHERE ii.invoice_id = ?
              ORDER BY l.id'
        );
        $stmt->execute([$invoiceId]);
        $lines = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($lines === []) {
            return [];
        }
        $slotOf = array_flip($this->stockItemSlots($invoiceId));
        $links = [];
        foreach ($lines as $line) {
            $slot = $slotOf[(int) $line['invoice_item_id']] ?? null;
            if ($slot !== null) {
                $links[$slot][] = (int) $line['id'];
            }
        }
        return $links;
    }

    /**
     * Po DELETE + INSERT vrátí řádky skladových dokladů na nový řádek faktury ve stejném
     * slotu. Řádek, který v novém dokladu nemá protějšek, zůstane bez vazby jako dřív;
     * u vystavené faktury takovou úpravu odmítne {@see \MyInvoice\Service\Stock\IssuedInvoiceStockGuard}.
     *
     * @param array<string,list<int>> $links
     */
    private function relinkStockLines(int $invoiceId, array $links): void
    {
        if ($links === []) {
            return;
        }
        $update = $this->db->pdo()->prepare('UPDATE stock_document_lines SET invoice_item_id = ? WHERE id = ?');
        foreach ($this->stockItemSlots($invoiceId) as $slot => $itemId) {
            foreach ($links[$slot] ?? [] as $lineId) {
                $update->execute([$itemId, $lineId]);
            }
        }
    }

    /**
     * Skladové řádky faktury podle slotu „karta|jednotka|množství#pořadí". Id řádků se
     * při každé úpravě mění, slot zůstává, dokud se nezmění skladová část řádku.
     *
     * @return array<string,int> slot => invoice_items.id
     */
    private function stockItemSlots(int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, stock_item_id, unit, quantity FROM invoice_items
              WHERE invoice_id = ? AND stock_item_id IS NOT NULL
              ORDER BY order_index, id'
        );
        $stmt->execute([$invoiceId]);
        $slots = [];
        $seen = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = $row['stock_item_id'] . '|' . $row['unit'] . '|' . number_format((float) $row['quantity'], 3, '.', '');
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $slots[$key . '#' . $seen[$key]] = (int) $row['id'];
        }
        return $slots;
    }

    /**
     * Vloží záporné slevové položky (item_kind='discount') — jednu na každou skupinu
     * (sazba DPH + klasifikační kód). unit_price = -round(báze * pct/100, 2), množství 1.
     * Díky tomu sleva sníží základ i DPH v dané sazbě a propíše se do všech DPH výkazů
     * (sumují invoice_items). Per-sazbu split = nutný pro správné DPH u smíšených sazeb.
     *
     * @param array<string, array{vat_rate_id:int, snapshot:float, code:?string, base:float}> $groups
     */
    private function materializeDiscountLines(
        \PDOStatement $stmt,
        int $invoiceId,
        float $discountPercent,
        array $groups,
        int $startOrder,
        string $language,
        bool $supportsOss,
        array $accrualPeriod = [null, null],
    ): void {
        $label = self::discountLabel($discountPercent, $language);
        $order = $startOrder;
        foreach (InvoiceHeaderDiscount::discountGroups($groups, $discountPercent) as $g) {
            $disc = (float) $g['discount'];
            $params = [
                $invoiceId,
                $label,
                1.0,
                null,
                '',
                -$disc,
                $g['vat_rate_id'],
                $g['snapshot'],
                $order++,
                'discount',
                $g['code'] !== null ? (string) $g['code'] : null,
                // Slevový řádek nikdy nenese skladovou vazbu ani vazbu na kartu majetku
                // (sleva se generuje per sazba DPH, ne per položka — není ke které kartě).
                null,
                null,
                null,
                null,
                // Období časového rozlišení: sleva z hlavičky snižuje výnos všech řádků,
                // takže jejich společné období zdědí; při různých obdobích zůstane bez něj.
                ...$accrualPeriod,
                // Výnosový účet (F1): sleva vlastní účet nemá, zaúčtování ji rozpustí do účtů
                // zlevněných položek (IssuedDiscountAllocation).
                null,
                null,
                // Protiúčet ani předkontaci sleva nemá, dědí je doklad.
                null,
                null,
                null,   // snímek kódu karty: sleva kartu nemá
                null,   // ani snímek EAN
            ];
            if ($supportsOss && isset($g['oss']) && is_array($g['oss'])) {
                $oss = $g['oss'];
                foreach ([6, 7] as $amountIndex) {
                    if ($oss[$amountIndex] !== null) {
                        $oss[$amountIndex] = -round((float) $oss[$amountIndex] * $discountPercent / 100.0, 2);
                    }
                }
                $params = array_merge($params, $oss);
            }
            if ($this->supportsItemTracking()) {
                $params[] = null;   // slevový řádek nemá výběr sériových čísel
            }
            if ($this->supportsLineDiscount()) {
                array_push($params, null, null);   // hlavičková sleva není sleva z ceníku
            }
            if ($this->supportsManualPrice()) {
                $params[] = 0;
            }
            array_push($params, null, null);
            if ($this->supportsAdvanceDraw()) {
                $params[] = null;   // slevový řádek žádnou zálohu nečerpá
            }
            $stmt->execute($params);
        }
    }

    /**
     * Hodnoty OSS sloupců v pořadí, ve kterém je skládá {@see replaceItems()}.
     *
     * `$withManualReview` přidá na KONEC příznak „k ručnímu posouzení" (migrace 1293).
     * Na konec schválně: indexy 6 a 7 (ruční základ a DPH do podání) se v seskupování
     * slevových řádků adresují číslem, takže vložení kamkoli jinam by slevu rozhodilo.
     * Slevový řádek příznak dědí po své skupině — je to táž nerozhodnutá dodávka,
     * jen s opačným znaménkem.
     *
     * @return list<mixed>
     */
    private static function ossItemParams(array $item, bool $withManualReview): array
    {
        $applicable = !empty($item['oss_applicable']) ? 1 : 0;

        // Příznak „k ručnímu posouzení" má DVA legitimní zdroje a oba se respektují:
        //
        //  1. `oss_needs_manual_review` z payloadu = kanál, který doklad zakládá, NEDOKÁZAL
        //     určit místo plnění. Platí NEZÁVISLE na `oss_applicable`, a to je podstatné:
        //     u cronu opakovaných faktur, iDokladu, Fakturoidu i AI extrakce je řádek
        //     s `oss_applicable = 0` a rozsvíceným příznakem JEDINÉ povolené „nevím"
        //     ({@see \MyInvoice\Service\Invoice\RecurringInvoiceGenerator::ossColumnsFor()} —
        //     odmítnutí nesmí zastavit cron, tak řádek zůstane mimo OSS, ale označený).
        //     Dřívější podmínka `$applicable === 1 && …` přesně tohle „nevím" při zápisu
        //     zahazovala, takže z nerozhodnutého řádku byl v datech řádek rozhodnutý —
        //     a hromadná editace, která ho má najít, o něm nevěděla.
        //
        //     Zhasnout příznak proto musí ten, kdo se ROZHODL: editor posílá
        //     `oss_needs_manual_review: false` sám, jakmile uživatel OSS na položce vypne
        //     (InvoiceEditor.vue, hlídá {@see \MyInvoice\Tests\Architecture\InvoiceEditorOssPayloadContractTest}),
        //     a hromadná akce má na totéž `clear_needs_review`. Repozitář si rozhodnutí
        //     nedomýšlí za ně.
        //  2. `oss_document_contradiction` = kontrola soudržnosti CELÉHO dokladu
        //     ({@see \MyInvoice\Service\Oss\OssDocumentCoherence}), která označuje i řádek
        //     TUZEMSKÝ — právě ten má člověk prověřit, a import ho tak značí od začátku.
        //     Nese ji vlastní klíč, protože ji nepočítá payload, ale server při KAŽDÉM
        //     uložení znovu: opravou sazby rozpor zmizí a příznak s ním.
        $review = $withManualReview
            ? [!empty($item['oss_needs_manual_review']) || !empty($item['oss_document_contradiction']) ? 1 : 0]
            : [];

        if ($applicable === 0) {
            return array_merge([0, null, null, null, null, null, null, null, null], $review);
        }

        $country = strtoupper(trim((string) ($item['oss_consumer_country'] ?? '')));
        $country = preg_match('/^[A-Z]{2}$/', $country) ? $country : null;
        $rateType = trim((string) ($item['oss_rate_type'] ?? '')) ?: null;
        $supplyType = (string) ($item['oss_supply_type'] ?? '');
        $supplyType = in_array($supplyType, ['goods', 'services'], true) ? $supplyType : null;
        $rate = isset($item['oss_exchange_rate']) && is_numeric($item['oss_exchange_rate'])
            ? (float) $item['oss_exchange_rate'] : null;
        $rateDate = self::dateOrNull($item['oss_exchange_rate_date'] ?? null);
        $taxable = isset($item['oss_taxable_amount_return']) && is_numeric($item['oss_taxable_amount_return'])
            ? (float) $item['oss_taxable_amount_return'] : null;
        $vat = isset($item['oss_vat_amount_return']) && is_numeric($item['oss_vat_amount_return'])
            ? (float) $item['oss_vat_amount_return'] : null;
        $period = strtoupper(trim((string) ($item['oss_original_period'] ?? '')));
        if ($period !== '' && (!preg_match('/^[0-9]{4}Q[1-4]$/', $period) || $period < '2021Q3')) {
            throw new \InvalidArgumentException('Původní OSS období musí mít formát RRRRQn a nesmí být před Q3 2021.');
        }

        return array_merge(
            [$applicable, $country, $rateType, $supplyType, $rate, $rateDate, $taxable, $vat, $period ?: null],
            $review,
        );
    }

    private static function dateOrNull(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /**
     * Lokalizovaný popis slevové položky, např. "Sleva 10 %" / "Discount 10 %".
     * Procenta bez zbytečných nul (10, 12.5).
     */
    public static function discountLabel(float $discountPercent, string $language = 'cs'): string
    {
        $pct = rtrim(rtrim(number_format($discountPercent, 2, '.', ''), '0'), '.');
        return ($language === 'en' ? 'Discount ' : 'Sleva ') . $pct . ' %';
    }

    /**
     * Ořeže slevu do rozsahu 0–100 % (2 desetinná místa).
     */
    public static function clampDiscountPercent(mixed $value): float
    {
        $v = is_numeric($value) ? (float) $value : 0.0;
        return round(max(0.0, min(100.0, $v)), 2);
    }

    /**
     * Důvod osvobození od daně z příjmů — trim, prázdné → null, max 190 znaků
     * (DB sloupec income_tax_exempt_reason VARCHAR(190)).
     */
    private static function normalizeExemptReason(mixed $value): ?string
    {
        $s = trim((string) ($value ?? ''));
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, 190);
    }

    /**
     * Platební VS vydané faktury (#249): prázdné → null (VS se odvodí z čísla dokladu),
     * jinak jen číslice, max 10 znaků podle tuzemského platebního styku. Mezery se
     * tolerují (kopírování z výpisu), cokoli jiného je chyba vstupu.
     */
    public static function normalizePaymentVariableSymbol(mixed $value): ?string
    {
        $vs = preg_replace('/\s+/', '', (string) ($value ?? '')) ?? '';
        if ($vs === '') {
            return null;
        }
        if (!preg_match('/^\d{1,10}$/', $vs)) {
            throw new \InvalidArgumentException('Platební variabilní symbol smí obsahovat jen číslice, nejvýše 10.');
        }
        return $vs;
    }

    private static function normalizeSupplierOrderNumber(mixed $value): ?string
    {
        $number = trim((string) ($value ?? ''));
        if ($number === '') {
            return null;
        }
        if (mb_strlen($number) > 80) {
            throw new \InvalidArgumentException('Číslo objednávky dodavatele má max 80 znaků.');
        }
        return $number;
    }

    /**
     * Prodává firma k datu dokladu tuzemskému odběrateli mimo DPH? Neplátce ani
     * identifikovaná osoba tuzemské plnění do přiznání nedává: řádek, pro který výchozí
     * klasifikace nic nenašla (sazba 0 %), dostane kód „mimo" ({@see outsideScopeCodeIf()}).
     * Bez kódu by ho přiznání hlásilo jako „neklasifikovaný řádek, nezahrnut na ř. 50".
     * Sdílí ho uložení položek i cesty, které položky vydaných dokladů zapisují samy
     * (dobropis, kopie, import).
     */
    public static function tenantSalesOutsideVat(
        \PDO $pdo,
        int $supplierId,
        ?string $docDate,
        bool $reverseCharge,
        ?string $clientCountryIso2,
    ): bool {
        if ($reverseCharge || $supplierId <= 0 || $docDate === null || $docDate === '') {
            return false;
        }
        $iso = strtoupper(trim((string) ($clientCountryIso2 ?? 'CZ')));
        if ($iso !== '' && $iso !== 'CZ') {
            return false;
        }
        return !\MyInvoice\Service\Vat\VatStatusService::flagsAt($pdo, $supplierId, $docDate)['is_vat_payer'];
    }

    /** Kód „mimo" pro řádek bez výchozí klasifikace u firmy mimo DPH, jinak null. */
    public static function outsideScopeCodeIf(bool $tenantOutsideVat): ?string
    {
        return $tenantOutsideVat ? \MyInvoice\Service\Migration\Shared\VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE : null;
    }

    /**
     * Default vat_classification_code podle sazby + RC + země klienta pro VYSTAVENÉ faktury.
     *
     * Mapování:
     *   CZ klient:
     *     21% → '1' (tuzemsko základní)
     *     12% → '2' (tuzemsko snížená)
     *     RC  → '25s' (§ 92a přenesená povinnost, ř. 25 + KH A.1)
     *     0%  → bez kódu (viz níž)
     *   EU klient (DE, SK, AT, …):
     *     0%  → '22' (poskytnutí služby do EU, B2B reverse charge — nejčastější CZ IT use case)
     *     21%/12% → tuzemsko sazby (B2C nebo CZ klient s EU adresou)
     *   Non-EU klient:
     *     0%  → '26' (vývoz zboží, ř. 22) nebo '26s' (služba mimo tuzemsko, ř. 26)
     *     jinak tuzemsko sazby
     *
     * Pro dodávky zboží do EU (kód '20') vs služby ('22') rozhoduje měrná jednotka
     * položky (`$unit`): fyzikální míra (kg/l/m…) → '20', časová (h/den…) → '22';
     * bez signálu ('ks'/neznámé) statistický default '22'. Sdílená logika s
     * VatClassificationDefaulter::classifyUnitsGoodsVsServices.
     *
     * `$standardRate` je základní sazba § 47 ZDPH pro ROK DOKLADU z číselníku daňových
     * konstant ({@see TaxConstantsRepository::vatRateStandard()}) a NEMÁ výchozí hodnotu
     * ZÁMĚRNĚ: dřívější default 21 znamenal, že volající, který kontext roku nepředal,
     * dostal tiše správnou odpověď jen do nejbližší změny sazby — a pak by přeřadil
     * plnění na špatný řádek přiznání, aniž by cokoli spadlo. Povinný parametr nutí
     * každé nové volání sáhnout do číselníku; hlídá to `SaleClassificationRateSourceTest`.
     */
    public static function defaultSaleClassificationCode(
        float $rate,
        bool $reverseCharge,
        ?string $clientCountryIso2,
        ?string $unit,
        float $standardRate,
    ): ?string {
        $r = (int) round($rate);
        $std = (int) round($standardRate);
        $iso = strtoupper((string) ($clientCountryIso2 ?? 'CZ'));
        // EU member states (ISO-2 kódy, bez CZ které je tuzemsko)
        $euCountries = [
            'AT','BE','BG','HR','CY','DK','EE','FI','FR','DE','GR','HU','IE','IT',
            'LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE',
        ];
        $isEu = in_array($iso, $euCountries, true);
        $isForeign = $iso !== 'CZ' && $iso !== '';

        // Zahraniční klient + nulová sazba → EU služby/zboží nebo plnění do 3. země.
        // Zboží od služby rozliší měrná jednotka položky (sdílená heuristika).
        if ($isForeign && $r === 0) {
            $isGoods = \MyInvoice\Service\Report\VatClassificationDefaulter::classifyUnitsGoodsVsServices(
                $unit !== null && $unit !== '' ? [$unit] : []
            ) === 'goods';
            // 3. země: vývoz ZBOŽÍ je '26' (§ 66, ř. 22 pln_vyvoz), ale SLUŽBA je plnění
            // s místem plnění mimo tuzemsko s nárokem na odpočet — '26s', ř. 26 (pln_ost).
            // Dřív dostalo '26' i poradenství pro US klienta, tedy vývoz zboží (migrace 1509).
            if (!$isEu) return $isGoods ? '26' : '26s';
            // EU: dodání zboží ('20', ř. 20) vs poskytnutí služby ('22', ř. 21).
            return $isGoods ? '20' : '22';
        }
        // Tuzemský odběratel v režimu přenesené povinnosti (§ 92a — stavební práce, odpad,
        // zlato) → ř. 25 (pln_rez_pren) + věta KH A.1. Doklad se vystavuje bez daně, takže
        // dřív propadl na '3' (osvobozeno, ř. 50) a plnění z KH úplně zmizelo. Hlavička
        // přitom dostávala od VatClassificationDefaulter správné '25s' — dva zdroje pravdy
        // proti sobě a ve výkazech vyhrává řádek.
        if (!$isForeign && $reverseCharge && $r === 0) return '25s';
        // Tuzemsko / B2C cizinec s českou DPH sazbou
        if ($r >= $std)          return '1';
        if ($r >= 5 && $r <= 15) return '2';
        // Nulová sazba u tuzemského odběratele NENÍ automaticky osvobozené plnění § 51.
        // Stejně často je to přeúčtování nákladů, náhrada škody, smluvní pokuta nebo jiné
        // plnění mimo předmět daně — a tvrdé '3' takové řádky posílalo na ř. 50, kde
        // nafukují jmenovatel koeficientu § 76 a snižují krácený odpočet. Osvobozené
        // plnění si uživatel označí sám; neklasifikovaný nulový řádek pojmenuje varování
        // v přiznání („nebyl zahrnut na ř. 50"), které bylo do teď mrtvý kód, protože
        // '3' se dosadilo vždy. Symetrické s přijatou stranou (issue #30).
        //
        // Pásmo 16 % až pod základní sazbu (historická CZ 20 %, cizí sazby mimo OSS) se
        // taky nemapuje — česká klasifikace pro ně neexistuje, viz tatáž mezera
        // v PurchaseInvoiceRepository::defaultClassificationCode().
        return null;
    }

    private function loadVatRates(): array
    {
        $rows = $this->db->pdo()->query('SELECT id, rate_percent FROM vat_rates')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = (float) $r['rate_percent'];
        return $out;
    }

    /**
     * @return array<int, float>
     */
    public function vatRateMap(): array
    {
        return $this->loadVatRates();
    }

    /**
     * Nestornované pokladní doklady navázané na fakturu (úhrada PPD, výplata VPD).
     *
     * @return list<array{id:int, register_id:int, doc_type:string, doc_number:string, issue_date:string, total_amount:float, status:string}>
     */
    public function cashDocumentsForInvoice(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, register_id, doc_type, doc_number, issue_date, total_amount, status
               FROM cash_documents
              WHERE supplier_id = ? AND invoice_id = ? AND status <> 'reversed'
              ORDER BY issue_date, id"
        );
        $stmt->execute([$supplierId, $invoiceId]);

        return array_map(static fn(array $r): array => [
            'id'           => (int) $r['id'],
            'register_id'  => (int) $r['register_id'],
            'doc_type'     => (string) $r['doc_type'],
            'doc_number'   => (string) $r['doc_number'],
            'issue_date'   => (string) $r['issue_date'],
            'total_amount' => (float) $r['total_amount'],
            'status'       => (string) $r['status'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Dobropisy k faktuře pro detail, včetně konceptů a stornovaných (UI ukáže stav).
     * Jen doklady téže firmy, jeden dotaz nad indexem (supplier_id, parent_invoice_id).
     *
     * @return list<array{id:int, varsymbol:?string, status:string, issue_date:string, total_with_vat:float, currency:string}>
     */
    public function creditNotesForInvoice(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT cn.id, cn.varsymbol, cn.status, cn.issue_date, cn.total_with_vat, cur.code AS currency
               FROM invoices cn
               JOIN currencies cur ON cur.id = cn.currency_id
              WHERE cn.supplier_id = ? AND cn.parent_invoice_id = ? AND cn.invoice_type = 'credit_note'
              ORDER BY cn.issue_date, cn.id"
        );
        $stmt->execute([$supplierId, $invoiceId]);

        return array_map(static fn(array $r): array => [
            'id'             => (int) $r['id'],
            'varsymbol'      => $r['varsymbol'] === null ? null : (string) $r['varsymbol'],
            'status'         => (string) $r['status'],
            'issue_date'     => (string) $r['issue_date'],
            'total_with_vat' => (float) $r['total_with_vat'],
            'currency'       => (string) $r['currency'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** `supplier.allow_refund_invoices` — viz {@see \MyInvoice\Service\Invoice\RefundDocument}. */
    public function refundInvoicesEnabled(int $supplierId): bool
    {
        return \MyInvoice\Service\Invoice\RefundDocument::enabledForSupplier($this->db->pdo(), $supplierId);
    }

    private function zeroInvoicesWithoutPosting(array $ids): array
    {
        if (!$ids) return [];
        $check = $this->db->pdo()->prepare('SELECT i.id FROM invoices i WHERE i.id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') AND ' . \MyInvoice\Support\Sql\NothingToPostSql::issued('i'));
        $check->execute($ids);
        return array_fill_keys($check->fetchAll(PDO::FETCH_COLUMN), true);
    }

    public function currencyCode(mixed $currencyId): ?string
    {
        if (!is_numeric($currencyId) || (int) $currencyId <= 0) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT code FROM currencies WHERE id = ?');
        $stmt->execute([(int) $currencyId]);
        $code = $stmt->fetchColumn();
        return $code === false ? null : (string) $code;
    }

    /** @return array<int, string> */
    public function vatRateCountryMap(): array
    {
        $rows = $this->db->pdo()->query('SELECT id, country FROM vat_rates')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = strtoupper((string) ($row['country'] ?? 'CZ'));
        }
        return $out;
    }

    /**
     * Chronologicky agregované úhrady vydané faktury pro výpočet úroku z prodlení.
     * Částky jsou v měně faktury (InvoicePaymentService je tak ukládá).
     *
     * @return list<array{paid_on:string, amount:float}>
     */
    public function paymentTimeline(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT paid_on, SUM(amount) AS amount
               FROM invoice_payments
              WHERE invoice_id = ? AND supplier_id = ?
              GROUP BY paid_on
              ORDER BY paid_on'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        return array_map(static fn (array $row) => [
            'paid_on' => (string) $row['paid_on'],
            'amount'  => (float) $row['amount'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Poslední den prodlení pokrytý dřívější (nestornovanou) penalizační fakturou
     * k dané zdrojové faktuře — ochrana proti dvojímu vyúčtování téhož období
     * (PenaltyInvoiceService). NULL = žádná dřívější penalizace.
     */
    public function lastPenaltyCoveredThrough(int $parentInvoiceId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT MAX(penalty_covered_through) FROM invoices
              WHERE parent_invoice_id = ? AND invoice_type = 'penalty' AND status != 'cancelled'"
        );
        $stmt->execute([$parentInvoiceId]);
        $value = $stmt->fetchColumn();
        return ($value === false || $value === null) ? null : (string) $value;
    }

    /** Uloží den, do kterého (včetně) penalizační faktura pokrývá prodlení. */
    public function setPenaltyCoveredThrough(int $invoiceId, string $coveredThrough): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices SET penalty_covered_through = ? WHERE id = ?'
        )->execute([$coveredThrough, $invoiceId]);
    }

    /**
     * Je odběratel zahraniční z EU? Pro country-aware klasifikaci RC:
     * tuzemský odběratel + reverse_charge = §92a (ř.25), zahraniční EU = dodání do JČS (ř.20).
     */
    public function clientIsEuForeign(int $clientId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(co.is_eu, 0) AS is_eu, COALESCE(co.iso2, 'CZ') AS iso2
               FROM clients c LEFT JOIN countries co ON co.id = c.country_id
              WHERE c.id = ?"
        );
        $stmt->execute([$clientId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($r === false) return false;
        return ((int) $r['is_eu'] === 1) && ((string) $r['iso2'] !== 'CZ');
    }

    /**
     * „Zbývá uhradit" vydané faktury v měně dokladu = `amount_to_pay − paid_total`.
     *
     * Dvě výjimky, obě ze stejného důvodu jako guard pohledávek v AGENTS.md: faktura
     * nebo proforma s nulovým `amount_to_pay` (finální doklad k zaplacené proformě) není
     * dlužná, a doklad `paid` bez jediné evidované platby (ruční „Uhrazeno", převzatá
     * data) se bere jako uhrazený celý — stejně ho čte `InvoicePaymentService::paymentStatus()`.
     */
    public static function remainingSql(string $alias): string
    {
        $a = $alias . '.';
        return "(CASE WHEN {$a}invoice_type IN ('invoice', 'proforma') AND {$a}amount_to_pay <= 0 THEN 0
                      WHEN {$a}status = 'paid' AND ABS({$a}paid_total) < 0.005 THEN 0
                      ELSE {$a}amount_to_pay - {$a}paid_total END)";
    }

    /**
     * IČ odběratele, jak je uvedené na dokladu: `client_snapshot.ic` z okamžiku vystavení,
     * pro koncept bez snapshotu nebo snapshot bez klíče `ic` živé IČ klienta. Stejné
     * pravidlo jako DIČ ve {@see VatLedgerService::saleCounterpartyDicExpr()}, aby sloupce
     * IČ a DIČ v seznamu popisovaly tentýž stav odběratele.
     */
    private function saleCounterpartyIcExpr(string $invoiceAlias, string $clientAlias): string
    {
        if (!$this->db->hasColumn('invoices', 'client_snapshot')) {
            return "{$clientAlias}.ic";
        }
        if ($this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return "CASE WHEN {$invoiceAlias}.client_snapshot IS NULL THEN {$clientAlias}.ic
                         WHEN json_type({$invoiceAlias}.client_snapshot, '$.ic') IS NOT NULL
                              THEN NULLIF(json_extract({$invoiceAlias}.client_snapshot, '$.ic'), '')
                         ELSE {$clientAlias}.ic END";
        }

        return "CASE WHEN {$invoiceAlias}.client_snapshot IS NULL THEN {$clientAlias}.ic
                     WHEN JSON_CONTAINS_PATH({$invoiceAlias}.client_snapshot, 'one', '$.ic')
                          THEN NULLIF(JSON_VALUE({$invoiceAlias}.client_snapshot, '$.ic'), '')
                     ELSE {$clientAlias}.ic END";
    }

    private function castInvoice(array $row): array
    {
        $row['id']                  = (int) $row['id'];
        if (array_key_exists('public_published_at', $row)) {
            $row['public_published_at'] = self::publicPublishedAt($row['public_published_at']);
        }
        $row['client_id']           = (int) $row['client_id'];
        $row['project_id']          = $row['project_id'] !== null ? (int) $row['project_id'] : null;
        if (array_key_exists('project_billing_template_id', $row)) {
            $row['project_billing_template_id'] = $row['project_billing_template_id'] !== null ? (int) $row['project_billing_template_id'] : null;
        }
        $row['parent_invoice_id']   = isset($row['parent_invoice_id']) && $row['parent_invoice_id'] !== null ? (int) $row['parent_invoice_id'] : null;
        if (array_key_exists('recurring_template_id', $row)) {
            $row['recurring_template_id'] = $row['recurring_template_id'] !== null ? (int) $row['recurring_template_id'] : null;
        }
        if (isset($row['currency_id']))   $row['currency_id'] = (int) $row['currency_id'];
        if (isset($row['supplier_id']))   $row['supplier_id'] = (int) $row['supplier_id'];
        $row['reverse_charge']      = isset($row['reverse_charge']) ? (bool) $row['reverse_charge'] : false;
        // Vždy klíč vrátit, i na instalaci bez migrace 1170 — editor by jinak checkbox
        // po načtení dokladu tiše zrušil (undefined → false → uložení jako běžný doklad).
        $row['is_simplified']       = isset($row['is_simplified']) ? (bool) $row['is_simplified'] : false;
        $row['is_consumer_sale']    = !empty($row['is_consumer_sale']);
        $row['hide_customer_on_pdf'] = isset($row['hide_customer_on_pdf']) ? (bool) $row['hide_customer_on_pdf'] : false;
        $row['price_level_id']      = isset($row['price_level_id']) ? (int) $row['price_level_id'] : null;
        $row['prices_include_vat']  = isset($row['prices_include_vat']) ? (bool) $row['prices_include_vat'] : false;
        if (array_key_exists('income_tax_exempt', $row)) {
            $row['income_tax_exempt'] = (bool) $row['income_tax_exempt'];
        }
        if (array_key_exists('auto_send_reminders', $row)) {
            $row['auto_send_reminders'] = (bool) $row['auto_send_reminders'];
        }
        foreach (['total_without_vat', 'total_vat', 'total_with_vat', 'rounding', 'advance_paid_amount', 'amount_to_pay', 'paid_total', 'discount_percent', 'retention_percent', 'retention_amount'] as $f) {
            if (array_key_exists($f, $row) && $row[$f] !== null) $row[$f] = (float) $row[$f];
        }
        // Pozastávka (migrace 2409): odvozený stav pro API a UI, null u dokladu bez ní.
        if (array_key_exists('retention_amount', $row) && array_key_exists('amount_to_pay', $row) && array_key_exists('status', $row)) {
            $row['retention_state'] = \MyInvoice\Service\Invoice\InvoiceRetention::state($row);
        }
        if (array_key_exists('remaining_amount', $row) && $row['remaining_amount'] !== null) {
            $row['remaining_amount'] = round((float) $row['remaining_amount'], 2);
        }
        // Odvozený platební stav (#89) — unpaid/partially_paid/paid/overpaid; NULL pro draft/cancelled.
        if (array_key_exists('paid_total', $row) && array_key_exists('amount_to_pay', $row) && array_key_exists('status', $row)) {
            $row['payment_status'] = \MyInvoice\Service\Invoice\InvoicePaymentService::paymentStatus($row);
        }
        if (array_key_exists('exchange_rate', $row)) {
            $row['exchange_rate'] = $row['exchange_rate'] !== null ? (float) $row['exchange_rate'] : null;
        }
        if (isset($row['client_reverse_charge'])) $row['client_reverse_charge'] = (bool) $row['client_reverse_charge'];
        if (isset($row['client_is_walk_in'])) $row['client_is_walk_in'] = (bool) $row['client_is_walk_in'];
        if (isset($row['client_simplified_only'])) $row['client_simplified_only'] = (bool) $row['client_simplified_only'];
        if (array_key_exists('reminder_count', $row)) $row['reminder_count'] = (int) $row['reminder_count'];
        if (array_key_exists('approval_reminder_count', $row)) {
            $row['approval_reminder_count'] = (int) $row['approval_reminder_count'];
        }
        if (array_key_exists('project_requires_approval', $row)) {
            $row['project_requires_approval'] = $row['project_requires_approval'] !== null
                ? (bool) $row['project_requires_approval']
                : false;
        }
        if (array_key_exists('has_work_report', $row)) {
            $row['has_work_report'] = (bool) $row['has_work_report'];
        }
        foreach (['oss_review_domestic', 'oss_review_oss'] as $ossReviewFlag) {
            if (array_key_exists($ossReviewFlag, $row)) {
                $row[$ossReviewFlag] = (bool) $row[$ossReviewFlag];
            }
        }
        if (array_key_exists('revenue_category_id', $row)) {
            $row['revenue_category_id'] = $row['revenue_category_id'] !== null ? (int) $row['revenue_category_id'] : null;
        }
        if (array_key_exists('cash_register_id', $row)) {
            $row['cash_register_id'] = $row['cash_register_id'] !== null ? (int) $row['cash_register_id'] : null;
        }
        if (array_key_exists('branding_profile_id', $row)) {
            $row['branding_profile_id'] = $row['branding_profile_id'] !== null ? (int) $row['branding_profile_id'] : null;
        }
        return $row;
    }

    private function resolveBrandingProfileId(mixed $value, int $supplierId): ?int
    {
        if ($value === null || $value === '') {
            $stmt = $this->db->pdo()->prepare('SELECT CASE WHEN branding_profiles_enabled = 1 THEN default_branding_profile_id ELSE NULL END FROM supplier WHERE id = ?');
            $stmt->execute([$supplierId]);
            $default = $stmt->fetchColumn();
            return $default !== false && $default !== null ? (int) $default : null;
        }
        $id = (int) $value;
        $stmt = $this->db->pdo()->prepare(
            'SELECT bp.id FROM branding_profiles bp
               JOIN supplier s ON s.id = bp.supplier_id AND s.branding_profiles_enabled = 1
              WHERE bp.id = ? AND bp.supplier_id = ? AND bp.is_active = 1'
        );
        $stmt->execute([$id, $supplierId]);
        if ($stmt->fetchColumn() === false) {
            throw new \InvalidArgumentException("Brandingový profil #$id nenalezen.");
        }
        return $id;
    }

    /**
     * Sdílené řešení výchozí kategorie tržby pro NOVOU vydanou fakturu.
     * PŘEDNOST: výchozí kategorie zakázky (project) > výchozí kategorie klienta > NULL.
     *
     * Společný choke-point pro všechny cesty, které zakládají vydanou fakturu vlastním
     * INSERTem mimo createDraft (RecurringInvoiceGenerator, InvoiceImportService) —
     * aby se default aplikoval konzistentně. Volá se s explicitním PDO, takže nevyžaduje
     * DI repozitáře v těchto službách.
     */
    public static function resolveDefaultRevenueCategoryId(PDO $pdo, int $clientId, ?int $projectId): ?int
    {
        if ($projectId !== null) {
            $ps = $pdo->prepare('SELECT default_revenue_category_id FROM projects WHERE id = ?');
            $ps->execute([$projectId]);
            $pcat = $ps->fetchColumn();
            if ($pcat !== false && $pcat !== null) {
                return (int) $pcat;
            }
        }
        $cs = $pdo->prepare('SELECT default_revenue_category_id FROM clients WHERE id = ?');
        $cs->execute([$clientId]);
        $ccat = $cs->fetchColumn();
        return ($ccat !== false && $ccat !== null) ? (int) $ccat : null;
    }

    /**
     * Vygeneruje a uloží nový approval_token, nastaví status='requested',
     * vyresetuje předchozí decision/reminder pole. TTL je v dnech (cfg.approval.token_ttl_days).
     * Vrací nový token.
     */
    public function setApprovalRequested(int $invoiceId, int $ttlDays = 30): string
    {
        $token = bin2hex(random_bytes(24)); // 48 hex chars
        $expiresExpr = 'DATE_ADD(NOW(), INTERVAL ' . max(1, $ttlDays) . ' DAY)';
        $this->db->pdo()->prepare(
            "UPDATE invoices
                SET approval_status = 'requested',
                    approval_token = ?,
                    approval_token_expires_at = $expiresExpr,
                    approval_requested_at = NOW(),
                    approval_decided_at = NULL,
                    approval_decided_by_email = NULL,
                    approval_rejection_reason = NULL,
                    approval_reminder_at = NULL,
                    approval_reminder_count = 0
              WHERE id = ?"
        )->execute([$token, $invoiceId]);
        return $token;
    }

    /**
     * Uloží rozhodnutí (approved/rejected). $decidedBy = email klienta (z public formu)
     * nebo email aktuálního uživatele (z admin „Změnit stav"). Token zneplatněn.
     *
     * Token se zároveň překlopí do `approval_receipt_hash`, aby si držitel odkazu
     * mohl otevřít read-only stvrzenku (viz migrace 1185). Z hashe se token
     * nesestaví, takže rozhodnout znovu nejde.
     */
    public function setApprovalDecision(int $invoiceId, string $newStatus, ?string $decidedBy, ?string $rejectionReason): void
    {
        if (!in_array($newStatus, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException("Invalid approval status: $newStatus");
        }
        $this->db->pdo()->prepare(
            'UPDATE invoices
                SET approval_status = ?,
                    approval_receipt_hash = CASE
                        WHEN approval_token IS NULL THEN approval_receipt_hash
                        ELSE SHA2(approval_token, 256)
                    END,
                    approval_token = NULL,
                    approval_decided_at = NOW(),
                    approval_decided_by_email = ?,
                    approval_rejection_reason = ?
              WHERE id = ?'
        )->execute([$newStatus, $decidedBy, $rejectionReason, $invoiceId]);
    }

    /**
     * Atomické rozhodnutí pro VEŘEJNÝ schvalovací tok (bez auth). Na rozdíl od
     * `setApprovalDecision` je UPDATE podmíněný `approval_token = ? AND
     * approval_status = 'requested'`, takže dva souběžné `decide` se stejným
     * tokenem serializuje DB — vyhraje právě jeden (rowCount === 1), druhý dostane
     * rowCount 0 a NESMÍ pokračovat (jinak by se faktura vystavila/poslala 2×).
     *
     * @return bool true pokud tento request rozhodnutí skutečně zapsal (vyhrál závod)
     */
    public function decideIfRequested(int $invoiceId, string $token, string $newStatus, ?string $decidedBy, ?string $rejectionReason): bool
    {
        if (!in_array($newStatus, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException("Invalid approval status: $newStatus");
        }
        $stmt = $this->db->pdo()->prepare(
            "UPDATE invoices
                SET approval_status = ?,
                    approval_receipt_hash = SHA2(approval_token, 256),
                    approval_token = NULL,
                    approval_decided_at = NOW(),
                    approval_decided_by_email = ?,
                    approval_rejection_reason = ?
              WHERE id = ?
                AND approval_token = ?
                AND approval_status = 'requested'"
        );
        $stmt->execute([$newStatus, $decidedBy, $rejectionReason, $invoiceId, $token]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Reset approval na 'none' (pro admin „Změnit stav" → none). Token zneplatněn.
     */
    public function resetApproval(int $invoiceId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices
                SET approval_status = "none",
                    approval_token = NULL,
                    approval_receipt_hash = NULL,
                    approval_token_expires_at = NULL,
                    approval_requested_at = NULL,
                    approval_decided_at = NULL,
                    approval_decided_by_email = NULL,
                    approval_rejection_reason = NULL,
                    approval_reminder_at = NULL,
                    approval_reminder_count = 0
              WHERE id = ?'
        )->execute([$invoiceId]);
    }

    /**
     * Najde fakturu podle approval_token. Pokud token expiroval (token_expires_at < NOW()),
     * vrátí null — pro caller je to stejný case jako neexistující token.
     */
    public function findByApprovalToken(string $token): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM invoices
              WHERE approval_token = ?
                AND (approval_token_expires_at IS NULL OR approval_token_expires_at > NOW())'
        );
        $stmt->execute([$token]);
        $id = $stmt->fetchColumn();
        if ($id === false) return null;
        return $this->find((int) $id);
    }

    /**
     * Najde fakturu podle už ZKONZUMOVANÉHO approval tokenu (viz migrace 1185).
     *
     * Slouží jen ke stvrzence — rozhodnout se přes tuhle cestu nedá, protože
     * `decideIfRequested` hledá podle `approval_token`, který je po rozhodnutí
     * NULL. Expirace se tu záměrně neuplatňuje: rozhodnutí je konečné a shrnutí
     * dává smysl i po vypršení původní lhůty na odpověď.
     *
     * Rozhodnutí starší než migrace hash nemají — u nich se vrátí null a odkaz
     * dopadne jako dosud.
     */
    public function findByApprovalReceipt(string $token): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM invoices
              WHERE approval_receipt_hash IS NOT NULL
                AND approval_receipt_hash = SHA2(?, 256)'
        );
        $stmt->execute([$token]);
        $id = $stmt->fetchColumn();
        if ($id === false) return null;
        return $this->find((int) $id);
    }

    /**
     * Vrátí public_token faktury (web faktura); pokud ještě neexistuje, vygeneruje
     * ho — bin2hex(random_bytes(24)) → 48 hex znaků (vzor approval_token).
     * UPDATE podmíněný `public_token IS NULL` serializuje souběžné ensure — vyhraje
     * první zápis, druhý si token přečte znovu.
     */
    public function ensurePublicToken(int $invoiceId): string
    {
        $pdo = $this->db->pdo();
        $sel = $pdo->prepare('SELECT public_token FROM invoices WHERE id = ?');
        $sel->execute([$invoiceId]);
        $existing = $sel->fetchColumn();
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $token = bin2hex(random_bytes(24));
        $upd = $pdo->prepare('UPDATE invoices SET public_token = ? WHERE id = ? AND public_token IS NULL');
        $upd->execute([$token, $invoiceId]);
        if ($upd->rowCount() === 1) {
            return $token;
        }
        $sel->execute([$invoiceId]);
        return (string) $sel->fetchColumn();
    }

    /** @return array{token:string, published_at:string, public_viewed_at:?string, first:bool}|null */
    public function publishPublicLink(int $supplierId, int $invoiceId): ?array
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT public_token, public_published_at, public_viewed_at FROM invoices
                  WHERE supplier_id = ? AND id = ? AND status NOT IN ('draft', 'cancelled') FOR UPDATE"
            );
            $stmt->execute([$supplierId, $invoiceId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                if ($own) {
                    $pdo->commit();
                }
                return null;
            }

            $first = $row['public_published_at'] === null;
            if ($first) {
                $pdo->prepare(
                    'UPDATE invoices SET public_token = COALESCE(public_token, ?), public_published_at = UTC_TIMESTAMP(6)
                      WHERE supplier_id = ? AND id = ?'
                )->execute([bin2hex(random_bytes(24)), $supplierId, $invoiceId]);
                InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::PUBLISHED);
                $stmt->execute([$supplierId, $invoiceId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if ($own) {
                $pdo->commit();
            }
            return ['token' => $row['public_token'], 'published_at' => self::publicPublishedAt($row['public_published_at']),
                'public_viewed_at' => $row['public_viewed_at'], 'first' => $first];
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function publicPublishedAt(?string $value): ?string
    {
        return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
    }

    /**
     * Zneplatní stávající veřejný odkaz vygenerováním nového tokenu (stará URL
     * přestane platit). public_viewed_at se resetuje — vztahuje se k aktuálnímu odkazu.
     */
    public function regeneratePublicToken(int $invoiceId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->pdo()->prepare(
            'UPDATE invoices SET public_token = ?, public_viewed_at = NULL WHERE id = ?'
        )->execute([$token, $invoiceId]);
        return $token;
    }

    /**
     * Lehká reference veřejně viditelné faktury podle public_token, nebo null.
     * Pravidlo viditelnosti (draft se nezobrazuje) je přímo v SQL, aby ho
     * konzument nemohl zapomenout (vzor findByApprovalToken s expirací).
     *
     * @return array{id:int, supplier_id:int}|null
     */
    public function publicInvoiceRefByToken(string $token): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, supplier_id FROM invoices WHERE public_token = ? AND status <> 'draft'"
        );
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => (int) $row['id'], 'supplier_id' => (int) $row['supplier_id']];
    }

    /** Najde veřejně viditelnou fakturu podle public_token (web faktura), nebo null. */
    public function findByPublicToken(string $token, bool $includeImportedCzk = false): ?array
    {
        $ref = $this->publicInvoiceRefByToken($token);
        return $ref === null ? null : $this->find($ref['id'], $includeImportedCzk);
    }

    /** Zaznamená zobrazení web faktury klientem (poslední anonymní přístup). */
    public function markPublicViewed(int $invoiceId): void
    {
        $this->db->pdo()->prepare('UPDATE invoices SET public_viewed_at = NOW() WHERE id = ?')
            ->execute([$invoiceId]);
    }

    /**
     * Pro admin „Approval inbox" + reminder cron. Vrací requested faktury filtrované
     * podle dní od poslední upomínky/žádosti.
     *
     * @param int|null $supplierId  null = všichni dodavatelé (cron)
     * @param int|null $minDaysSince  minimum dní od poslední aktivity (NULL = bez filtru)
     * @param int|null $maxReminders  filtr: vyber jen ty s reminder_count < limit
     * @return list<array<string,mixed>>
     */
    public function listForApprovalInbox(
        ?int $supplierId = null,
        ?string $statusFilter = null,
        ?int $minDaysSince = null,
        ?int $maxReminders = null,
        int $page = 1,
        int $perPage = 0,
    ): array {
        $where = ['1=1'];
        $params = [];

        if ($supplierId !== null) {
            $where[] = 'i.supplier_id = ?';
            $params[] = $supplierId;
        }

        // Status counts pro tab badges — bez status filtru, ale se supplier scope
        // (+ minDaysSince/maxReminders pokud explicit, takže badge sedí s aplikovanými filtry).
        if ($perPage > 0) {
            $whereForCounts = $where;
            $paramsForCounts = $params;
            $whereForCounts[] = "i.approval_status != 'none'";
            if ($minDaysSince !== null) {
                $whereForCounts[] = 'COALESCE(i.approval_reminder_at, i.approval_requested_at) <= DATE_SUB(NOW(), INTERVAL ? DAY)';
                $paramsForCounts[] = $minDaysSince;
            }
            if ($maxReminders !== null) {
                $whereForCounts[] = 'i.approval_reminder_count < ?';
                $paramsForCounts[] = $maxReminders;
            }
            $whereCountsSql = implode(' AND ', $whereForCounts);
            $stmtCounts = $this->db->pdo()->prepare(
                "SELECT
                    SUM(CASE WHEN i.approval_status = 'requested' THEN 1 ELSE 0 END) AS requested,
                    SUM(CASE WHEN i.approval_status = 'approved'  THEN 1 ELSE 0 END) AS approved,
                    SUM(CASE WHEN i.approval_status = 'rejected'  THEN 1 ELSE 0 END) AS rejected,
                    COUNT(*) AS all_count
                 FROM invoices i
                WHERE $whereCountsSql"
            );
            $stmtCounts->execute($paramsForCounts);
            $statusCounts = $stmtCounts->fetch(PDO::FETCH_ASSOC) ?: ['requested' => 0, 'approved' => 0, 'rejected' => 0, 'all_count' => 0];
        }

        if ($statusFilter !== null) {
            $where[] = 'i.approval_status = ?';
            $params[] = $statusFilter;
        } else {
            // default = jen non-none (vše co prošlo schvalovacím flow)
            $where[] = "i.approval_status != 'none'";
        }
        if ($minDaysSince !== null) {
            $where[] = 'COALESCE(i.approval_reminder_at, i.approval_requested_at) <= DATE_SUB(NOW(), INTERVAL ? DAY)';
            $params[] = $minDaysSince;
        }
        if ($maxReminders !== null) {
            $where[] = 'i.approval_reminder_count < ?';
            $params[] = $maxReminders;
        }

        $whereSql = implode(' AND ', $where);
        $limitSql = $perPage > 0 ? ' LIMIT ? OFFSET ?' : '';
        $sql = "SELECT i.id, i.varsymbol, i.invoice_type, i.status, i.supplier_id,
                       i.client_id, i.project_id, i.currency_id, i.language,
                       i.total_with_vat, i.amount_to_pay,
                       i.approval_status, i.approval_token, i.approval_token_expires_at,
                       i.approval_requested_at, i.approval_decided_at,
                       i.approval_decided_by_email, i.approval_rejection_reason,
                       i.approval_reminder_at, i.approval_reminder_count,
                       c.company_name AS client_company_name, c.main_email AS client_main_email,
                       p.name AS project_name,
                       cur.code AS currency
                  FROM invoices i
                  JOIN clients c ON c.id = i.client_id
             LEFT JOIN projects p ON p.id = i.project_id
                  JOIN currencies cur ON cur.id = i.currency_id
                 WHERE $whereSql
                 ORDER BY i.approval_requested_at DESC{$limitSql}";

        $stmt = $this->db->pdo()->prepare($sql);
        $idx = 1;
        foreach ($params as $v) $stmt->bindValue($idx++, $v);
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
            $stmt->bindValue($idx++, $offset,  PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map(fn (array $r) => $this->castInvoice($r), $rows);

        // BC: bez paginace (perPage=0) cron volá a očekává plochý seznam.
        if ($perPage <= 0) {
            return $items;
        }

        // Total pro aktuální filter (jen v paginated cestě)
        $stmtTotal = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM invoices i WHERE $whereSql"
        );
        $stmtTotal->execute($params);
        $total = (int) $stmtTotal->fetchColumn();

        return [
            'data' => $items,
            'meta' => [
                'total'    => $total,
                'page'     => $page,
                'per_page' => $perPage,
                'pages'    => (int) ceil($total / max(1, $perPage)),
                'status_counts' => [
                    'all'       => (int) ($statusCounts['all_count'] ?? 0),
                    'requested' => (int) ($statusCounts['requested'] ?? 0),
                    'approved'  => (int) ($statusCounts['approved'] ?? 0),
                    'rejected'  => (int) ($statusCounts['rejected'] ?? 0),
                ],
            ],
        ];
    }

    /**
     * Označ že upomínka byla poslána (cron-send-approval-reminders.php).
     */
    public function markApprovalReminderSent(int $invoiceId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE invoices
                SET approval_reminder_at = NOW(),
                    approval_reminder_count = approval_reminder_count + 1
              WHERE id = ?'
        )->execute([$invoiceId]);
    }

    private function castItem(array $row): array
    {
        $row['id']                     = (int) $row['id'];
        $row['invoice_id']             = (int) $row['invoice_id'];
        $row['vat_rate_id']            = (int) $row['vat_rate_id'];
        $row['order_index']            = (int) $row['order_index'];
        $row['quantity']               = (float) $row['quantity'];
        $row['duration_minutes']       = $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null;
        $row['unit_price_without_vat'] = (float) $row['unit_price_without_vat'];
        // Ceníková cena a sleva řádku (2035) jdou ven vždy, na starší instanci jako null.
        $row['list_unit_price']        = isset($row['list_unit_price']) ? (float) $row['list_unit_price'] : null;
        $row['line_discount_pct']      = isset($row['line_discount_pct']) ? (float) $row['line_discount_pct'] : null;
        $row['manual_price']           = !empty($row['manual_price']);
        $row['vat_rate_snapshot']      = (float) $row['vat_rate_snapshot'];
        foreach (['total_without_vat', 'total_vat', 'total_with_vat'] as $f) {
            $row[$f] = (float) $row[$f];
        }
        $row['linked_work_report_id'] = isset($row['linked_work_report_id']) ? (int) $row['linked_work_report_id'] : null;
        $row['work_report_billing_key'] = $row['work_report_billing_key'] ?? null;
        $row['advance_invoice_id'] = isset($row['advance_invoice_id']) ? (int) $row['advance_invoice_id'] : null;
        $row['item_kind'] = (string) ($row['item_kind'] ?? 'standard');
        // Vybraná sériová čísla / šarže (2016) jdou ven jako seznam, prázdný bez výběru.
        // Řádek bez karty (smazaná karta: FK ON DELETE SET NULL) výběr nenabízí, jinak
        // by klient, který řádky jen vrací zpět, narazil na tracking_not_enabled.
        $row['tracking_allocations'] = ($row['stock_item_id'] ?? null) !== null
            ? \MyInvoice\Service\Stock\InvoiceItemTracking::decode(isset($row['tracking_json']) ? (string) $row['tracking_json'] : null)
            : [];
        unset($row['tracking_json']);
        if (array_key_exists('stock_item_id', $row)) {
            $row['stock_item_id'] = $row['stock_item_id'] !== null ? (int) $row['stock_item_id'] : null;
        }
        if (array_key_exists('warehouse_id', $row)) {
            $row['warehouse_id'] = $row['warehouse_id'] !== null ? (int) $row['warehouse_id'] : null;
        }
        // Vazba řádku na prodávanou kartu majetku (1177) — řídí výnosový účet i automat prodeje.
        foreach (['small_asset_id', 'asset_id'] as $assetField) {
            if (array_key_exists($assetField, $row)) {
                $row[$assetField] = $row[$assetField] !== null ? (int) $row[$assetField] : null;
            }
        }
        if (array_key_exists('oss_applicable', $row)) {
            $row['oss_applicable'] = (bool) $row['oss_applicable'];
            foreach (['oss_exchange_rate', 'oss_taxable_amount_return', 'oss_vat_amount_return'] as $field) {
                $row[$field] = $row[$field] !== null ? (float) $row[$field] : null;
            }
        }
        // Vlastní klíč (migrace 1293 přišla o řadu verzí později než zbytek OSS sloupců),
        // takže se testuje samostatně, ne pod oss_applicable.
        if (array_key_exists('oss_needs_manual_review', $row)) {
            $row['oss_needs_manual_review'] = (bool) $row['oss_needs_manual_review'];
        }
        if (array_key_exists('fee_type_id', $row)) {
            foreach (['fee_type_id', 'parent_item_id'] as $field) {
                $row[$field] = $row[$field] !== null ? (int) $row[$field] : null;
            }
            foreach (['fee_weight_kg', 'fee_rate', 'fee_exchange_rate'] as $field) {
                $row[$field] = $row[$field] !== null ? (float) $row[$field] : null;
            }
        }
        return $row;
    }

    private function buildVatBreakdown(array $items): array
    {
        $bd = [];
        // Textový řádek nezakládá řádek rekapitulace (InvoiceItemKind).
        foreach (InvoiceItemKind::amountLines($items) as $item) {
            $rate = (float) $item['vat_rate_snapshot'];
            $key = number_format($rate, 2, '.', '');
            if (!isset($bd[$key])) {
                $bd[$key] = ['rate' => $rate, 'base' => 0.0, 'vat' => 0.0];
            }
            $bd[$key]['base'] += (float) $item['total_without_vat'];
            $bd[$key]['vat']  += (float) $item['total_vat'];
        }
        $out = [];
        foreach ($bd as $b) {
            $out[] = [
                'rate' => $b['rate'],
                'base' => round($b['base'], 2),
                'vat'  => round($b['vat'], 2),
            ];
        }
        usort($out, fn ($a, $b) => $b['rate'] <=> $a['rate']);
        return $out;
    }
}
