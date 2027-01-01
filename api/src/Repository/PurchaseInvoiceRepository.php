<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Http\IsoDate;
use MyInvoice\Service\Integration\WebhookEvents;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\AccountingRoleProfile;
use MyInvoice\Service\Accounting\Dimension\DraftItemDimensionRealign;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\Expense\ExpenseKind;
use MyInvoice\Service\Accounting\ItemPostingAccounts;
use MyInvoice\Service\Accounting\PurchasePayableAccount;
use MyInvoice\Service\Bank\FxPaymentSettlement;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Migration\Pohoda\PohodaStock;
use MyInvoice\Service\Stock\StockItemIntrastatValidator;
use MyInvoice\Service\Vat\VatStatusService;
use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Service\Invoice\OverduePolicy;
use MyInvoice\Service\Invoice\TimeBilling;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\PurchaseInvoice\ExtractionReviewSync;
use MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\PurchaseInvoice\PurchaseItemReferences;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberSeries;
use MyInvoice\Service\PurchaseInvoice\PurchaseNumberingDate;
use MyInvoice\Service\PurchaseInvoice\PurchaseVatTreatment;
use MyInvoice\Service\PurchaseInvoice\StoredPurchaseItemColumns;
use MyInvoice\Service\PurchaseInvoice\VendorNumberDuplicates;
use MyInvoice\Service\Validation\PurchaseInvoiceValidation;
use MyInvoice\Support\ExchangeRateSources;
use MyInvoice\Support\PaymentMethods;
use MyInvoice\Support\PublicAuthorityFeeText;
use MyInvoice\Support\Sql\PayablePredicate;
use MyInvoice\Support\Sql\PurchaseSettledExpr;
use MyInvoice\Support\Sql\PurchaseCostSql;
use MyInvoice\Service\DocumentList\DocumentListInsights;
use MyInvoice\Service\DocumentList\DocumentListQuery;
use PDO;
use MyInvoice\Support\Sql\AdvanceSettledSql;
use MyInvoice\Service\Accounting\Dimension\DimensionFilter;


/**
 * CRUD pro přijaté faktury (purchase invoices) — paralel k InvoiceRepository,
 * ale pro doklady, které dostáváme od dodavatelů.
 *
 * Klíčové rozdíly oproti vystaveným fakturám:
 *   - vendor_id místo client_id (vendor = protistrana, řádek v `clients` s is_vendor=1)
 *   - status lifecycle: draft → received → booked → paid (+ cancelled)
 *   - žádný approval / sent / reminder flow
 *   - varsymbol generovaný z purchase_invoice_counters dle per-supplier šablony
 *     (supplier.purchase_invoice_number_format) nebo defaultu {PP}{YY}{MM}{CCC}
 *     (např. PF2602001); {PP} dle daňového typu (PF/PN plný, KU/KN krácený, NU/NN bez nároku)
 *
 * Bezpečnostní pravidla:
 *   - Vždy filtrovat WHERE supplier_id = ? (tenant scope)
 *   - Mutating operace ověřit ownership přes find() s supplier_id
 *   - Žádné raw SQL s user input — vždy prepared statements
 */
final class PurchaseInvoiceRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly TaxConstantsRepository $taxConstants,
        private readonly AccountingModeRepository $accountingModes,
        private readonly OverduePolicy $overduePolicy,
        private readonly \MyInvoice\Service\Invoice\NumberSeriesGapGuard $gapGuard,
        private readonly CommercialFeatureAccess $commercialFeatures,
        private readonly \MyInvoice\Service\Payment\VatRegistryAccountCheck $vatRegistry,
        private readonly \MyInvoice\Service\Procurement\ProcurementMatching $procurementMatching,
    ) {}

    /** @var array<int,bool> currency_id → je to CZK; viz isCzkCurrency() */
    private array $czkCurrencyCache = [];

    public function messageContextSummary(int $invoiceId, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.varsymbol, pi.vendor_invoice_number, pi.payment_variable_symbol, pi.issue_date,
                    pi.total_with_vat, pi.vendor_snapshot AS supplier_snapshot, pi.own_snapshot AS client_snapshot,
                    COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT_WS(' ', c.first_name, c.last_name))) AS supplier_name,
                    s.company_name AS customer_name, cur.code AS currency,
                    pi.pdf_path IS NOT NULL AND pi.pdf_path <> '' AS has_original_pdf
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
               JOIN supplier s ON s.id = pi.supplier_id
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ? AND pi.id = ?"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Najde fakturu jen pokud patří danému tenantovi.
     * Vrací null jak pro neexistující, tak pro cizí (consistent — neprozrazuje cross-tenant existenci).
     */
    public function find(int $id, int $supplierId): ?array
    {
        // DIČ dodavatele tak, jak doklad jde do Knihy DPH a KH (snapshot dokladu, jinak karta),
        // a vedle něj DIČ z karty: detail ukáže rozdíl a nabídne převzetí z karty.
        $vendorDicSql = \MyInvoice\Service\Report\VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'c');
        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.*,
                    c.company_name AS vendor_company_name, c.ic AS vendor_ic,
                    (' . $vendorDicSql . ') AS vendor_dic, c.dic AS vendor_card_dic,
                    c.is_vat_payer AS vendor_current_is_vat_payer,
                    c.main_email AS vendor_main_email, c.language AS vendor_language,
                    cur.code AS currency, cur.symbol AS currency_symbol, cur.decimals AS currency_decimals,
                    pcur.code AS payment_currency, pcur.symbol AS payment_currency_symbol,
                    ec.label AS expense_category_label, ec.code AS expense_category_code,
                    prj.name AS project_name, prj.project_number AS project_number,
                    (' . PurchaseSettledExpr::paidAmount('pi') . ') AS paid_amount,
                    (' . PurchaseSettledExpr::remainingAmount('pi') . ') AS remaining_amount,
                    ' . PurchaseSettledExpr::paidShortfallCondition('pi', 'cur.code') . ' AS paid_shortfall,
                    ' . PurchaseSettledExpr::overpaidCondition('pi', 'cur.code') . ' AS overpaid
               FROM purchase_invoices pi
               JOIN clients c        ON c.id   = pi.vendor_id
               JOIN currencies cur   ON cur.id = pi.currency_id
          LEFT JOIN currencies pcur  ON pcur.id = pi.payment_currency_id
          LEFT JOIN expense_categories ec ON ec.id = pi.expense_category_id AND ec.supplier_id = pi.supplier_id
          LEFT JOIN projects prj     ON prj.id = pi.project_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;

        // Efektivní plátcovství dodavatele pro tento doklad: primárně zmrazený snapshot
        // (migrace 0133), u legacy dokladů (NULL) fallback na živý příznak klienta. Editor
        // i daňová logika pracují s touto konkrétní bool hodnotou.
        $snapshot = $row['vendor_is_vat_payer'] ?? null;
        $vendorCurrent = $row['vendor_current_is_vat_payer'] ?? null;
        unset($row['vendor_current_is_vat_payer']);

        $row = $this->castInvoice($row);
        $row['payment_registry_check'] = $this->currentRegistryCheck($row);
        $row['vendor_is_vat_payer'] = $snapshot !== null
            ? (bool) (int) $snapshot
            : ($vendorCurrent !== null ? (bool) (int) $vendorCurrent : true);
        // Živý příznak z karty pro řádek identity partnera v detailu (doklad má vlastní snapshot výše).
        $row['vendor_current_is_vat_payer'] = $vendorCurrent !== null ? (bool) (int) $vendorCurrent : null;
        $row['items'] = $this->itemsFor($id);
        $row['vat_breakdown'] = $this->buildVatBreakdown($row['items']);
        $row['vat_allocations'] = $this->vatAllocationsFor($id, $supplierId);
        // Nárok a členění, se kterými doklad do evidence DPH opravdu jde (rozpis má přednost
        // před hlavičkou) — detail i editor je ukazují místo samotné hodnoty v hlavičce.
        $treatmentDate = (string) (($row['tax_date'] ?? null) ?: ($row['issue_date'] ?? ''));
        $row['vat_treatment'] = PurchaseVatTreatment::summarize(
            $row,
            \MyInvoice\Service\Report\VatLedgerService::classificationMapFor($this->db->pdo(), $supplierId),
            $treatmentDate === '' || VatStatusService::flagsAt($this->db->pdo(), $supplierId, $treatmentDate)['is_vat_payer'],
        );
        $row['totals'] = [
            'without_vat'         => $row['total_without_vat'],
            'vat'                 => $row['total_vat'],
            'with_vat'            => $row['total_with_vat'],
            'rounding'            => $row['rounding'],
            'advance_paid_amount' => $row['advance_paid_amount'],
            'amount_to_pay'       => $row['amount_to_pay'],
        ];

        // Propojení se zálohou (advance):
        //  - linked_advance   = záloha, kterou tato finální faktura vyúčtovává
        //  - settled_by       = finální faktura vyúčtovávající tuto zálohu (reverzně)
        //  - advance_link_suggestion = AI návrh (suggest & confirm), čeká na potvrzení
        //  - linked_advances  = všechny vyúčtované zálohy (faktura s víc zálohami nemá hlavičku,
        //                       {@see PurchaseAdvanceLinks}); linked_advance je první z nich
        $row['linked_advances'] = [];
        foreach ((new PurchaseAdvanceLinks($this->db))->advanceIds($supplierId, $id) as $linkedId) {
            $brief = $this->briefFor($linkedId, $supplierId);
            if ($brief !== null) {
                $row['linked_advances'][] = $brief;
            }
        }
        $row['linked_advance'] = $row['linked_advances'][0] ?? null;
        $row['advance_link_suggestion'] = $row['advance_link_suggested_id'] !== null
            ? $this->briefFor((int) $row['advance_link_suggested_id'], $supplierId)
            : null;
        // Zpětná vazba „kdo mě vyúčtoval". Platí i pro samostatný daňový doklad k platbě —
        // ten zálohovou fakturu nahrazuje, takže se stejně jako ona jednou vyúčtuje konečnou
        // fakturou a uživatel to na něm musí vidět.
        $row['settled_by'] = in_array((string) ($row['document_kind'] ?? ''), ['advance', 'tax_document'], true)
            ? $this->settledByFor($id, $supplierId)
            : null;
        // Zálohu může čerpat víc konečných faktur (PurchaseAdvanceDraw): všechny a zbytek zálohy.
        $row['settled_by_all'] = [];
        $row['advance_balance'] = null;
        if ($row['settled_by'] !== null) {
            foreach ((new PurchaseAdvanceLinks($this->db))->finalIds($supplierId, $id) as $finalId) {
                $brief = $this->briefFor($finalId, $supplierId);
                if ($brief !== null) {
                    $row['settled_by_all'][] = $brief;
                }
            }
        }
        if (($row['document_kind'] ?? '') === 'advance' && ($row['status'] ?? '') !== 'cancelled') {
            $row['advance_balance'] = (new PurchaseAdvanceDraw($this->db))->balance($supplierId, $row);
        }

        // Dobropis (credit_note): původní přijatá faktura, kterou opravuje (migrace 1096).
        //  - linked_parent = shrnutí té faktury (jen když je vazba nastavená a patří tenantovi)
        //  - has_parent_candidates = dobropis bez vazby, ale existuje faktura téhož dodavatele
        $row['linked_parent'] = ($row['parent_purchase_invoice_id'] ?? null) !== null
            ? $this->briefFor((int) $row['parent_purchase_invoice_id'], $supplierId)
            : null;
        $row['has_parent_candidates'] = false;
        if (($row['document_kind'] ?? '') === 'credit_note' && $row['parent_purchase_invoice_id'] === null) {
            $q = $this->db->pdo()->prepare(
                "SELECT EXISTS (
                          SELECT 1 FROM purchase_invoices pi
                           WHERE pi.supplier_id = ? AND pi.vendor_id = ?
                             AND pi.document_kind = 'invoice' AND pi.status != 'cancelled'
                             AND pi.id <> ?
                        )"
            );
            $q->execute([$supplierId, (int) ($row['vendor_id'] ?? 0), $id]);
            $row['has_parent_candidates'] = (bool) $q->fetchColumn();
        }
        // Reverzní pohled: dobropisy, které tento doklad opravují (na faktuře uvidím
        // „opravováno dobropisem X"). Může jich být víc (částečné dobropisy).
        $row['corrected_by'] = ($row['document_kind'] ?? '') !== 'credit_note'
            ? $this->correctedByFor($id, $supplierId)
            : [];
        // Zápočet dobropisu, kterého se doklad účastní (i jako cíl dohody o zápočtu bez
        // vazby dobropisu na tuto fakturu): detail podle něj ukáže oznámení zápočtu.
        $q = $this->db->pdo()->prepare(
            "SELECT EXISTS (SELECT 1 FROM credit_note_offsets
                             WHERE supplier_id = ? AND doc_type = 'purchase_invoice' AND invoice_id = ?)
                 OR EXISTS (SELECT 1 FROM credit_note_offsets
                             WHERE doc_type = 'purchase_invoice' AND credit_note_id = ? AND supplier_id = ?)"
        );
        $q->execute([$supplierId, $id, $id, $supplierId]);
        $row['has_credit_note_offset'] = (bool) $q->fetchColumn();

        // Příznaky pro UI tlačítka „spárovat" (zobrazit jen když existuje protějšek):
        //  - has_advance_candidates    = vyúčtovací faktura bez vazby a existuje nespárovaná záloha
        //                                (zálohová faktura NEBO samostatný DDKP, viz advanceCandidates())
        //  - has_settlement_candidates = záloha (nebo samostatný DDKP) bez vyúčtování a existuje
        //                                nepropojená finální faktura
        //
        // Kandidáti musí zrcadlit advanceCandidates()/settlementCandidates() — jinak tlačítko
        // zůstane skryté i tam, kde by párování prošlo. Přesně tohle byla příčina #17: samostatný
        // DDKP (nákup kartou, bez zálohové faktury) linkAdvance()/advanceCandidates() propojit umí
        // (viz 7c59a643), ale tenhle příznak počítal jen s document_kind='advance' → tlačítko
        // „spárovat se zálohou" se u DDKP nikdy nezobrazilo a uživatel neměl jak vazbu založit.
        $row['has_advance_candidates'] = false;
        $row['has_settlement_candidates'] = false;
        $vendorId = (int) ($row['vendor_id'] ?? 0);
        $documentKind = (string) ($row['document_kind'] ?? '');
        // "Zálohou" se pro účely párování chová i samostatný DDKP (bez rodičovské zálohy) —
        // DDKP navázaný NA zálohu (parent_purchase_invoice_id != null) se vyúčtovává přes ni,
        // proto se sem NEPOČÍTÁ (viz linkAdvance()).
        $isAdvanceLike = $documentKind === 'advance'
            || ($documentKind === 'tax_document' && $row['parent_purchase_invoice_id'] === null);
        if (!in_array($documentKind, ['advance', 'tax_document'], true)) {
            if ($documentKind === 'invoice' && $row['advance_purchase_invoice_id'] === null) {
                $q = $this->db->pdo()->prepare(
                    "SELECT EXISTS (
                              SELECT 1 FROM purchase_invoices pi
                               WHERE pi.supplier_id = ? AND pi.vendor_id = ?
                                 AND pi.id <> ?
                                 AND " . self::advanceCandidateSql('pi') . "
                            )"
                );
                $q->execute([$supplierId, $vendorId, $id]);
                $row['has_advance_candidates'] = (bool) $q->fetchColumn();
            }
        } elseif ($isAdvanceLike && ($row['settled_by'] === null
            || (($row['advance_balance']['shareable'] ?? false) && ($row['advance_balance']['remaining'] ?? 0.0) > 0.005))) {
            $q = $this->db->pdo()->prepare(
                "SELECT EXISTS (
                          SELECT 1 FROM purchase_invoices pi
                           WHERE pi.supplier_id = ? AND pi.vendor_id = ?
                             AND pi.document_kind = 'invoice' AND pi.status != 'cancelled'
                             AND pi.advance_purchase_invoice_id IS NULL AND pi.id <> ?
                             AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions pad
                                              WHERE pad.supplier_id = pi.supplier_id AND pad.final_invoice_id = pi.id)
                        )"
            );
            $q->execute([$supplierId, $vendorId, $id]);
            $row['has_settlement_candidates'] = (bool) $q->fetchColumn();
        }

        // Režim účetnictví K ROKU DOKLADU (ne k dnešku) — rozhoduje o obou hláškách níž.
        // Po přechodu z daňové evidence na podvojné účetnictví musí starší doklady mluvit
        // jazykem evidence a novější jazykem deníku. Jedno čtení pro celý find().
        //
        // Bez licence se deník nevede, i když je firma v podvojném režimu (právnická
        // osoba ho dostane už při založení, viz SupplierInitializer). Doklady se
        // nezaúčtují, takže hlášky o otevřeném 321/314 by mluvily o knize, kterou
        // uživatel nemá a ani neotevře (issue #146).
        $isDoubleEntry = $this->commercialFeatures->isAvailable()
            && $this->accountingModes->forYear($supplierId, $this->documentYear($row)) === 'double_entry';

        // Upozornění na dokladu se zálohou/DDKP, který zůstává NESPÁROVANÝ, i když k němu
        // pravděpodobně patří konkrétní nespárovaná faktura téhož dodavatele: dnes se rozdíl
        // (zaplaceno kartou/zálohou vs. co fakturuje konečná faktura) tiše drží na 314 beze
        // stopy. U DDKP rovnou spočítá, kolik DPH zbývá doúčtovat na 343 — stejné číslo, které
        // dnes uživatel dostane až z hlášky advance_settlement_ambiguous při neúspěšném pokusu
        // o zaúčtování (viz PostingService::appendAdvanceSettlementPurchase).
        // Konečná faktura k záloze s DDKP bez odpočtu zálohy: detail nabídne „Doplnit odpočet
        // zálohy z DDKP" (jinak dvojí odpočet DPH a doklad nejde zaúčtovat).
        $row['advance_deduction_missing'] = $documentKind === 'invoice' && $row['linked_advances'] !== []
            && (new \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction($this->db))->finalMissingDeduction($supplierId, $id);

        // Převzatý zápis odečtenou zálohu nedokládá: částku k úhradě musí ověřit uživatel.
        $row['source_deduction_unverified'] = $documentKind === 'invoice' && $row['advance_purchase_invoice_id'] !== null
            && (new PurchaseAdvanceDraw($this->db))->ownDeductionNeedsReview($supplierId, $id);

        $row['unsettled_notice'] = null;
        if ($isAdvanceLike && $row['status'] !== 'cancelled' && $row['settled_by'] === null) {
            $paid = $this->paidAdvanceAmount($id, $supplierId);
            if ($paid > 0.0) {
                $candidate = null;
                $candidatesForNotice = $this->settlementCandidatesFor(
                    $id, $vendorId, (int) ($row['currency_id'] ?? 0), (float) ($row['total_with_vat'] ?? 0), $supplierId,
                );
                foreach ($candidatesForNotice as $c) {
                    if ($c['document_kind'] === 'invoice') {
                        $candidate = $c;
                        break;
                    }
                }
                if ($candidate !== null) {
                    // Neplátce k DUZP daňového dokladu daň ze zálohy neuplatňuje, není co doúčtovat.
                    $remainingVat = $documentKind === 'tax_document'
                        && VatStatusService::payerAt(
                            $this->db->pdo(),
                            $supplierId,
                            (string) ($row['tax_date'] ?? $row['issue_date'] ?? date('Y-m-d')),
                        )
                        ? round((float) $candidate['total_vat'] - (float) $row['total_vat'], 2)
                        : null;
                    $label = $candidate['varsymbol'] ?? $candidate['vendor_invoice_number'] ?? ('#' . $candidate['id']);
                    // Samotné doporučení spárovat platí v obou režimech (bez něj se záloha
                    // započítá do výdajů dvakrát a DPH z DDKP zůstane bez konečné faktury).
                    // Čísla účtů ale patří jen do podvojného účetnictví — v daňové evidenci
                    // 314 ani 343 neexistují a hláška by odkazovala na neexistující místo.
                    $message = ($isDoubleEntry
                            ? 'Na účtu 314 zůstává z tohoto dokladu otevřených '
                            : 'Z tohoto dokladu zůstává nevypořádaných ')
                        . number_format($paid, 2, ',', ' ') . ' Kč. Od stejného dodavatele existuje '
                        . 'nespárovaná faktura ' . $label . ' (' . number_format((float) $candidate['total_with_vat'], 2, ',', ' ')
                        . ' Kč) — pravděpodobně k sobě patří, spárujte je tlačítkem výše.';
                    if ($remainingVat !== null) {
                        $message .= ($isDoubleEntry
                                ? ' Po spárování zbývá na 343 doúčtovat '
                                : ' Po spárování zbývá uplatnit DPH ')
                            . number_format($remainingVat, 2, ',', ' ')
                            . ' Kč (DPH faktury ' . number_format((float) $candidate['total_vat'], 2, ',', ' ')
                            . ' Kč − už uplatněná DPH z DDKP ' . number_format((float) $row['total_vat'], 2, ',', ' ') . ' Kč).';
                    }
                    $row['unsettled_notice'] = [
                        'paid_amount' => round($paid, 2),
                        'candidate' => [
                            'id'                    => (int) $candidate['id'],
                            'varsymbol'             => $candidate['varsymbol'],
                            'vendor_invoice_number' => $candidate['vendor_invoice_number'],
                            'total_with_vat'        => (float) $candidate['total_with_vat'],
                        ],
                        'remaining_vat_on_343' => $remainingVat,
                        'message'              => $message,
                    ];
                }
            }
        }

        // Bankovní úhrady dokladu — proklik z detailu na příslušný bankovní výpis.
        // Jen POSTED bank zápisy (journal_entries source_type='bank', reversed_by IS NULL),
        // vzor viz paidAdvanceAmount(). Splátky = víc řádků.
        $row['bank_payments'] = $this->bankPaymentsFor($id, $supplierId);
        // Hotovostní úhrady dokladu — pokladní doklady (PPD/VPD) POSTED přes journal_entry_id.
        $row['cash_payments'] = $this->cashPaymentsFor($id, $supplierId);
        // Úhrady zápočtem proti účtu (migrace 1126) — třetí zaúčtovaný kanál vedle banky
        // a pokladny. Bez něj by doklad uhrazený zápočtem hlásil mark_paid_unposted,
        // přestože zápis v deníku existuje.
        $row['settlement_payments'] = $this->settlementPaymentsFor($id, $supplierId);

        // Transparence ruční/legacy úhrady: status='paid', ale NEEXISTUJE žádná zaúčtovaná
        // úhrada (banka, pokladna, zápočet proti účtu, dohoda o zápočtu ani zápočet
        // dobropisu, viz settledByOffset()) → závazek 321 zůstává v deníku otevřený
        // (viz doklad 163). FE ukáže výrazné upozornění; proklik není kam vést.
        //
        // Jen pro rok vedený v podvojném účetnictví. V daňové evidenci / paušálu žádný deník
        // ani účet 321 neexistuje, ruční „Uhrazeno" je tam jediný způsob, jak úhradu
        // zaznamenat — varování by hlásilo závadu, která nemůže nastat. Režim viz
        // $isDoubleEntry výš (k roku dokladu, ne k dnešku).
        //
        // Konečná faktura navázaná na zálohovou fakturu: o zaúčtování rozhoduje úhrada
        // ZÁLOHY (314), ne vlastní platba faktury. Zaplacená záloha kryje fakturu přes
        // zúčtování 321/314 v jejím zápisu, takže „uhrazeno bez zaúčtované úhrady" tu
        // není pravda. Nezaplacená záloha naopak znamená, že zúčtování chybí — platbu
        // patří spárovat se zálohou, ne s fakturou ({@see linked_advance_unpaid}).
        // U faktury s víc zálohami platí obojí za všechny zálohové faktury: kryje ji jen
        // úhrada každé z nich a upozornění stačí na kteroukoli neuhrazenou.
        $linkedAdvanceIds = (string) ($row['document_kind'] ?? 'invoice') === 'invoice'
            ? array_values(array_map(
                static fn (array $a): int => (int) $a['id'],
                array_filter($row['linked_advances'], static fn (array $a): bool => (string) ($a['document_kind'] ?? '') === 'advance'),
            ))
            : [];
        $unpaidAdvanceIds = array_values(array_filter(
            $linkedAdvanceIds,
            fn (int $advanceId): bool => $this->paidAdvanceAmount($advanceId, $supplierId) <= 0.0,
        ));
        $linkedAdvancePaid = $linkedAdvanceIds !== [] && $unpaidAdvanceIds === [];
        $row['linked_advance_unpaid'] = $unpaidAdvanceIds !== [] && $isDoubleEntry
            && ($row['status'] ?? '') !== 'cancelled';
        $coveredByAdvance = $linkedAdvancePaid && (float) ($row['amount_to_pay'] ?? 0) <= 0.005;

        $row['mark_paid_unposted'] = ($row['status'] === 'paid')
            && $row['bank_payments'] === []
            && $row['cash_payments'] === []
            && $row['settlement_payments'] === []
            && !$coveredByAdvance
            && $isDoubleEntry
            && !$this->settledByOffset($row, $supplierId);
        // Spárovaná, ale nezaúčtovaná bankovní platba: doklad se tváří jako uhrazený,
        // závazek 321 ale v deníku zůstává otevřený, dokud platbu někdo nezaúčtuje.
        $row['bank_payments_unposted'] = $isDoubleEntry
            && ($row['status'] ?? '') !== 'cancelled'
            && array_any($row['bank_payments'], static fn (array $p): bool => !$p['posted']);
        return $row;
    }

    /**
     * Rok, do kterého doklad účetně patří — pod ním se hledá platný režim účetnictví.
     * Primárně DUZP (podle něj se účtuje), fallback datum vystavení a až nakonec dnešek.
     */
    private function documentYear(array $row): int
    {
        foreach (['tax_date', 'issue_date'] as $field) {
            $date = $row[$field] ?? null;
            if (is_string($date) && preg_match('/^(\d{4})-/', $date, $m) === 1) {
                return (int) $m[1];
            }
        }
        return (int) date('Y');
    }

    /** Součet {@see PurchaseSettledExpr::settled()} dokladu (bez zvláštních případů paidAmount()). */
    public function settledAmount(int $invoiceId, int $supplierId): float
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . PurchaseSettledExpr::settled('pi') . ' FROM purchase_invoices pi WHERE pi.id = ? AND pi.supplier_id = ?');
        $stmt->execute([$invoiceId, $supplierId]);
        return (float) $stmt->fetchColumn();
    }

    /**
     * Úhrady přijaté faktury po jednotlivých řádcích, ze stejných kanálů, se stejnými filtry
     * a ve stejné měně a znaménku jako součet {@see PurchaseSettledExpr::settled()}: bankovní
     * párování (přepočet {@see PurchaseSettledExpr::bankAmountSql()}), vystavené pokladní doklady
     * ({@see PurchaseSettledExpr::cashAmountSql()}, příjmový záporně), potvrzené zápočtové dohody,
     * potvrzené zápočty proti účtu, zápočty dobropisu a úhrada mimo evidenci. Součet těchto řádků
     * je `settled()`. Navíc u dobropisu řádek `credit_note_applied`: zápočet dobropisu proti
     * faktuře `settled()` dobropisu nezvedá, ale {@see \MyInvoice\Service\Invoice\CreditNoteOffsetService}
     * mu nastaví stav `paid`, takže `paidAmount()` vrátí jeho `amount_to_pay`. Zbylý rozdíl proti
     * `paidAmount()` má jen DDKP a ruční „uhrazeno" bez úhrady. Hlídá to AccountingDocumentTest.
     *
     * @return list<array{channel:string, date:?string, reference:?string, amount:float}>
     */
    public function settlementRows(int $invoiceId, int $supplierId): array
    {
        return array_map(static fn (array $r): array => [
            'channel' => $r['channel'], 'date' => $r['date'], 'reference' => $r['reference'], 'amount' => $r['amount'],
        ], $this->settlementRowsFor([$invoiceId], $supplierId)[$invoiceId] ?? []);
    }

    /**
     * Tytéž řádky dávkově pro víc dokladů firmy, navíc s vazbou na zdroj: `source_id` je pohyb,
     * pokladní doklad, dohoda, zápočet proti účtu nebo protějšek zápočtu dobropisu (`outside`
     * zdroj nemá). U banky `matched_amount` (díl pohybu v měně pohybu, bez znaménka) a `posted`
     * (živý zaúčtovaný zápis pohybu, stejná podmínka jako kurz v bankAmountSql()).
     * Řádky dokladu jdou podle data (bez data na konci), pak podle kanálu a zdroje.
     *
     * {@see \MyInvoice\Repository\FxSettlementEvidenceRepository} čte úhrady k datu včetně storen
     * pro kurzové rozdíly; je to jiný účel, proto se s tímto výčtem nesjednocuje.
     *
     * @param list<int> $invoiceIds
     * @return array<int, list<array{channel:string, date:?string, reference:?string, amount:float,
     *                               source_id:?int, matched_amount:?float, posted:?bool}>> ID dokladu → řádky
     */
    public function settlementRowsFor(array $invoiceIds, int $supplierId): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($invoiceIds)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "SELECT pi.id AS doc_id, 1 AS seq, 'bank' AS channel, DATE(pmbt.posted_at) AS paid_on,
                       CONCAT('výpis ', COALESCE(NULLIF(pmbs.statement_number, ''), CONCAT('#', pmbt.statement_id))) AS reference,
                       " . PurchaseSettledExpr::bankAmountSql('pm', 'pmbt', 'pmbs', 'pi', 'pmdc') . " AS amount,
                       pm.bank_transaction_id AS source_id, pm.id AS row_id, pm.amount AS matched_amount,
                       EXISTS (SELECT 1 FROM journal_entries pmje
                                WHERE pmje.supplier_id = pm.supplier_id AND pmje.source_type = 'bank'
                                  AND pmje.source_id = pm.bank_transaction_id
                                  AND pmje.posted_at IS NOT NULL AND pmje.reversed_by IS NULL) AS posted
                  FROM purchase_invoices pi
                  JOIN payment_matches pm ON pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id
             LEFT JOIN bank_transactions pmbt ON pmbt.id = pm.bank_transaction_id
             LEFT JOIN bank_statements pmbs ON pmbs.id = pmbt.statement_id
             LEFT JOIN currencies pmdc ON pmdc.id = pi.currency_id
                 WHERE pi.id IN ({$in}) AND pi.supplier_id = ?
             UNION ALL
                SELECT pi.id, 2, 'cash', pcd.issue_date, pcd.doc_number, " . PurchaseSettledExpr::cashAmountSql('pcd', 'pi', 'pcdc') . ",
                       pcd.id, pcd.id, NULL, NULL
                  FROM purchase_invoices pi
                  JOIN cash_documents pcd ON pcd.supplier_id = pi.supplier_id AND pcd.purchase_invoice_id = pi.id AND pcd.status = 'posted'
             LEFT JOIN currencies pcdc ON pcdc.id = pi.currency_id
                 WHERE pi.id IN ({$in}) AND pi.supplier_id = ?
             UNION ALL
                SELECT oi.doc_id, 3, 'offset', oa.agreement_date, oa.document_no, oi.amount, oa.id, oi.id, NULL, NULL
                  FROM offset_agreement_items oi
                  JOIN offset_agreements oa ON oa.id = oi.agreement_id AND oa.status = 'confirmed'
                 WHERE oi.doc_id IN ({$in}) AND oi.supplier_id = ? AND oi.doc_type = 'purchase_invoice'
             UNION ALL
                SELECT s.doc_id, 4, 'settlement', s.settled_on, TRIM(CONCAT(COALESCE(coa.account_code, ''), ' ', COALESCE(coa.name, ''))), s.amount,
                       s.id, s.id, NULL, NULL
                  FROM invoice_settlements s
             LEFT JOIN chart_of_accounts coa ON coa.id = s.account_id AND coa.supplier_id = s.supplier_id
                 WHERE s.doc_id IN ({$in}) AND s.supplier_id = ? AND s.doc_type = 'purchase_invoice' AND s.status = 'confirmed'
             UNION ALL
                SELECT cno.invoice_id, 5, 'credit_note', cno.offset_on, COALESCE(cn.varsymbol, cn.vendor_invoice_number), cno.amount,
                       cno.credit_note_id, cno.id, NULL, NULL
                  FROM credit_note_offsets cno
             LEFT JOIN purchase_invoices cn ON cn.id = cno.credit_note_id AND cn.supplier_id = cno.supplier_id
                 WHERE cno.invoice_id IN ({$in}) AND cno.supplier_id = ? AND cno.doc_type = 'purchase_invoice'
             UNION ALL
                SELECT cno.credit_note_id, 6, 'credit_note_applied', cno.offset_on, COALESCE(inv.varsymbol, inv.vendor_invoice_number), -cno.amount,
                       cno.invoice_id, cno.id, NULL, NULL
                  FROM credit_note_offsets cno
             LEFT JOIN purchase_invoices inv ON inv.id = cno.invoice_id AND inv.supplier_id = cno.supplier_id
                 WHERE cno.credit_note_id IN ({$in}) AND cno.supplier_id = ? AND cno.doc_type = 'purchase_invoice'
             UNION ALL
                SELECT pi.id, 7, 'outside', NULL, NULL, pi.settled_outside_amount, NULL, NULL, NULL, NULL
                  FROM purchase_invoices pi
                 WHERE pi.id IN ({$in}) AND pi.supplier_id = ? AND pi.settled_outside_amount <> 0
              ORDER BY doc_id, paid_on IS NULL, paid_on, seq, source_id, row_id";
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(array_merge(...array_fill(0, 7, [...$chunk, $supplierId])));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int) $r['doc_id']][] = [
                    'channel'        => (string) $r['channel'],
                    'date'           => $r['paid_on'] !== null ? substr((string) $r['paid_on'], 0, 10) : null,
                    'reference'      => $r['reference'] !== null && trim((string) $r['reference']) !== '' ? (string) $r['reference'] : null,
                    'amount'         => round((float) $r['amount'], 2),
                    'source_id'      => $r['source_id'] !== null ? (int) $r['source_id'] : null,
                    'matched_amount' => $r['matched_amount'] !== null ? (float) $r['matched_amount'] : null,
                    'posted'         => $r['posted'] !== null ? (bool) $r['posted'] : null,
                ];
            }
        }
        return $out;
    }

    /**
     * Má zápis dvojici přeúčtovanou platným opravným zápisem? V uzavřeném období zůstává původní
     * zápis živý, přeúčtování eviduje jen `journal_pair_reversals` a opravný zápis vazbu na doklad
     * nemá. Co na účtu zbylo, se z původního zápisu nepozná, proto nic nedokládá.
     */
    private static function repostedSql(string $entry): string
    {
        return "EXISTS (SELECT 1 FROM journal_pair_reversals jpr
                         JOIN journal_entries jprc ON jprc.supplier_id = jpr.supplier_id AND jprc.id = jpr.reversal_entry_id AND jprc.reversed_by IS NULL
                        WHERE jpr.supplier_id = {$entry}.supplier_id AND jpr.entry_id = {$entry}.id)";
    }

    /**
     * Vyrovnaly zápočty podložené deníkem celý závazek dokladu? Úzká obdoba kontroly
     * {@see ClosingRepository::paidPurchasesOpenSaldo()} pro jeden doklad. Závazek i zápočty se
     * berou v Kč z téhož účtu v deníku ({@see payableInJournal()}), ne z částek v hlavičce:
     * odečtená záloha bez zúčtování 321/314 ani úhrada mimo evidenci závazek nesnižují a zápočet
     * na jiném účtu nechá otevřené oba. Dohoda se počítá, když MD jejího živého zápisu na tom účtu
     * kryje všechny její přijaté doklady, které tam mají závazek: zápis je jeden za celou dohodu
     * a nejde z něj poznat, komu z nich MD patří. Nestačí-li, varují všechny. Rozdíl 1 haléře mezi
     * stranami dohoda připouští ({@see \MyInvoice\Service\Accounting\OffsetService}).
     * Zápočet dobropisu (z obou stran) vlastní zápis nemá, vyrovnává ho až předpis protějšku,
     * proto se počítá jen s protějškem, jehož závazek na témže účtu v deníku kryje všechny jeho zápočty i úhrady.
     * Má-li tam méně (zbytek na 325 nebo 378), nejde poznat, který ze zápočtů vyrovnal.
     *
     * „Týž účet" je syntetika a hranice 1 Kč, obojí jako v K3. Rozdíl mezi analytikami 321 je věc
     * saldokonta, ne chybějící úhrada (zápočet dobropisu proti jeho opravované faktuře ho připouští,
     * proti jiné faktuře ho {@see \MyInvoice\Service\Invoice\CreditNoteOffsetService} odmítne).
     * Chybějící úhrada není ani zbytek po kurzovém přecenění: u převzatých dokladů s navázaným
     * přeceněním ho K3 hlásí, zde se záměrně nepočítá.
     *
     * Dvojice faktura + dobropis BEZ evidovaného zápočtu varuje dál, i když ji K3 (součet za
     * skupinu) nehlásí: ruční „uhrazeno" na obou neříká, zda se započetly, nebo se platily.
     *
     * @param array<string,mixed> $row řádek dokladu (id, document_kind, total_with_vat, exchange_rate)
     */
    private function settledByOffset(array $row, int $supplierId): bool
    {
        $id = (int) $row['id'];
        $payable = $this->payableInJournal($row, $supplierId);
        if ($payable === null) {
            return false;
        }
        $account = $this->db->pdo()->quote($payable['synthetic'] . '%');
        $linesOnAccount = static fn (string $select, string $entry, string $side = ''): string =>
            "(SELECT {$select} FROM journal_entry_lines ol FORCE INDEX (idx_jel_supplier_entry)
                       JOIN chart_of_accounts oa1 ON oa1.id = ol.account_id
                       LEFT JOIN chart_of_accounts oa2 ON oa2.id = oa1.parent_id
                      WHERE ol.entry_id = {$entry}.id AND ol.supplier_id = {$entry}.supplier_id{$side}
                        AND (oa1.account_code LIKE {$account} OR oa2.account_code LIKE {$account}))";
        // Počáteční stavy: účet závazku nese vazba jen z importu XLSX. Převody ho neukládají, bere se
        // výchozí 321, na který doklad vyrovnává i dohoda. Řádky otevření se záměrně nečtou: jeden zápis
        // nese doklady celé firmy, některé převody ho dělí po účtech a nulový zůstatek vynechají.
        // Přísnější než OpeningBalanceDocuments::inOpeningSql(): zápis musí být zaúčtovaný.
        $postedOnAccount = static fn (string $doc): string =>
            '(' . DocumentPostingGroup::postedEntryExistsSql('purchase_invoice', "{$doc}.id", "{$doc}.supplier_id", 'cpe', 'AND EXISTS ' . $linesOnAccount('1', 'cpe'))
            . " OR EXISTS (SELECT 1 FROM journal_entry_document_links cpl
                             JOIN journal_entries cpo ON cpo.id = cpl.entry_id AND cpo.supplier_id = cpl.supplier_id
                             LEFT JOIN chart_of_accounts cpa ON cpa.id = cpl.opening_account_id
                            WHERE cpl.supplier_id = {$doc}.supplier_id AND cpl.doc_type = 'purchase_invoice' AND cpl.doc_id = {$doc}.id
                              AND cpo.source_type = 'opening' AND cpo.posted_at IS NOT NULL AND cpo.reversed_by IS NULL
                              AND COALESCE(cpa.account_code, '" . PurchasePayableAccount::DEFAULT_PAYABLE . "') LIKE {$account}))";
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(SUM(oi.amount), 0)
               FROM offset_agreement_items oi
               JOIN offset_agreements oa ON oa.id = oi.agreement_id AND oa.status = 'confirmed'
               JOIN journal_entries e ON e.supplier_id = oi.supplier_id AND e.source_type = 'offset'
                AND e.source_id = oa.id AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
                AND NOT " . self::repostedSql('e') . "
              WHERE oi.supplier_id = ? AND oi.doc_type = 'purchase_invoice' AND oi.doc_id = ?
                AND " . $linesOnAccount('COALESCE(SUM(ol.signed_amount), 0)', 'e', " AND ol.side = 'debit'") . " + 0.015 >= (
                    SELECT SUM(oi2.amount)
                      FROM offset_agreement_items oi2
                      JOIN purchase_invoices od ON od.id = oi2.doc_id AND od.supplier_id = oi2.supplier_id
                     WHERE oi2.agreement_id = oa.id AND oi2.supplier_id = oa.supplier_id AND oi2.doc_type = 'purchase_invoice'
                       AND " . $postedOnAccount('od') . ')'
        );
        $stmt->execute([$supplierId, $id]);
        $offset = (float) $stmt->fetchColumn();

        // Částka zápočtu je v měně faktury. Mají-li oba doklady tutéž měnu, vyrovnává protějšek svým kurzem.
        // `claimed` je v Kč vše, co má závazek protějšku krýt: jeho zápočty, dohody, banka i pokladna (faktura zaplacená
        // znovu celá, vyplacený započtený dobropis). Úhradu mimo evidenci uložená neuhrazená část v počátečních stavech už nenese,
        // proto se vynechá; protějšek, který ji má a tuto část ne, závazek nedokládá vůbec.
        // Úhrady jsou v měně dokladu a účet snižují kurzem dokladu. Platba v jiné měně se oceňuje korunami, které odešly:
        // z korunového účtu přímo, z devizového podle zápisu pohybu, do zaúčtování platí za celý doklad. Uvádí-li banka
        // původní částku v měně dokladu, platí přesně ta. Co u ostatních vyjde navíc
        // v kurzové toleranci, je kurzový rozdíl, ne přeplatek. Procento je totéž jako u banky, počítá se ze zaplacené částky.
        // Zápočet, který převod navázal na zápis banky nebo pokladny, je u cizoměnového dokladu v Kč. Na účtech kurzových
        // rozdílů je to jen tento rozdíl a nepočítá se, jinde (haléře, poplatek, vyrovnání) se přičte bez přepočtu kurzem.
        // Znaménko nese součet, vrácený přeplatek se tak odečte.
        // Protějšků má doklad jednotky, posuzují se proto po jednom týmž pravidlem jako doklad sám.
        $rate = static fn (string $doc): string => "COALESCE(NULLIF({$doc}.exchange_rate, 0), 1)";
        $offsetCzk = "cno.amount * IF(cp.currency_id = inv.currency_id, {$rate('cp')}, {$rate('inv')})";
        $foreignBank = static fn (string $amount): string => "COALESCE((SELECT SUM({$amount})
                       FROM payment_matches bpm
                       JOIN bank_transactions bbt ON bbt.id = bpm.bank_transaction_id
                       JOIN bank_statements bbs ON bbs.id = bbt.statement_id
                       JOIN currencies bdc ON bdc.id = cp.currency_id
                      WHERE bpm.supplier_id = cp.supplier_id AND bpm.purchase_invoice_id = cp.id
                        AND UPPER(COALESCE(NULLIF(bbt.currency, ''), NULLIF(bbs.currency, ''), 'CZK')) <> UPPER(bdc.code)), 0)";
        $evidence = PurchaseSettledExpr::bankAmountSql('bpm', 'bbt', 'bbs', 'cp', 'bdc');
        $bookedRate = "(SELECT SUM(IF(bl.side = 'debit', bl.signed_amount, 0)) / NULLIF(ABS(bbt.amount), 0)
                          FROM journal_entries be
                          JOIN journal_entry_lines bl FORCE INDEX (idx_jel_supplier_entry) ON bl.entry_id = be.id AND bl.supplier_id = be.supplier_id
                         WHERE be.supplier_id = bpm.supplier_id AND be.source_type = 'bank' AND be.source_id = bbt.id
                           AND be.posted_at IS NOT NULL AND be.reversed_by IS NULL)";
        $original = PurchaseSettledExpr::originalAmountSql('bpm', 'bbt', 'bdc');
        $sent = 'IF(bbt.amount > 0, -1, 1) * bpm.amount';
        $paidCzk = "CASE WHEN {$original} IS NOT NULL THEN {$evidence} * {$rate('cp')}
                         WHEN COALESCE(NULLIF(bbt.currency, ''), NULLIF(bbs.currency, ''), 'CZK') = 'CZK' THEN {$sent}
                         ELSE COALESCE({$sent} * {$bookedRate}, {$evidence} * {$rate('cp')}) END";
        $converted = static fn (string $amount): string => "COALESCE((SELECT SUM({$amount}) FROM invoice_settlements bst
                                    JOIN journal_entries bse ON bse.id = bst.journal_entry_id AND bse.source_type IN ('bank', 'cash')
                                    JOIN currencies bsc ON bsc.id = cp.currency_id AND bsc.code <> 'CZK'
                                    JOIN chart_of_accounts bsa ON bsa.id = bst.account_id
                                   WHERE bst.supplier_id = cp.supplier_id AND bst.doc_type = 'purchase_invoice'
                                     AND bst.doc_id = cp.id AND bst.status = 'confirmed'), 0)";
        $foreignCash = "COALESCE((SELECT SUM(" . PurchaseSettledExpr::cashAmountSql('fcd', 'cp', 'fdc') . ")
                                    FROM cash_documents fcd JOIN currencies fdc ON fdc.id = cp.currency_id
                                   WHERE fcd.supplier_id = cp.supplier_id AND fcd.purchase_invoice_id = cp.id AND fcd.status = 'posted'
                                     AND fcd.settled_document_amount IS NULL AND UPPER(fcd.currency_code) <> UPPER(fdc.code)), 0)";
        $recorded = 'ABS((' . PurchaseSettledExpr::settled('cp') . " - COALESCE(cp.settled_outside_amount, 0) - {$converted('bst.amount')}
                          - {$foreignBank($evidence)}) * {$rate('cp')} + {$foreignBank($paidCzk)}
                          + {$converted("IF({$this->fxAccountSql($supplierId, 'bsa.account_code', 'bse.entry_date')}, 0, bst.amount)")})";
        $foreign = "ABS({$foreignBank("IF({$original} IS NULL, {$paidCzk}, 0)")} + {$foreignCash} * {$rate('cp')}) AS foreign_czk, ABS({$foreignBank("IF({$original} IS NULL AND bbt.card_last4 IS NOT NULL, {$paidCzk}, 0)")}) AS foreign_card_czk";
        $stmt = $this->db->pdo()->prepare(
            "SELECT cp.id, cp.document_kind, cp.total_with_vat, cp.exchange_rate, cp.settled_outside_amount, cp.advance_paid_amount, cp.currency_id,
                    {$offsetCzk} AS offset_czk, {$offsetCzk} + {$recorded} AS claimed, {$foreign}
               FROM credit_note_offsets cno
               JOIN purchase_invoices cp ON cp.id = cno.credit_note_id AND cp.supplier_id = cno.supplier_id
               JOIN purchase_invoices inv ON inv.id = cno.invoice_id AND inv.supplier_id = cno.supplier_id
              WHERE cno.supplier_id = ? AND cno.doc_type = 'purchase_invoice' AND cno.invoice_id = ?
              UNION ALL
             SELECT cp.id, cp.document_kind, cp.total_with_vat, cp.exchange_rate, cp.settled_outside_amount, cp.advance_paid_amount, cp.currency_id, cno.amount * {$rate('cp')}, {$recorded}, {$foreign}
               FROM credit_note_offsets cno
               JOIN purchase_invoices cp ON cp.id = cno.invoice_id AND cp.supplier_id = cno.supplier_id
              WHERE cno.supplier_id = ? AND cno.doc_type = 'purchase_invoice' AND cno.credit_note_id = ?"
        );
        $stmt->execute([$supplierId, $id, $supplierId, $id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $counterparty) {
            $other = $this->payableInJournal($counterparty, $supplierId);
            if ($other === null || $other['synthetic'] !== $payable['synthetic']
                || $this->hasManualEntryOnPayable($supplierId, $counterparty, $other['synthetic'])
            ) {
                continue;
            }
            $card = (float) $counterparty['foreign_card_czk'];
            $tolerance = max(FxPaymentSettlement::AMOUNT_TOLERANCE,
                FxPaymentSettlement::matchTolerance((float) $counterparty['foreign_czk'] - $card, 0.0)
                + FxPaymentSettlement::matchTolerance($card, 0.0, card: true));
            if ((float) $counterparty['claimed'] <= $other['amount'] + $tolerance + 0.00001) {
                $offset += (float) $counterparty['offset_czk'];
            }
        }
        return $offset > 0.0 && abs($payable['amount'] - $offset) <= 1.0 + 0.00001
            && !$this->hasManualEntryOnPayable($supplierId, $row, $payable['synthetic']);
    }

    /**
     * Strana závazku: 1 = faktura (Dal), −1 = dobropis a záporný doklad (MD).
     *
     * @param array<string,mixed> $row řádek dokladu (document_kind, total_with_vat)
     */
    private static function payableDirection(array $row): float
    {
        return ($row['document_kind'] ?? 'invoice') === 'credit_note' || (float) ($row['total_with_vat'] ?? 0) < 0.0 ? -1.0 : 1.0;
    }

    /**
     * Mění účet závazku ruční zápis navázaný nebo rozepsaný na doklad? Zápis může závazek vyrovnat, přesunout i zvýšit,
     * může patřit víc dokladům nebo jen opakovat zápočet, který převod uložil u dokladu. Kolik z něj připadá na doklad,
     * se tu proto neodhaduje a zápočet nic nedokládá. Čistý kurzový rozdíl ({@see fxAccountSql()}) cizoměnového dokladu nevadí:
     * úhrada se oceňuje kurzem dokladu a už ho nese. Vlastní předpis a zápis evidovaného zápočtu proti účtu jsou započtené jinde.
     *
     * @param array<string,mixed> $row řádek dokladu (id, currency_id)
     */
    private function hasManualEntryOnPayable(int $supplierId, array $row, string $synthetic): bool
    {
        $id = (int) $row['id'];
        $code = 'COALESCE(pa.account_code, ca.account_code)';
        $fx = $this->isCzkCurrency((int) $row['currency_id']) ? 'FALSE' : $this->fxAccountSql($supplierId, $code, 'e.entry_date');
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1
               FROM (SELECT dl.entry_id FROM journal_entry_document_links dl
                      WHERE dl.supplier_id = ? AND dl.doc_type = 'purchase_invoice' AND dl.doc_id = ? AND dl.fx_revaluation = 0
                     UNION
                     SELECT ja.entry_id FROM journal_settlement_allocations ja
                      WHERE ja.supplier_id = ? AND ja.doc_type = 'purchase_invoice' AND ja.doc_id = ?) m
               JOIN journal_entries e ON e.id = m.entry_id AND e.supplier_id = ? AND e.source_type = 'manual'
                AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
               JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
               JOIN chart_of_accounts ca ON ca.id = l.account_id
               LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
              WHERE NOT EXISTS (SELECT 1 FROM journal_document_postings own
                                 WHERE own.supplier_id = e.supplier_id AND own.entry_id = e.id
                                   AND own.doc_type = 'purchase_invoice' AND own.doc_id = ?)
                AND NOT EXISTS (SELECT 1 FROM invoice_settlements stl
                                 WHERE stl.journal_entry_id = e.id AND stl.supplier_id = e.supplier_id
                                   AND stl.doc_type = 'purchase_invoice' AND stl.doc_id = ? AND stl.status = 'confirmed')
              GROUP BY e.id
             HAVING SUM({$code} LIKE ?) > 0
                AND (SUM({$fx}) = 0 OR SUM({$code} NOT LIKE ? AND NOT {$fx}) > 0)
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $id, $supplierId, $id, $supplierId, $id, $id, $synthetic . '%', $synthetic . '%']);
        return $stmt->fetchColumn() !== false;
    }

    /** Podmínka „účet je kurzová ztráta nebo zisk" podle účetního rámce platného v den zápisu: 563/663, podle vyhlášky 504 545/645. */
    private function fxAccountSql(int $supplierId, string $code, string $date): string
    {
        $frameworks = new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db));
        $sql = 'FALSE';
        foreach ($frameworks->forInterval($supplierId, '1900-01-01', '9999-12-31') as $from => $framework) {
            $profile = new AccountingRoleProfile($framework);
            $sql = "IF({$date} >= {$this->db->pdo()->quote($from)}, LEFT({$code}, 3) IN ('{$profile->account('fx.loss')}', '{$profile->account('fx.gain')}'), {$sql})";
        }
        return $sql;
    }

    /**
     * Je závazek vyšší, než kolik z dokladu zbývá po odečtené záloze a úhradě mimo evidenci? Pak je tato část na účtu
     * vyrovnaná jinde (záloha účtovaná přímo na 321, úhrada před převodem) a sám závazek nedokládá, kolik zbývá uhradit.
     *
     * @param array<string,mixed> $row řádek dokladu
     */
    private static function exceedsRemainder(array $row, float $payable): bool
    {
        $deducted = abs((float) $row['advance_paid_amount']) + abs((float) $row['settled_outside_amount']);
        return $deducted > 0.005
            && $payable > (abs((float) $row['total_with_vat']) - $deducted) * self::rateOf($row) + 1.0 + 0.00001;
    }

    /** @param array<string,mixed> $row řádek dokladu */
    private static function rateOf(array $row): float
    {
        $rate = (float) ($row['exchange_rate'] ?? 0);
        return $rate > 0.0 ? $rate : 1.0;
    }

    /**
     * Závazek dokladu v Kč a syntetika, na které v deníku vznikl (typicky 321, u účtenek i 325,
     * {@see PurchasePayableAccount}): čistý pohyb všech živých zápisů dokladu (zúčtovaná záloha
     * 321/314 je v něm odečtená), jinak částka v počátečních stavech, bez ní celý doklad. Závazek
     * vyšší než zbytek dokladu nic nedokládá ({@see exceedsRemainder()}). Předpis
     * s víc možnými závazky (např. 325 a 381) se posuzuje na 321 jako při zaúčtování dohody,
     * analytiky jedné syntetiky jsou závazek jediný. Leží-li část závazku na jiném závazkovém
     * účtu skupin 32 a 37 (přeúčtovaná na 325), vyrovnaný účet o celém závazku nic neříká; totéž
     * protisměrné analytiky mimo 321, na 321 se sčítají jako v K3. Zálohy, pohledávky, časové
     * rozlišení ani srážková daň (342) závazkem vůči dodavateli nejsou.
     *
     * @param array<string,mixed> $row řádek dokladu (id, document_kind, total_with_vat, exchange_rate, settled_outside_amount, advance_paid_amount)
     * @return array{synthetic:string, amount:float}|null null = závazek dokladu deník nedokládá
     */
    private function payableInJournal(array $row, int $supplierId): ?array
    {
        $id = (int) $row['id'];
        $entries = array_column((new DocumentPostingGroup($this->db))->active($supplierId, 'purchase_invoice', $id), 'id');
        if ($entries !== []) {
            $in = implode(',', array_fill(0, count($entries), '?'));
            $reposted = $this->db->pdo()->prepare("SELECT 1 FROM journal_entries e WHERE e.supplier_id = ? AND e.id IN ({$in}) AND " . self::repostedSql('e') . ' LIMIT 1');
            $reposted->execute([$supplierId, ...$entries]);
            if ($reposted->fetchColumn() !== false) {
                return null;
            }
            $stmt = $this->db->pdo()->prepare(
                "SELECT ca.account_code, ca.account_type, pa.account_code AS parent_code,
                        SUM(CASE WHEN l.side = 'credit' THEN l.signed_amount ELSE -l.signed_amount END) AS net
                   FROM journal_entry_lines l
                   JOIN chart_of_accounts ca ON ca.id = l.account_id
                   LEFT JOIN chart_of_accounts pa ON pa.id = ca.parent_id
                  WHERE l.supplier_id = ? AND l.entry_id IN ({$in})
                  GROUP BY ca.account_code, ca.account_type, pa.account_code"
            );
            $stmt->execute([$supplierId, ...$entries]);
            $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $synthetics = array_map(static fn (array $a): string => substr((string) $a['account_code'], 0, 3), $accounts);
            $synthetic = PurchasePayableAccount::payableFromCodes(array_values(array_unique($synthetics))) ?? PurchasePayableAccount::DEFAULT_PAYABLE;
            $onAccount = array_filter($accounts, static fn (array $a): bool =>
                str_starts_with((string) $a['account_code'], $synthetic) || str_starts_with((string) $a['parent_code'], $synthetic));
            if ($onAccount !== []) {
                $direction = self::payableDirection($row);
                $net = $direction * array_sum(array_map(floatval(...), array_column($onAccount, 'net')));
                foreach ($accounts as $i => $account) {
                    $part = $direction * (float) $account['net'];
                    $elsewhere = isset($onAccount[$i])
                        ? $synthetic !== PurchasePayableAccount::DEFAULT_PAYABLE && $part < 0.0
                        : $part > 0.0 && $account['account_type'] === 'liability' && in_array(substr((string) $account['account_code'], 0, 2), ['32', '37'], true);
                    if ($elsewhere) {
                        return null;
                    }
                }
                if ($net <= 0.0 || self::exceedsRemainder($row, $net)) {
                    return null;
                }
                return ['synthetic' => $synthetic, 'amount' => $net];
            }
            // Vlastní závazek na jiných účtech má přednost před počátečním stavem.
            if (array_filter($synthetics, static fn (string $code): bool => PurchasePayableAccount::payableFromCodes([$code]) !== null) !== []) {
                return null;
            }
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT l.opening_amount, a.account_code
               FROM journal_entry_document_links l
               JOIN journal_entries e ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
               LEFT JOIN chart_of_accounts a ON a.id = l.opening_account_id
              WHERE l.supplier_id = ? AND l.doc_type = 'purchase_invoice' AND l.doc_id = ?
                AND e.source_type = 'opening' AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL
              ORDER BY e.entry_date DESC, e.id DESC LIMIT 1"
        );
        $stmt->execute([$supplierId, $id]);
        $opening = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($opening === false) {
            return null;
        }
        $amount = $opening['opening_amount'] !== null
            ? abs((float) $opening['opening_amount'])
            : abs((float) $row['total_with_vat']) * self::rateOf($row);
        if ($opening['opening_amount'] === null && self::exceedsRemainder($row, $amount)) {
            return null;
        }
        return [
            'synthetic' => substr((string) ($opening['account_code'] ?? PurchasePayableAccount::DEFAULT_PAYABLE), 0, 3),
            'amount'    => $amount,
        ];
    }

    /**
     * Bankovní úhrady přijaté faktury pro proklik na výpis (statement_id). Zahrnuje
     * všechna spárování (`payment_matches`), i dosud nezaúčtovaná: faktura spárovaná
     * s platbou se tváří jako uhrazená, takže detail musí ukázat, čím je uhrazená,
     * a u nezaúčtované platby upozornit, že závazek 321 zůstává v deníku otevřený.
     * Zaúčtovaná platba nese `journal_entry_id` živého bank zápisu (source_type='bank',
     * source_id=bank_transaction_id, reversed_by IS NULL), nezaúčtovaná `posted=false`
     * a důvod čekajícího návrhu z fronty (`posting_note`, např. cross_currency).
     * Řazeno dle data pohybu.
     *
     * @return list<array{bank_transaction_id:int, statement_id:int, amount:float,
     *                     posted_at:string, counterparty:?string, currency:string,
     *                     journal_entry_id:?int, posted:bool, posting_note:?string,
     *                     original_amount:?float, original_currency:?string}>
     */
    private function bankPaymentsFor(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pm.bank_transaction_id, bt.statement_id, pm.amount,
                    bt.posted_at, bt.counterparty_name, je.id AS journal_entry_id,
                    bt.original_amount, bt.original_currency,
                    UPPER(COALESCE(bt.currency, bs.currency, 'CZK')) AS currency,
                    (SELECT bps.note FROM bank_posting_suggestions bps
                      WHERE bps.supplier_id = pm.supplier_id AND bps.bank_transaction_id = pm.bank_transaction_id
                        AND bps.status IN ('pending', 'needs_input', 'blocked')
                      ORDER BY bps.id DESC LIMIT 1) AS posting_note
               FROM payment_matches pm
               JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
               JOIN bank_statements bs ON bs.id = bt.statement_id
          LEFT JOIN journal_entries je
                 ON je.supplier_id = pm.supplier_id AND je.source_type = 'bank'
                AND je.source_id = pm.bank_transaction_id AND je.reversed_by IS NULL
              WHERE pm.supplier_id = ? AND pm.purchase_invoice_id = ?
              ORDER BY bt.posted_at, pm.id"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $posted = $r['journal_entry_id'] !== null;
            $out[] = [
                'bank_transaction_id' => (int) $r['bank_transaction_id'],
                'statement_id'        => (int) $r['statement_id'],
                'amount'              => (float) $r['amount'],
                'posted_at'           => (string) $r['posted_at'],
                'counterparty'        => $r['counterparty_name'] !== null ? (string) $r['counterparty_name'] : null,
                'currency'            => (string) $r['currency'],
                'journal_entry_id'    => $posted ? (int) $r['journal_entry_id'] : null,
                'posted'              => $posted,
                'posting_note'        => !$posted && $r['posting_note'] !== null ? (string) $r['posting_note'] : null,
                'original_amount'     => $r['original_amount'] !== null ? abs((float) $r['original_amount']) : null,
                'original_currency'   => $r['original_currency'] !== null ? (string) $r['original_currency'] : null,
            ];
        }
        return $out;
    }

    /**
     * Hotovostní úhrady přijaté faktury — pokladní doklady (PPD/VPD) navázané na
     * fakturu (purchase_invoice_id) a POSTED přes journal_entry_id (migrace 1019).
     * Proklik z detailu na zaúčtování úhrady (deník) a na příslušnou pokladnu.
     *
     * @return list<array{cash_document_id:int, doc_number:?string, amount:float,
     *                     date:string, register_id:int, register_name:?string,
     *                     journal_entry_id:int, currency:string}>
     */
    private function cashPaymentsFor(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT cd.id AS cash_document_id, cd.doc_number, cd.total_amount AS amount,
                    cd.issue_date, cd.register_id, cd.journal_entry_id,
                    cr.name AS register_name,
                    UPPER(COALESCE(cd.currency_code, 'CZK')) AS currency
               FROM cash_documents cd
               JOIN cash_registers cr ON cr.id = cd.register_id
              WHERE cd.supplier_id = ? AND cd.purchase_invoice_id = ?
                AND cd.status = 'posted' AND cd.journal_entry_id IS NOT NULL
              ORDER BY cd.issue_date, cd.id"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'cash_document_id' => (int) $r['cash_document_id'],
                'doc_number'       => $r['doc_number'] !== null ? (string) $r['doc_number'] : null,
                'amount'           => (float) $r['amount'],
                'date'             => (string) $r['issue_date'],
                'register_id'      => (int) $r['register_id'],
                'register_name'    => $r['register_name'] !== null ? (string) $r['register_name'] : null,
                'journal_entry_id' => (int) $r['journal_entry_id'],
                'currency'         => (string) $r['currency'],
            ];
        }
        return $out;
    }

    /**
     * Úhrady zápočtem proti účtu (invoice_settlements, migrace 1126) — proklik z detailu
     * na příslušný účetní zápis. Jen POTVRZENÉ zápočty; zrušené (status='cancelled') mají
     * protizápis a doklad se vrátil do nezaplaceného stavu, takže se jako úhrada nepočítají.
     *
     * @return list<array{settlement_id:int, amount:float, date:string, account_code:string,
     *                     account_name:string, note:?string, journal_entry_id:?int}>
     */
    private function settlementPaymentsFor(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.amount, s.settled_on, s.note, s.journal_entry_id,
                    a.account_code, a.name AS account_name
               FROM invoice_settlements s
               JOIN chart_of_accounts a ON a.id = s.account_id
              WHERE s.supplier_id = ? AND s.doc_type = 'purchase_invoice' AND s.doc_id = ?
                AND s.status = 'confirmed'
              ORDER BY s.settled_on, s.id"
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'settlement_id'    => (int) $r['id'],
                'amount'           => (float) $r['amount'],
                'date'             => (string) $r['settled_on'],
                'account_code'     => (string) $r['account_code'],
                'account_name'     => (string) $r['account_name'],
                'note'             => $r['note'] !== null ? (string) $r['note'] : null,
                'journal_entry_id' => $r['journal_entry_id'] !== null ? (int) $r['journal_entry_id'] : null,
            ];
        }
        return $out;
    }

    /**
     * Stručné shrnutí přijaté faktury (pro propojení/odkazy v detailu). NULL pokud
     * neexistuje nebo nepatří tenantovi.
     *
     * @return array{id:int, varsymbol:?string, vendor_invoice_number:?string,
     *               document_kind:?string, status:string, issue_date:?string,
     *               total_with_vat:float, currency:string}|null
     */
    private function briefFor(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                    pi.status, pi.issue_date, pi.total_with_vat, cur.code AS currency
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($r === false) return null;
        return [
            'id'                    => (int) $r['id'],
            'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
            'document_kind'         => $r['document_kind'] !== null ? (string) $r['document_kind'] : null,
            'status'                => (string) $r['status'],
            'issue_date'            => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat'        => (float) $r['total_with_vat'],
            'currency'              => (string) $r['currency'],
        ];
    }

    /** Finální faktura, která vyúčtovává tuto zálohu (reverzní pohled), i jako jednu z víc záloh. */
    private function settledByFor(int $advanceId, int $supplierId): ?array
    {
        $finalId = (new PurchaseAdvanceLinks($this->db))->finalIds($supplierId, $advanceId)[0] ?? null;
        return $finalId !== null ? $this->briefFor($finalId, $supplierId) : null;
    }

    /**
     * Dobropisy, které opravují tuto přijatou fakturu (reverzní pohled k parent_purchase_invoice_id,
     * migrace 1096). Může jich být víc — částečné dobropisy k téže faktuře.
     *
     * @return list<array<string,mixed>>
     */
    private function correctedByFor(int $invoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM purchase_invoices
              WHERE parent_purchase_invoice_id = ? AND supplier_id = ?
                AND document_kind = 'credit_note'
              ORDER BY issue_date, id"
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $brief = $this->briefFor((int) $cid, $supplierId);
            if ($brief !== null) {
                $out[] = $brief;
            }
        }
        return $out;
    }

    /**
     * Items dané přijaté faktury, seřazené.
     *
     * @return list<array<string,mixed>>
     */
    public function itemsForSupplier(int $purchaseInvoiceId, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        return $stmt->fetchColumn() === false ? null : $this->itemsFor($purchaseInvoiceId);
    }

    public function itemsFor(int $purchaseInvoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
             'SELECT pii.id, pii.purchase_invoice_id, pii.description, pii.item_kind, pii.quantity, pii.duration_minutes, pii.unit,
                    pii.unit_price_without_vat, pii.vat_rate_id, pii.vat_rate_snapshot,
                    pii.total_without_vat, pii.total_vat, pii.total_with_vat,
                    pii.order_index, pii.vat_classification_code, pii.is_fixed_asset,
                    pii.expense_kind, pii.expense_account_code, pii.counter_account_code, pii.posting_rule_key,
                    pii.accrual_from, pii.accrual_to,
                    pii.stock_item_id, pii.stock_direct_consumption, si.sku AS stock_sku, si.name AS stock_name,
                    pii.seller_item_code, pii.item_ean,
                    pii.intrastat_cn8_code, pii.intrastat_country_of_origin, pii.advance_purchase_invoice_id,
                    pii.purchase_order_line_id,
                    vr.code AS vat_code, vr.label_cs AS vat_label_cs, vr.label_en AS vat_label_en,
                    sa.id AS small_asset_id, sa.name AS small_asset_name, sa.status AS small_asset_status
               FROM purchase_invoice_items pii
               JOIN vat_rates vr ON vr.id = pii.vat_rate_id
               LEFT JOIN stock_items si ON si.id = pii.stock_item_id
               -- Detail položky má místo pro jednu kartu, i když jich z řádku vzniklo víc.
               LEFT JOIN small_assets sa ON sa.id = (
                   SELECT linked.id FROM small_assets linked
                    WHERE linked.purchase_invoice_item_id = pii.id ORDER BY linked.id LIMIT 1
               )
              WHERE pii.purchase_invoice_id = ?
              ORDER BY pii.order_index, pii.id'
        );
        $stmt->execute([$purchaseInvoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $r) => $this->castItem($r), $rows);
    }

    /**
     * Provenience klasifikace nákladu za CELÝ doklad — podle čeho se zaúčtoval druh
     * výdaje a účet (migrace 1751).
     *
     * Agreguje se na hlavičku, protože sekce Zaúčtování je pohled na doklad, ne na
     * řádek. Rozlišují se tři stavy, aby UI nemuselo hádat:
     *   - `source = 'rule'` + `rule_id` → rozhodlo JEDNO firemní pravidlo,
     *   - `source` = jiný zdroj (katalog / klíčová slova / práh / AI) → pravidlo nebylo,
     *   - `source = 'mixed'` → řádky se rozhodly různě; jedno pravidlo se tvrdit nedá.
     * `classified_items = 0` znamená ruční volbu účetní (nebo doklad z doby před 1751).
     *
     * `rule_exists = false` je legitimní stav: pravidlo se od zaúčtování smazalo a
     * stopa má přežít (proto se sloupec drží bez FK). UI to musí říct, ne mlčet.
     *
     * @return array{source:?string, rule_id:?int, rule_name:?string, rule_exists:bool,
     *               rule_is_active:?bool, classified_items:int, total_items:int}
     */
    public function expenseClassificationProvenance(int $supplierId, int $purchaseInvoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COUNT(*) AS total_items,
                    COUNT(pii.expense_classification_source) AS classified_items,
                    COUNT(DISTINCT pii.expense_classification_source) AS source_count,
                    MIN(pii.expense_classification_source) AS source,
                    COUNT(DISTINCT pii.expense_rule_id) AS rule_count,
                    MIN(pii.expense_rule_id) AS rule_id
               FROM purchase_invoice_items pii
               JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
              WHERE pii.purchase_invoice_id = ? AND pi.supplier_id = ? AND ' . InvoiceItemKind::sqlAmountLine('pii')
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $out = [
            'source'           => null,
            'rule_id'          => null,
            'rule_name'        => null,
            'rule_exists'      => false,
            'rule_is_active'   => null,
            'classified_items' => (int) ($row['classified_items'] ?? 0),
            'total_items'      => (int) ($row['total_items'] ?? 0),
        ];
        if ($out['classified_items'] === 0) {
            return $out;
        }

        $out['source'] = (int) $row['source_count'] === 1 ? (string) $row['source'] : 'mixed';

        // Pravidlo se hlásí jen tehdy, když je JEDNO a rozhodlo o všech klasifikovaných
        // řádcích. Dvě pravidla na dokladu (nebo pravidlo + katalog) žádné jediné
        // „účtovalo se podle" nemají a tvrdit ho by byla lež v UI.
        if ((int) $row['rule_count'] !== 1 || $row['rule_id'] === null) {
            return $out;
        }
        $ruleId = (int) $row['rule_id'];
        $ruled = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM purchase_invoice_items
              WHERE purchase_invoice_id = ? AND expense_classification_source IS NOT NULL
                AND (expense_rule_id IS NULL OR expense_rule_id <> ?)'
        );
        $ruled->execute([$purchaseInvoiceId, $ruleId]);
        if ((int) $ruled->fetchColumn() > 0) {
            return $out;
        }

        $out['rule_id'] = $ruleId;
        $rule = $this->db->pdo()->prepare(
            'SELECT name, is_active FROM expense_classification_rules WHERE id = ? AND supplier_id = ?'
        );
        $rule->execute([$ruleId, $supplierId]);
        $found = $rule->fetch(PDO::FETCH_ASSOC);
        if ($found !== false) {
            $out['rule_exists'] = true;
            $out['rule_name'] = (string) $found['name'];
            $out['rule_is_active'] = (bool) $found['is_active'];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function vatAllocationsFor(int $purchaseInvoiceId, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, purchase_invoice_id, description, usage_type, vat_rate,
                    base_amount, vat_amount, total_amount, vat_deduction,
                    vat_deduction_percent, tax_treatment, account_code,
                    vat_classification_code, order_index
               FROM purchase_invoice_vat_allocations
              WHERE purchase_invoice_id = ? AND supplier_id = ?
              ORDER BY order_index, id'
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        return array_map(static function (array $row): array {
            foreach (['id', 'purchase_invoice_id', 'order_index'] as $field) {
                $row[$field] = (int) $row[$field];
            }
            foreach (['vat_rate', 'base_amount', 'vat_amount', 'total_amount', 'vat_deduction_percent'] as $field) {
                $row[$field] = (float) $row[$field];
            }
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param list<array<string,mixed>> $allocations
     */
    public function replaceVatAllocations(int $purchaseInvoiceId, int $supplierId, array $allocations): void
    {
        $pdo = $this->db->pdo();
        $invoice = $pdo->prepare(
            'SELECT pi.total_without_vat, pi.total_vat, pi.reverse_charge, s.accounting_mode
               FROM purchase_invoices pi
               JOIN supplier s ON s.id = pi.supplier_id
              WHERE pi.id = ? AND pi.supplier_id = ?'
        );
        $invoice->execute([$purchaseInvoiceId, $supplierId]);
        $totals = $invoice->fetch(PDO::FETCH_ASSOC);
        if ($totals === false) {
            throw new \InvalidArgumentException('Přijatá faktura neexistuje.');
        }
        $needsAccount = ($totals['accounting_mode'] ?? '') === 'double_entry';

        if ($allocations === []) {
            $pdo->prepare(
                'DELETE FROM purchase_invoice_vat_allocations
                  WHERE purchase_invoice_id = ? AND supplier_id = ?'
            )->execute([$purchaseInvoiceId, $supplierId]);
            $pdo->prepare('UPDATE purchase_invoices SET updated_at = CURRENT_TIMESTAMP WHERE id = ? AND supplier_id = ?')
                ->execute([$purchaseInvoiceId, $supplierId]);
            return;
        }
        if ((bool) $totals['reverse_charge']) {
            throw new \InvalidArgumentException('Účetní alokace zatím nelze použít u reverse charge dokladu.');
        }

        $allowedUsage = ['business', 'personal', 'mixed', 'non_deductible'];
        $allowedDeduction = ['full', 'none', 'proportional', 'reduced'];
        $allowedTax = ['deductible', 'non_deductible', 'not_expense'];
        $sumBase = 0.0;
        $sumVat = 0.0;
        $expectedStmt = $pdo->prepare(
            'SELECT vat_rate_snapshot, SUM(total_without_vat) AS base_amount,
                    SUM(total_vat) AS vat_amount
               FROM purchase_invoice_items
              WHERE purchase_invoice_id = ? AND ' . InvoiceItemKind::sqlAmountLine() . '
              GROUP BY vat_rate_snapshot'
        );
        $expectedStmt->execute([$purchaseInvoiceId]);
        $expectedByRate = [];
        foreach ($expectedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $expectedByRate[number_format((float) $row['vat_rate_snapshot'], 2, '.', '')] = [
                'base' => (float) $row['base_amount'], 'vat' => (float) $row['vat_amount'],
            ];
        }
        $allocatedByRate = [];
        foreach ($allocations as $allocation) {
            $description = trim((string) ($allocation['description'] ?? ''));
            $usage = (string) ($allocation['usage_type'] ?? 'business');
            $deduction = (string) ($allocation['vat_deduction'] ?? 'full');
            $taxTreatment = (string) ($allocation['tax_treatment'] ?? 'deductible');
            $accountCode = trim((string) ($allocation['account_code'] ?? ''));
            $base = round((float) ($allocation['base_amount'] ?? 0), 2);
            $vat = round((float) ($allocation['vat_amount'] ?? 0), 2);
            $total = round((float) ($allocation['total_amount'] ?? ($base + $vat)), 2);
            $percent = max(0.0, min(100.0, (float) ($allocation['vat_deduction_percent'] ?? 100)));
            $rateKey = number_format((float) ($allocation['vat_rate'] ?? 0), 2, '.', '');

            if ($description === '' || ($needsAccount && $accountCode === '')) {
                throw new \InvalidArgumentException('Každá účetní alokace musí mít popis a účet.');
            }
            if (!in_array($usage, $allowedUsage, true)
                || !in_array($deduction, $allowedDeduction, true)
                || !in_array($taxTreatment, $allowedTax, true)
            ) {
                throw new \InvalidArgumentException('Účetní alokace obsahuje nepodporovaný režim.');
            }
            if ($usage === 'personal' && ($deduction !== 'none' || $taxTreatment !== 'not_expense')) {
                throw new \InvalidArgumentException('Osobní alokace musí být bez nároku na odpočet a nesmí být nákladem firmy.');
            }
            if ($usage === 'mixed' && $deduction !== 'proportional') {
                throw new \InvalidArgumentException('Smíšené využití musí používat poměrný odpočet podle § 75.');
            }
            if (abs(($base + $vat) - $total) > 0.02) {
                throw new \InvalidArgumentException('Základ a DPH účetní alokace neodpovídají její celkové částce.');
            }
            if ($deduction === 'none' && abs($percent) > 0.001) $percent = 0.0;
            if ($deduction === 'full' && abs($percent - 100.0) > 0.001) $percent = 100.0;
            $sumBase += $base;
            $sumVat += $vat;
            $allocatedByRate[$rateKey] ??= ['base' => 0.0, 'vat' => 0.0];
            $allocatedByRate[$rateKey]['base'] += $base;
            $allocatedByRate[$rateKey]['vat'] += $vat;
        }
        if (abs($sumBase - (float) $totals['total_without_vat']) > 0.02
            || abs($sumVat - (float) $totals['total_vat']) > 0.02
        ) {
            throw new \InvalidArgumentException('Součet účetních alokací musí odpovídat rekapitulaci DPH dokladu.');
        }
        foreach ($allocatedByRate as $rate => $allocated) {
            $expected = $expectedByRate[$rate] ?? null;
            if ($expected === null
                || abs($allocated['base'] - $expected['base']) > 0.02
                || abs($allocated['vat'] - $expected['vat']) > 0.02
            ) {
                throw new \InvalidArgumentException('Účetní alokace musí odpovídat rekapitulaci každé sazby DPH.');
            }
        }
        if (count($allocatedByRate) !== count($expectedByRate)) {
            throw new \InvalidArgumentException('Účetní alokace musí pokrýt všechny sazby DPH dokladu.');
        }

        if ($needsAccount) {
            $accounts = $pdo->prepare(
                'SELECT account_code FROM chart_of_accounts
                  WHERE supplier_id = ? AND is_active = 1'
            );
            $accounts->execute([$supplierId]);
            $validAccounts = array_fill_keys($accounts->fetchAll(PDO::FETCH_COLUMN), true);
            foreach ($allocations as $allocation) {
                if (!isset($validAccounts[trim((string) ($allocation['account_code'] ?? ''))])) {
                    throw new \InvalidArgumentException('Účetní alokace odkazuje na neaktivní nebo neexistující účet.');
                }
            }
        }

        $pdo->prepare(
            'DELETE FROM purchase_invoice_vat_allocations
              WHERE purchase_invoice_id = ? AND supplier_id = ?'
        )->execute([$purchaseInvoiceId, $supplierId]);

        $stmt = $pdo->prepare(
            'INSERT INTO purchase_invoice_vat_allocations
                (supplier_id, purchase_invoice_id, description, usage_type, vat_rate,
                 base_amount, vat_amount, total_amount, vat_deduction,
                 vat_deduction_percent, tax_treatment, account_code,
                 vat_classification_code, order_index)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach (array_values($allocations) as $index => $allocation) {
            $deduction = (string) ($allocation['vat_deduction'] ?? 'full');
            $percent = max(0.0, min(100.0, (float) ($allocation['vat_deduction_percent'] ?? 100)));
            if ($deduction === 'none') $percent = 0.0;
            if ($deduction === 'full') $percent = 100.0;
            $base = round((float) ($allocation['base_amount'] ?? 0), 2);
            $vat = round((float) ($allocation['vat_amount'] ?? 0), 2);
            $stmt->execute([
                $supplierId, $purchaseInvoiceId, trim((string) $allocation['description']),
                (string) ($allocation['usage_type'] ?? 'business'),
                round((float) ($allocation['vat_rate'] ?? 0), 2),
                $base, $vat, round((float) ($allocation['total_amount'] ?? ($base + $vat)), 2),
                $deduction, $percent,
                (string) ($allocation['tax_treatment'] ?? 'deductible'),
                $needsAccount ? trim((string) ($allocation['account_code'] ?? '')) : null,
                ($allocation['vat_classification_code'] ?? null) ?: null,
                (int) ($allocation['order_index'] ?? $index),
            ]);
        }
        $pdo->prepare('UPDATE purchase_invoices SET updated_at = CURRENT_TIMESTAMP WHERE id = ? AND supplier_id = ?')
            ->execute([$purchaseInvoiceId, $supplierId]);
    }

    /**
     * Id přijatých faktur, které vybírá filtr seznamu ({@see listWhere()}), pro hromadné
     * akce: nejvýš `$limit` id a celkový počet. Bez firmy nevybere nic.
     *
     * @param array<string,mixed> $filters
     * @return array{total:int, ids:list<int>}
     */
    public function listIds(array $filters, int $limit, ?DocumentViewerContext $documentViewer = null): array
    {
        if ((int) ($filters['supplier_id'] ?? 0) <= 0) {
            return ['total' => 0, 'ids' => []];
        }
        [$whereSql, $params] = $this->listWhere($filters, $documentViewer);
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, COUNT(*) OVER() AS total FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id
               JOIN currencies cur ON cur.id = pi.currency_id
          LEFT JOIN countries co ON co.id = c.country_id
          LEFT JOIN expense_categories ec ON ec.id = pi.expense_category_id AND ec.supplier_id = pi.supplier_id
          LEFT JOIN projects prj ON prj.id = pi.project_id
              WHERE $whereSql
              ORDER BY pi.id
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
     * Seznam přijatých faktur tenantu, seskupený po měsících podle **issue_date**
     * (datum vystavení faktury dodavatelem).
     *
     * Pozn.: NEpoužíváme DUZP (tax_date) protože dodavatel může vystavit fakturu
     * v jiném měsíci než je DUZP — typicky DUZP konec měsíce, vystavení následující
     * měsíc. Z účetního hlediska user fakturu uplatní v měsíci, kdy ji obdrží/byla
     * vystavena dodavatelem, ne v měsíci DUZP. DPH přiznání má vlastní logic dle
     * tax_date — viz DphPriznaniBuilder.
     *
     * Output: ['data' => [{month, count, totals_per_currency, invoices: [...]}], 'meta' => ...]
     *
     * Filtry:
     *   supplier_id (povinné — tenant scope)
     *   q, status, document_kind, vendor_id, year, month, date_from, date_to, currency, unpaid_only, overdue,
     *   has_visual_document, has_structured_source (0|1; vynechání = bez omezení),
     *   unpaid_as_of (YYYY-MM-DD — neuhrazeno K DATU X, ne dnešní status; stejný zdroj
     *   pravdy o úhradě jako SaldoRepository::fetchOpenPurchases, viz komentář u filtru)
     */
    public function listGroupedByMonth(array $filters = [], int $page = 1, int $perPage = 0, ?DocumentViewerContext $documentViewer = null): array
    {
        if ((int) ($filters['supplier_id'] ?? 0) === 0) {
            return ['data' => [], 'meta' => ['total' => 0]];
        }

        [$whereSql, $params] = $this->listWhere($filters, $documentViewer);

        return $this->listGroupedRows($whereSql, $params, $filters, $page, $perPage);
    }

    /**
     * WHERE seznamu přijatých faktur nad aliasy `pi` (purchase_invoices), `c` (clients)
     * a `cur` (currencies). Sdílí ho seznam i kniha přijatých faktur, aby export vybral
     * totéž co obrazovka. Bez firmy nevybere nic.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string, 1:list<mixed>}
     */
    public function listWhere(array $filters, ?DocumentViewerContext $documentViewer = null): array
    {
        $supplierId = (int) ($filters['supplier_id'] ?? 0);
        if ($supplierId <= 0) {
            return ['1=0', []];
        }

        $where = ['pi.supplier_id = ?'];
        $params = [$supplierId];

        // Přítomnost podkladu, nikoli kontrola obsahu či fyzického souboru.
        // NULL viewer znamená bez přístupu k DMS; samotné companyOnly nestačí.
        if (isset($filters['has_visual_document'])) {
            $visual = "((pi.pdf_path IS NOT NULL AND pi.pdf_path <> '')
                OR (pi.source_path IS NOT NULL AND pi.source_path <> '' AND pi.source_format IS NOT NULL AND pi.source_format = 'pdf'))";
            if ($documentViewer !== null) {
                [$visibility, $visibilityParams] = DocumentVisibility::clause($documentViewer, 'd');
                $visual = "({$visual} OR EXISTS (
                    SELECT 1 FROM document_links dl
                    JOIN documents d ON d.supplier_id = dl.supplier_id AND d.id = dl.document_id
                    WHERE dl.supplier_id = ? AND dl.supplier_id = pi.supplier_id
                      AND dl.entity_type = 'purchase_invoice' AND dl.entity_id = pi.id
                      AND d.deleted_at IS NULL
                      AND (d.mime_type = 'application/pdf' OR d.mime_type LIKE 'image/%')
                      {$visibility}
                ))";
                array_push($params, $supplierId, ...$visibilityParams);
            }
            $where[] = (string) $filters['has_visual_document'] === '1' ? $visual : "NOT {$visual}";
        }
        if (isset($filters['has_structured_source'])) {
            // PDF ve source slotu ani libovolné XML v Dokumentech nejsou strukturovaný zdroj importu.
            $structured = "(pi.source_path IS NOT NULL AND pi.source_path <> ''
                AND pi.source_format IS NOT NULL
                AND pi.source_format IN ('isdoc', 'isdocx', 'pohoda_xml', 'idoklad_json', 'fakturoid_json'))";
            $where[] = (string) $filters['has_structured_source'] === '1' ? $structured : "NOT {$structured}";
        }

        // Hodnota dimenze na hlavičce, položce nebo v rozpadu (DimensionFilter::documentSql).
        if (($filters['dimension'] ?? null) instanceof DimensionFilter) {
            [$dimensionSql, $dimensionParams] = $filters['dimension']->documentSql('pi', 'purchase_invoice', $supplierId);
            $where[] = $dimensionSql;
            array_push($params, ...$dimensionParams);
        }
        if (!empty($filters['status'])) {
            $statuses = is_array($filters['status']) ? $filters['status'] : [$filters['status']];
            $place = implode(',', array_fill(0, count($statuses), '?'));
            $where[] = "pi.status IN ($place)";
            foreach ($statuses as $s) $params[] = (string) $s;
        }
        if (!empty($filters['document_kind'])) {
            $kinds = is_array($filters['document_kind']) ? $filters['document_kind'] : [$filters['document_kind']];
            $place = implode(',', array_fill(0, count($kinds), '?'));
            $where[] = "pi.document_kind IN ($place)";
            foreach ($kinds as $k) $params[] = (string) $k;
        }
        if (!empty($filters['vendor_id'])) {
            $where[] = 'pi.vendor_id = ?';
            $params[] = (int) $filters['vendor_id'];
        }
        // Zakázka (issue #29). `none` = doklady bez zakázky — jinak by nešlo dohledat,
        // co do ekonomiky akcí ještě nikdo nezařadil.
        if (!empty($filters['project_id'])) {
            if ((string) $filters['project_id'] === 'none') {
                $where[] = 'pi.project_id IS NULL';
            } else {
                $where[] = 'pi.project_id = ?';
                $params[] = (int) $filters['project_id'];
            }
        }
        if (!empty($filters['year'])) {
            // Sargovatelný půlotevřený rozsah místo YEAR(...) — využije idx_pi_supplier_issue.
            $y = (int) $filters['year'];
            $where[] = 'pi.issue_date >= ? AND pi.issue_date < ?';
            $params[] = sprintf('%04d-01-01', $y);
            $params[] = sprintf('%04d-01-01', $y + 1);
        }
        if (!empty($filters['month'])) {
            // MONTH() napříč roky nelze převést na souvislý rozsah — ponecháno.
            $where[] = 'MONTH(pi.issue_date) = ?';
            $params[] = (int) $filters['month'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'pi.issue_date >= ?';
            $params[] = (string) $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'pi.issue_date <= ?';
            $params[] = (string) $filters['date_to'];
        }
        if (!empty($filters['currency'])) {
            $where[] = 'cur.code = ?';
            $params[] = strtoupper((string) $filters['currency']);
        }
        if (!empty($filters['unpaid_only'])) {
            $where[] = "pi.status IN ('received','booked')";
            $where[] = PayablePredicate::outstandingBalanceCondition('pi');
        }
        if (!empty($filters['overdue'])) {
            $operator = $this->overduePolicy->comparisonOperator();
            $where[] = "pi.status IN ('received','booked') AND pi.due_date {$operator} CURDATE()";
            $where[] = PayablePredicate::outstandingBalanceCondition('pi');
        }
        // Neuhrazené K DATU X (task #4) — historický protějšek `unpaid_only`/`overdue`
        // výše. Přijaté faktury NEMAJÍ obdobu `invoice_payments` — zdroj pravdy o úhradě
        // je proto STEJNÝ jako v SaldoRepository::fetchOpenPurchases (audit 2026-07, H2/H3):
        // plná úhrada K asOf je autoritativní jen přes `status='paid' AND paid_at <= asOf`
        // (kryje bankovní, hotovostní i ruční úhradu — paid_at nastaví i CashDocumentService::
        // applySideEffects). Jinak best-effort ze Σ payment_matches s bank_transactions.
        // posted_at <= asOf (jen bankovní párování — KNOWN GAP H3 u cizoměnové ČÁSTEČNÉ
        // úhrady, shodně se saldokontem, ať si sestavy neodporují).
        if (!empty($filters['unpaid_as_of'])) {
            $asOf = (string) $filters['unpaid_as_of'];
            // Vystavená do X — koncept ještě není závazek.
            $where[] = 'pi.issue_date <= ?';
            $params[] = $asOf;
            $where[] = "pi.status <> 'draft'";
            // Storno platí, jen když k X už proběhlo (H4b, shodně se SaldoRepository).
            $where[] = "(pi.status <> 'cancelled' OR pi.cancelled_at IS NULL OR DATE(pi.cancelled_at) > ?)";
            $params[] = $asOf;
            // DDKP (§ 28 ZDPH) nikdy nezakládá závazek na 321 — jeho amount_to_pay je
            // GENERATED sloupec s plným brutto už zaplacené zálohy (viz PayablePredicate
            // + PayablePredicateCoverageTest B-13); bez vyloučení by tu vyšel jako fantomový
            // dluh v plné výši zálohy.
            $where[] = PayablePredicate::advanceVatDocumentCondition('pi');
            // NOT (plně uhrazeno k asOf podle autoritativního stavu) AND (zbývá k úhradě
            // podle bankovního párování k asOf) > tolerance.
            $where[] = "NOT (pi.status = 'paid' AND pi.paid_at IS NOT NULL AND DATE(pi.paid_at) <= ?)";
            $params[] = $asOf;
            // Částka párování převedená do měny dokladu — týž převod jako saldo
            // (PurchaseSettledExpr::bankAmountSql, dřív KNOWN GAP H3). Nedoplatek na dokladu
            // ve stavu `paid` tenhle filtr nehledá: je to seznam podle stavu k datu, zbytek
            // takového dokladu ukazuje sloupec „Zbývá uhradit" a saldokonto.
            $where[] = "(pi.amount_to_pay - COALESCE((SELECT SUM("
                . \MyInvoice\Support\Sql\PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'ubs', 'pi', 'udc')
                . ") FROM payment_matches pm"
                . " JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id"
                . " JOIN bank_statements ubs ON ubs.id = bt.statement_id"
                . " JOIN currencies udc ON udc.id = pi.currency_id"
                . " WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id"
                . " AND bt.posted_at <= ?), 0)) > 0.005";
            $params[] = $asOf;
        }
        // „Bez párování úhrady" — doklad NEMÁ žádnou zaúčtovanou úhradu: ani bankovní
        // match (payment_matches), ani hotovostní pokladní doklad (cash_documents POSTED).
        // Odhalí ručně/legacy uhrazené faktury (status='paid' bez zaúčtované úhrady) —
        // závazek 321 pak zůstává v deníku otevřený. Vylučuje cancelled (irelevantní) a
        // doklady kryté zálohou / na 0 Kč (amount_to_pay <= 0) — ty jsou vypořádané
        // zálohovým dokladem (advance_paid_amount), nemají a nemají mít bankovní/pokladní
        // párování, takže nejde o chybu (např. finální faktura na 0 Kč k uhrazené záloze).
        if (!empty($filters['unmatched'])) {
            // Pokladní VPD / ruční úhrada často není navázaná strukturálně
            // (cash_documents.purchase_invoice_id = NULL, purpose='other') — vazba je jen
            // v popisu zápisu („Úhrada PF <číslo>"). Takový doklad ale závazek v deníku
            // uzavírá (zápis MD 321). Vyloučíme proto i faktury, které mají POSTED zápis
            // s řádkem MD 321* a popisem odkazujícím na číslo dodavatelské faktury — tím
            // odpadnou faktury reálně uhrazené pokladnou/ručně, i bez strukturálního párování.
            $where[] = "pi.status IN ('paid','received','booked')
                AND pi.amount_to_pay > 0
                AND NOT EXISTS (SELECT 1 FROM payment_matches pm
                                 WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id)
                AND NOT EXISTS (SELECT 1 FROM cash_documents cd
                                 WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id
                                   AND cd.status = 'posted')
                AND NOT EXISTS (SELECT 1 FROM journal_entries je
                                  JOIN journal_entry_lines jl ON jl.entry_id = je.id
                                  JOIN chart_of_accounts ja ON ja.id = jl.account_id
                                 WHERE je.supplier_id = pi.supplier_id AND je.posted_at IS NOT NULL
                                   AND je.reversed_by IS NULL AND jl.side = 'debit'
                                   AND ja.account_code LIKE '321%'
                                   AND pi.vendor_invoice_number <> ''
                                   AND je.description LIKE CONCAT('%', pi.vendor_invoice_number, '%'))
                AND NOT EXISTS (SELECT 1 FROM purchase_invoices cn
                                 WHERE cn.supplier_id = pi.supplier_id
                                   AND cn.document_kind = 'credit_note'
                                   AND cn.parent_purchase_invoice_id = pi.id)";
        }
        if (!empty($filters['needs_review'])) {
            $where[] = "pi.extraction_warning IS NOT NULL";
        }
        // Schvalování manažerem střediska (F6, migrace 1959).
        if (in_array($filters['approval_status'] ?? null, ['blocked', 'returned', 'awaiting', 'declined'], true)) {
            $where[] = self::FLOW_STATE . ' = ?';
            $params[] = match ($filters['approval_status']) {
                'awaiting' => 'pending', 'declined' => 'rejected', default => $filters['approval_status'],
            };
        } elseif (in_array($filters['approval_status'] ?? null, ['none', 'pending', 'approved', 'rejected'], true)) {
            $where[] = 'pi.approval_status = ?';
            $params[] = (string) $filters['approval_status'];
        }
        // „Uhrazeno s rozdílem" — doklad je `paid`, ale evidované úhrady ho nepokrývají
        // (typicky ručně spárovaná nižší platba z doby, kdy párování uzavíralo doklad bez
        // ohledu na částku). Zbytek se dá vyrovnat z detailu dokladu.
        if (!empty($filters['paid_shortfall'])) {
            $where[] = PurchaseSettledExpr::paidShortfallCondition('pi', 'cur.code');
        }
        if (!empty($filters['import_batch_id'])) {
            $where[] = 'pi.import_batch_id = ?';
            $params[] = (string) $filters['import_batch_id'];
        }
        // „Předané k úhradě" — odvozená dimenze (příznak payment_ordered_at), NE status.
        // '1' = předané, '0' = nepředané. Status zůstává received/booked/paid (ortogonální).
        if (isset($filters['payment_ordered']) && $filters['payment_ordered'] !== null && $filters['payment_ordered'] !== '') {
            $where[] = ((string) $filters['payment_ordered'] === '1')
                ? 'pi.payment_ordered_at IS NOT NULL'
                : 'pi.payment_ordered_at IS NULL';
        }
        // Zaúčtováno / nezaúčtováno (podvojné účetnictví) — '1' = zaúčtováno (booked_at IS NOT NULL),
        // '0' = nezaúčtováno (IS NULL). V daňové evidenci je booked_at vždy NULL (FE filtr gatuje na
        // double_entry). Pozor: ortogonální ke starému stavu `status='booked'` — zaúčtovanost řeší booked_at.
        // Zálohové faktury se neúčtují (účtuje se až inkaso zálohy a vyúčtování) — engine je vylučuje
        // shodně v PostingService::post(), DocumentBackfill, PendingBackfillCounter i ClosingRepository,
        // takže fronta „k zaúčtování" je nesmí nabízet, jinak slibuje akci, která skončí 422.
        if (isset($filters['booked']) && $filters['booked'] !== null && $filters['booked'] !== '') {
            if ((string) $filters['booked'] === '1') {
                $where[] = 'pi.booked_at IS NOT NULL';
            } else {
                $where[] = "pi.booked_at IS NULL AND COALESCE(pi.document_kind, 'invoice') <> 'advance'";
            }
        }
        if (!empty($filters['q'])) {
            // Escape % a _ wildcards aby uživatelský input nedělal slow-query / unexpected match
            $q = addcslashes((string) $filters['q'], '%_\\');
            // Hledá i v TEXTU POLOŽEK dokladu (EXISTS, ne JOIN — JOIN by doklad znásobil na
            // počet položek). Uživatel typicky hledá „monitor", „Lenovo" apod. napříč doklady.
            $where[] = '(pi.varsymbol LIKE ? OR pi.vendor_invoice_number LIKE ? OR c.company_name LIKE ?'
                . ' OR EXISTS (SELECT 1 FROM purchase_invoice_items pii WHERE pii.purchase_invoice_id = pi.id'
                . ' AND pii.description LIKE ?))';
            $params[] = $q . '%';
            $params[] = $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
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

    private const FLOW_STATE = "CASE WHEN pi.approval_status IN ('pending','rejected') THEN
        COALESCE((SELECT CASE WHEN wr.status IN ('blocked','returned') THEN wr.status ELSE NULL END
            FROM purchase_approval_workflow_runs wr WHERE wr.supplier_id = pi.supplier_id AND wr.purchase_invoice_id = pi.id
            ORDER BY wr.round DESC LIMIT 1), pi.approval_status) ELSE pi.approval_status END";

    /**
     * @param list<mixed> $params
     * @param array<string,mixed> $filters
     */
    private function listGroupedRows(string $whereSql, array $params, array $filters, int $page, int $perPage): array
    {
        // DIČ uvedené na dokladu (snapshot), jinak z karty dodavatele: stejný výraz jako KH.
        $vendorDicSql = \MyInvoice\Service\Report\VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'c');
        $sortColumns = [
            'number' => 'pi.varsymbol', 'vendor' => 'c.company_name', 'vendor_ic' => 'c.ic',
            'vendor_dic' => '(' . $vendorDicSql . ')',
            'vendor_number' => 'pi.vendor_invoice_number', 'kind' => 'pi.document_kind',
            'issue_date' => 'pi.issue_date',
            'tax_date' => 'COALESCE(pi.tax_date, pi.issue_date)', 'due_date' => 'pi.due_date',
            'amount' => 'pi.total_with_vat', 'status' => 'pi.status',
            'payment_vs' => 'pi.payment_variable_symbol', 'payment_method' => 'pi.payment_method',
            'paid_at' => 'pi.paid_at', 'booked_at' => 'pi.booked_at',
            'exchange_rate' => 'pi.exchange_rate', 'vat_deduction' => 'pi.vat_deduction',
            'expense_category' => 'ec.label', 'base' => 'pi.total_without_vat',
            'vat' => 'pi.total_vat', 'balance' => 'pi.amount_to_pay',
            'paid_amount' => '(' . PurchaseSettledExpr::paidAmount('pi') . ')',
            'remaining_amount' => '(' . PurchaseSettledExpr::remainingAmount('pi') . ')',
            'project' => 'prj.name', 'received_at' => 'pi.received_at',
            'payment_ordered_at' => 'pi.payment_ordered_at',
            'vat_breakdown' => 'pi.total_vat',
            'country' => 'co.iso2',
            'note' => "CONCAT_WS(' ', NULLIF(pi.note_above_items, ''), NULLIF(pi.note_below_items, ''))",
            'journal_notes' => "(SELECT n.body FROM journal_entries je JOIN journal_entry_notes n ON n.entry_id = je.id AND n.supplier_id = je.supplier_id WHERE je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice' AND je.source_id = pi.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL AND n.deleted_at IS NULL ORDER BY n.pinned DESC, n.created_at DESC, n.id DESC LIMIT 1)",
            'debit_accounts' => "(SELECT ca.account_code FROM journal_entries je JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.side = 'debit' JOIN chart_of_accounts ca ON ca.id = jel.account_id WHERE je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice' AND je.source_id = pi.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL ORDER BY CASE WHEN ca.account_code REGEXP '^[56]' THEN 0 WHEN ca.account_code LIKE '343%' THEN 2 ELSE 1 END, ca.account_code LIMIT 1)",
            'credit_accounts' => "(SELECT ca.account_code FROM journal_entries je JOIN journal_entry_lines jel ON jel.entry_id = je.id AND jel.side = 'credit' JOIN chart_of_accounts ca ON ca.id = jel.account_id WHERE je.supplier_id = pi.supplier_id AND je.source_type = 'purchase_invoice' AND je.source_id = pi.id AND je.posted_at IS NOT NULL AND je.reversed_by IS NULL ORDER BY CASE WHEN ca.account_code REGEXP '^[56]' THEN 0 WHEN ca.account_code LIKE '343%' THEN 2 ELSE 1 END, ca.account_code LIMIT 1)",
            'locked' => 'pi.booked_at',
        ];
        $sortKey = (string) ($filters['sort_key'] ?? '');
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $groupByMonth = ($filters['group_by_month'] ?? true) !== false;
        $sortSql = isset($sortColumns[$sortKey])
            ? $sortColumns[$sortKey] . ' ' . $sortDir . ', pi.id DESC'
            : 'pi.issue_date DESC, pi.id DESC';
        if ($groupByMonth && isset($sortColumns[$sortKey])) {
            $monthDir = $sortKey === 'tax_date' ? $sortDir : 'DESC';
            $sortSql = "DATE_FORMAT(pi.issue_date, '%Y-%m') {$monthDir}, " . $sortSql;
        }

        $joinByAlias = [
            'c'   => 'JOIN clients c ON c.id = pi.vendor_id',
            'cur' => 'JOIN currencies cur ON cur.id = pi.currency_id',
            'co'  => 'LEFT JOIN countries co ON co.id = c.country_id',
            'ec'  => 'LEFT JOIN expense_categories ec ON ec.id = pi.expense_category_id AND ec.supplier_id = pi.supplier_id',
            'prj' => 'LEFT JOIN projects prj ON prj.id = pi.project_id',
        ];
        $joins = implode("\n", $joinByAlias);

        // Okno počítá a stránkuje jen ID. Saldo a další odvozené sloupce se načtou až pro stránku.
        // Okno projde všechny vyhovující doklady firmy, proto připojí jen tabulky, na které
        // odkazuje filtr nebo řazení. Dodavatel i měna jsou povinné cizí klíče, takže vnitřní
        // JOIN počet dokladů nemění. STRAIGHT_JOIN drží doklady firmy jako první tabulku:
        // podle statistik malé tabulky by optimalizátor jinak mohl začít číselníkem všech
        // firem (např. celým indexem `clients`).
        $referenced = $whereSql . ' ' . $sortSql;
        $pageJoins = [];
        foreach ($joinByAlias as $alias => $join) {
            $needed = preg_match('/\b' . $alias . '\./', $referenced) === 1
                || ($alias === 'c' && preg_match('/\bco\./', $referenced) === 1);
            if ($needed) {
                $pageJoins[] = $join;
            }
        }
        $pageJoins = implode("\n", $pageJoins);

        $pageCte = '';
        $selectTotal = '';
        $from = "FROM purchase_invoices pi $joins WHERE $whereSql";
        if ($perPage > 0) {
            $pageCte = "WITH page_ids AS (
                SELECT STRAIGHT_JOIN pi.id, COUNT(*) OVER() AS total_rows
                  FROM purchase_invoices pi $pageJoins
                 WHERE $whereSql
                 ORDER BY $sortSql
                 LIMIT ? OFFSET ?
            )";
            $selectTotal = ', page_ids.total_rows';
            $from = "FROM page_ids JOIN purchase_invoices pi ON pi.id = page_ids.id $joins";
        }

        $sql = "$pageCte SELECT STRAIGHT_JOIN pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                       pi.payment_variable_symbol, pi.payment_method,
                       pi.vendor_id, pi.supplier_id,
                       pi.issue_date, pi.tax_date, pi.due_date, pi.received_at,
                       pi.currency_id, cur.code AS currency, cur.symbol AS currency_symbol, cur.decimals AS currency_decimals,
                       pi.exchange_rate, pi.exchange_rate_date,
                       pi.total_without_vat, pi.total_vat, pi.total_with_vat,
                       pi.note_above_items, pi.note_below_items, co.iso2 AS country,
                       pi.advance_paid_amount, pi.amount_to_pay,
                       (" . PurchaseSettledExpr::paidAmount('pi') . ") AS paid_amount,
                       (" . PurchaseSettledExpr::remainingAmount('pi') . ") AS remaining_amount,
                       " . PurchaseSettledExpr::paidShortfallCondition('pi', 'cur.code') . " AS paid_shortfall,
                       " . PurchaseSettledExpr::overpaidCondition('pi', 'cur.code') . " AS overpaid,
                       pi.payment_ordered_at,
                       pi.payment_registry_check, pi.payment_account_number, pi.payment_bank_code, pi.payment_iban,
                       pi.status, pi.booked_at, pi.paid_at, pi.cancelled_at, pi.approval_status,
                       " . self::FLOW_STATE . " AS approval_workflow_status,
                       pi.extraction_warning, pi.vat_deduction, pi.vat_deduction_percent, pi.tax_deductible,
                       pi.reverse_charge, pi.prices_include_vat,
                       ec.label AS expense_category_label, ec.code AS expense_category_code,
                       pi.project_id, prj.name AS project_name,
                       c.company_name AS vendor_company_name, c.ic AS vendor_ic, ($vendorDicSql) AS vendor_dic,
                       DATE_FORMAT(pi.issue_date, '%Y-%m') AS month_bucket,
                       -- §DM: doklad obsahuje drobný majetek → ikonka v seznamu. Stačí, že
                       -- ho nese JEDNA položka (faktura běžně míchá majetek se službou),
                       -- proto EXISTS, ne JOIN — ten by doklad znásobil na počet položek.
                       EXISTS (SELECT 1 FROM purchase_invoice_items pii
                               WHERE pii.purchase_invoice_id = pi.id
                                 AND pii.expense_kind = 'small_asset') AS has_small_asset
                       {$selectTotal}
                  $from
                 ORDER BY $sortSql";

        $stmt = $this->db->pdo()->prepare($sql);
        $idx = 1;
        foreach ($params as $v) $stmt->bindValue($idx++, $v);
        if ($perPage > 0) {
            $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
            $stmt->bindValue($idx++, max(0, ($page - 1) * $perPage), PDO::PARAM_INT);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // total_rows extrahujeme z prvního řádku (window function vrací stejnou hodnotu
        // v každém řádku). Pokud výsledek je prázdný a používáme pagination, total=0.
        $total = null;
        if ($perPage > 0) {
            $total = !empty($rows) ? (int) $rows[0]['total_rows'] : 0;
        }

        $grouped = [];
        $pageIds = [];
        foreach ($rows as $row) {
            unset($row['total_rows']); // metadata, nepatří do invoice payloadu
            $row = $this->castInvoice($row);
            $row['payment_registry_check'] = $this->currentRegistryCheck($row);
            unset($row['payment_account_number'], $row['payment_bank_code'], $row['payment_iban']);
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

        // Počet a součty hlavičky měsíce za CELÝ měsíc z databáze, ne z načtené
        // stránky (#392); stejný postup jako u vystavených faktur.
        if ($grouped !== []) {
            $scope = null;
            if ($perPage > 0) {
                $scope = $groupByMonth
                    ? ['months' => array_keys($grouped)]
                    : ['ids' => $pageIds];
            }
            $summaries = $this->monthSummaries($whereSql, $params, $groupByMonth, $scope, (int) ($filters['supplier_id'] ?? 0) ?: null);
            foreach ($grouped as $month => &$g) {
                $g['count'] = $summaries[$month]['count'] ?? count($g['invoices']);
                $g['totals_per_currency'] = $summaries[$month]['totals_per_currency'] ?? [];
            }
            unset($g);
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
            $insights = DocumentListInsights::read($this->db->pdo(), $documentQuery, "purchase_invoices pi $joins", $whereSql, $params, (int) ($filters['supplier_id'] ?? 0));
            if ($insights !== []) $result['insights'] = $insights;
        }
        return $result;
    }

    /**
     * Počet dokladů a součty po měnách pro hlavičky měsíců seznamu přijatých faktur,
     * nad stejným WHERE jako seznam ({@see listWhere()}). Agreguje databáze, takže
     * hlavička ukazuje celý měsíc bez ohledu na načtené řádky (#392).
     *
     * Měsíční součet = reálný náklad. Vyřadit: draft/cancelled a spárovanou/zaplacenou
     * zálohu (advance), náklad nese finální faktura, jinak 2× započteno. Nespárovaná
     * nezaplacená záloha se počítá (očekávaný náklad). Řádek se v seznamu i tak zobrazí
     * (analogicky proforma u vystavených faktur).
     *
     * ZÁMĚRNĚ OPAČNĚ NEŽ CRM — nesjednocovat: tohle je ÚČETNÍ pohled (zaplacená
     * záloha sedí na 314, náklad nezakládá), zatímco CrmAggregationService
     * a PurchaseSummaryAction jsou informativní predikce, kde zaplacená
     * a nespárovaná záloha do nákladů patří. Rozhodnutí, ne chyba —
     * viz private/checks/NALEZY.md, N-019. Hlídá AdvanceCostPredicateParityTest.
     *
     * DDKP (§ 28 ZDPH) není náklad NIKDY — účtuje jen odpočet DPH ze zálohy (343/314),
     * náklad vzniká až u vyúčtovací faktury. Bez toho hlavička měsíce nesedí
     * s dlaždicí Náklady ani s costs_by_month o celé brutto DDKP.
     *
     * @param list<mixed> $params
     * @param array{months?: list<string>, ids?: list<int>}|null $scope omezení na měsíce
     *        (YYYY-MM) nebo ID dokladů stránky; null = celý výběr
     * @return array<string, array{count:int, totals_per_currency: list<array<string,mixed>>}>
     */
    public function monthSummaries(string $whereSql, array $params, bool $groupByMonth, ?array $scope = null, ?int $supplierId = null): array
    {
        if (isset($scope['months'])) {
            $months = array_values(array_filter(
                $scope['months'],
                static fn (string $m): bool => preg_match('/^\d{4}-\d{2}$/', $m) === 1,
            ));
            if ($months !== []) {
                sort($months);
                $last = new \DateTimeImmutable(end($months) . '-01');
                $whereSql .= ' AND pi.issue_date >= ? AND pi.issue_date < ?';
                $params[] = $months[0] . '-01';
                $params[] = $last->modify('+1 month')->format('Y-m-d');
            }
        } elseif (isset($scope['ids'])) {
            if ($scope['ids'] === []) {
                return [];
            }
            $whereSql .= ' AND pi.id IN (' . implode(',', array_fill(0, count($scope['ids']), '?')) . ')';
            array_push($params, ...$scope['ids']);
        }

        $bucket = $groupByMonth ? "DATE_FORMAT(pi.issue_date, '%Y-%m')" : "''";
        $excludedAdvance = "(pi.document_kind = 'advance' AND (pi.status = 'paid' OR " . AdvanceSettledSql::purchase('pi') . '))';
        $cost = "pi.status NOT IN ('draft', 'cancelled') AND pi.document_kind <> 'tax_document' AND NOT $excludedAdvance";
        // Odpočet zálohy z DDKP na konečné faktuře nákladem není ({@see PurchaseCostSql}).
        $sum = static fn (string $expr): string => "ROUND(COALESCE(SUM(CASE WHEN $cost THEN $expr END), 0), 2)";

        // Agregace čte všechny doklady měsíce: protistranu připojí jen filtr, který na ni
        // odkazuje, a kódy měn se dohledají až pro výsledné skupiny. JOIN na každý doklad
        // by jinak znásobil čtení klíčů celého měsíce. STRAIGHT_JOIN začíná doklady firmy
        // stejně jako okno seznamu.
        $vendorJoin = (preg_match('/\bc\./', $whereSql) === 1 ? ' JOIN clients c ON c.id = pi.vendor_id' : '')
            . (preg_match('/\bcur\./', $whereSql) === 1 ? ' JOIN currencies cur ON cur.id = pi.currency_id' : '');
        $stmt = $this->db->pdo()->prepare(
            "SELECT STRAIGHT_JOIN $bucket AS month_bucket, pi.currency_id, COUNT(*) AS cnt,
                    SUM(CASE WHEN $cost THEN 1 ELSE 0 END) AS cost_rows,
                    " . $sum(PurchaseCostSql::net('pi')) . " AS without_vat,
                    " . $sum(PurchaseCostSql::vat('pi')) . " AS vat,
                    " . $sum(PurchaseCostSql::gross('pi')) . " AS with_vat
               FROM purchase_invoices pi" . PurchaseCostSql::deductionJoinFor($this->db->pdo(), 'pi', $supplierId) . $vendorJoin . "
              WHERE $whereSql
              GROUP BY month_bucket, pi.currency_id"
        );
        $stmt->execute($params);
        $rows = \MyInvoice\Support\MonthSummaryCurrencies::attach($this->db->pdo(), $stmt->fetchAll(PDO::FETCH_ASSOC));

        $out = [];
        foreach ($rows as $r) {
            $month = (string) $r['month_bucket'];
            $out[$month] ??= ['count' => 0, 'totals_per_currency' => []];
            $out[$month]['count'] += (int) $r['cnt'];
            // Měna jen z dokladů mimo náklad (koncept, storno, spárovaná záloha) se
            // v hlavičce neukazuje, stejně jako dřív při sčítání řádků.
            if ((int) $r['cost_rows'] === 0) {
                continue;
            }
            $out[$month]['totals_per_currency'][] = [
                'currency'    => (string) $r['currency'],
                'without_vat' => (float) $r['without_vat'],
                'vat'         => (float) $r['vat'],
                'with_vat'    => (float) $r['with_vat'],
            ];
        }
        return $out;
    }

    /**
     * Dávka knihy přijatých faktur: WHERE seznamu ({@see listWhere()}) jen pro doklady
     * s číslem (koncept bez čísla do knihy nepatří), seřazená podle čísla dokladu. Stránkuje se klíčem (číslo, id), ne OFFSETem,
     * takže celý rok dokladů nikdy neskončí v jednom poli.
     *
     * @param array<string,mixed> $filters
     * @param array{0:string, 1:int}|null $after klíč posledního řádku předchozí dávky
     * @return list<array<string,mixed>>
     */
    public function listBookBatch(array $filters, ?DocumentViewerContext $documentViewer, ?array $after, int $limit): array
    {
        [$whereSql, $params] = $this->listWhere($filters, $documentViewer);
        $whereSql .= " AND pi.varsymbol IS NOT NULL AND pi.varsymbol <> ''";
        if ($after !== null) {
            $whereSql .= ' AND (pi.varsymbol > ? OR (pi.varsymbol = ? AND pi.id > ?))';
            array_push($params, $after[0], $after[0], $after[1]);
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.varsymbol, pi.varsymbol AS number, pi.vendor_invoice_number, pi.payment_variable_symbol,
                    pi.document_kind, pi.status, pi.issue_date, pi.tax_date, pi.due_date,
                    cur.code AS currency, cur.decimals AS currency_decimals,
                    pi.total_with_vat, pi.amount_to_pay,
                    (" . PurchaseSettledExpr::remainingAmount('pi') . ") AS remaining_amount,
                    pi.note_above_items, c.company_name AS partner_name
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE $whereSql
              ORDER BY pi.varsymbol, pi.id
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
            $row['type'] = (string) ($row['document_kind'] ?? 'invoice');
            $row['variable_symbol'] = VariableSymbolNormalizer::forPurchasePayment($row);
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
            "SELECT purchase_invoice_id, description FROM (
                SELECT pii.purchase_invoice_id, pii.description,
                       ROW_NUMBER() OVER (PARTITION BY pii.purchase_invoice_id
                                          ORDER BY ABS(pii.total_with_vat) DESC, pii.order_index, pii.id) AS rn
                  FROM purchase_invoice_items pii
                 WHERE pii.purchase_invoice_id IN ($place) AND TRIM(pii.description) <> ''
             ) ranked WHERE rn = 1"
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['purchase_invoice_id']] = (string) $r['description'];
        }
        return $out;
    }

    /**
     * Vytvoří draft přijaté faktury. Vrací nové id.
     *
     * Pravidla:
     *   - vendor_id MUSÍ patřit do supplier_id (volající kontroluje přes SupplierGuard nad clients)
     *   - varsymbol je volitelný — pokud chybí, vygeneruje se až při přechodu na received
     *   - vendor_snapshot je povinné (uložíme aktuální vendor data jako immutable)
     */
    /**
     * Nárok na odpočet podle plátcovství ODBĚRATELE (firmy) k datu plnění. Neplátce
     * odpočet neuplatní, takže tuzemský doklad bez přenesení daňové povinnosti nese
     * vždy `none`, i když volající poslal výchozí `full` podle dodavatele (issue #246).
     *
     * @param array<string,mixed> $data
     */
    private static function tenantVatDeduction(\PDO $pdo, int $supplierId, array $data, string $vatDeduction): string
    {
        if ($vatDeduction === 'none' || !empty($data['reverse_charge'])) {
            return $vatDeduction;
        }
        $date = (string) (($data['tax_date'] ?? null) ?: ($data['issue_date'] ?? ''));
        if ($date === '') {
            return $vatDeduction;
        }

        return VatStatusService::flagsAt($pdo, $supplierId, $date)['is_vat_payer'] ? $vatDeduction : 'none';
    }

    private function stockVatReduced(array $data, int $supplierId, string $mode, bool $stored = false): int
    {
        $choice = $data['stock_vat_reduced'] ?? $stored;
        if (!in_array($choice, [true, false, 1, 0, '1', '0'], true)) {
            throw new \InvalidArgumentException('Neplatná volba krácení odpočtu.');
        }
        if (!$choice || ($stored && $mode !== 'proportional')) return 0;
        $date = (string) (($data['tax_date'] ?? null) ?: ($data['issue_date'] ?? ''));
        $pdo = $this->db->pdo();
        if ($mode !== 'proportional' || !empty($data['vat_allocations'])
            || !\MyInvoice\Service\Stock\StockAccountingMethod::isA($pdo, $supplierId, $date)
            || (!$stored && !\MyInvoice\Service\Stock\StockAccountingTaxSettings::enabledForDate($pdo, $supplierId, $date))) {
            throw new \InvalidArgumentException('Kombinace § 75 a § 76 vyžaduje poměrný odpočet bez rozpisu a zapnuté daňové posouzení zásob způsobem A.');
        }
        if ((new VatCoefficientRepository($this->db))->resolveProvisionalPercent($supplierId, (int) substr($date, 0, 4)) === null) {
            throw new \InvalidArgumentException('Nejprve nastavte zálohový koeficient pro krácení odpočtu podle § 76.');
        }
        return 1;
    }

    public function createDraft(array $data, int $userId, int $supplierId): int
    {
        $pdo = $this->db->pdo();

        $vendorId = (int) ($data['vendor_id'] ?? 0);
        if ($vendorId === 0) {
            throw new \InvalidArgumentException('vendor_id chybí');
        }

        // Sanity check: vendor existuje a patří tenantovi
        $stmt = $pdo->prepare('SELECT supplier_id, default_expense_category_id, is_vat_payer FROM clients WHERE id = ?');
        $stmt->execute([$vendorId]);
        $vendorRow = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $vendorSupplier = (int) ($vendorRow['supplier_id'] ?? 0);
        if ($vendorSupplier !== $supplierId) {
            throw new \InvalidArgumentException("Vendor #$vendorId nepatří tomuto tenantovi.");
        }

        // Snapshot plátcovství dodavatele k datu plnění (migrace 0133). Volající může poslat
        // explicitní `vendor_is_vat_payer` (editor / import, který stav zná); jinak zmrazíme
        // AKTUÁLNÍ živý příznak klienta. Doklad si pak drží vlastní stav nezávisle na tom,
        // jak se plátcovství dodavatele později změní v registru.
        $vendorIsVatPayer = array_key_exists('vendor_is_vat_payer', $data)
            ? ($data['vendor_is_vat_payer'] === null ? null : ((bool) $data['vendor_is_vat_payer'] ? 1 : 0))
            : (array_key_exists('is_vat_payer', $vendorRow) && $vendorRow['is_vat_payer'] !== null
                ? ((bool) $vendorRow['is_vat_payer'] ? 1 : 0)
                : null);

        // Režim odpočtu neurčil volající (ISDOC, Pohoda XML a další importy) → od neplátce
        // bez nároku. Editor i AI import ho posílají vždy, ty tahle větev nemění.
        $vatDeduction = array_key_exists('vat_deduction', $data)
            ? (in_array($data['vat_deduction'], ['full', 'none', 'proportional', 'reduced'], true) ? (string) $data['vat_deduction'] : 'full')
            : PurchaseInvoiceValidation::defaultVatDeduction($vendorIsVatPayer === null ? null : $vendorIsVatPayer === 1, $data);
        $vatDeduction = self::tenantVatDeduction($pdo, $supplierId, $data, $vatDeduction);

        // Výchozí kategorie nákladu dodavatele — aplikuje se, pokud volající kategorii
        // explicitně neurčil. Platí pro manuální zadání i pro všechny importy
        // (AI, ISDOC/ZIP, iDoklad, Fakturoid, bankovní párování), které jdou tudy.
        // Sjednocuje chování se server-side backfillem v ClientRepository::update().
        $expenseCategoryId = (isset($data['expense_category_id']) && $data['expense_category_id'])
            ? (int) $data['expense_category_id']
            : (($vendorRow['default_expense_category_id'] ?? null) !== null
                ? (int) $vendorRow['default_expense_category_id']
                : null);

        // Vendor invoice number — povinné, validace max 50 znaků
        $vendorInvoiceNumber = trim((string) ($data['vendor_invoice_number'] ?? ''));
        if ($vendorInvoiceNumber === '') {
            throw new \InvalidArgumentException('vendor_invoice_number je povinné');
        }
        if (strlen($vendorInvoiceNumber) > 50) {
            throw new \InvalidArgumentException('vendor_invoice_number má max 50 znaků');
        }

        $documentKind = (string) ($data['document_kind'] ?? 'invoice');
        if (!in_array($documentKind, ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'], true)) {
            $documentKind = 'invoice';
        }

        $manualVarsymbol = trim((string) ($data['varsymbol'] ?? ''));
        if ($manualVarsymbol === '') {
            $manualVarsymbol = null;
        } elseif (strlen($manualVarsymbol) > 20) {
            throw new \InvalidArgumentException('varsymbol má max 20 znaků');
        }

        // Snapshot vendoru — buď z payloadu, nebo načteme z DB
        $vendorSnapshot = $data['vendor_snapshot'] ?? null;
        if (!is_array($vendorSnapshot)) {
            $vendorSnapshot = $this->buildVendorSnapshot($vendorId);
            // České DIČ přečtené z dokladu (vytěžení tuzemského plnění) má přednost před
            // kartou bez českého DIČ: KH vykazuje plnění pod českým DIČ dodavatele.
            $documentDic = isset($data['vendor_document_dic']) ? (string) $data['vendor_document_dic'] : null;
            if ($documentDic !== null) {
                $vendorSnapshot = self::refreshedVendorSnapshot($vendorSnapshot, ['id' => $vendorId, 'dic' => $documentDic]);
            }
        }

        // C6 (§ 73/1/a): 'manual' = účetní vědomě zadala datum přijetí ve formuláři,
        // 'import' = otisk data importu. Rozhoduje o období odpočtu ve VatLedgerService.
        $hasReceivedAt = !IsoDate::isBlank($data['received_at'] ?? null);
        $receivedAt = $hasReceivedAt ? (string) $data['received_at'] : (string) $data['issue_date'];
        $receivedAtSource = $hasReceivedAt && ($data['received_at_source'] ?? null) === 'manual' ? 'manual' : 'import';

        // Forma úhrady (migrace 1128). Pořadí: co poslal volající (editor / AI import)
        // → předvolba dodavatele (`clients.default_payment_method`) → 'bank_transfer'.
        // Předvolba dodavatele se otiskne jako source='vendor', aby ji pozdější ruční
        // volba účetní směla přepsat, ale sama nepřepsala nic silnějšího.
        [$paymentMethod, $paymentMethodSource] = $this->resolvePaymentMethodForCreate($data, $vendorId);

        // Kurz (migrace 1303). Korunový doklad kurz mít nesmí — PostingService i
        // VatLedgerService u CZK počítají s 1.0 natvrdo, takže uložená hodnota nic
        // nemění, jen čeká na agregaci bez pojistky na CZK. Symetrie s
        // ExchangeRateApplier::applyToInvoice() na vydané straně.
        $isCzk = $this->isCzkCurrency($data['currency_id'] ?? null);
        $exchangeRate = (!$isCzk && isset($data['exchange_rate'])) ? (float) $data['exchange_rate'] : null;
        $exchangeRateDate = (!$isCzk && !empty($data['exchange_rate_date'])) ? (string) $data['exchange_rate_date'] : null;
        $exchangeRateSource = ExchangeRateSources::normalize($data['exchange_rate_source'] ?? null);

        // Doklad ze strukturovaného zdroje (ISDOC, Pohoda XML) je úplný — dodavatel,
        // datumy, řádky i rekapitulace DPH přišly ze souboru, není co doplňovat. Volající
        // proto smí říct, že má vzniknout rovnou jako přijatý; koncept zůstává výchozí,
        // protože ruční a AI cesta doklad doplňuje až v editoru. Dál než `received` se
        // odsud nejde: zaúčtování ani úhrada nejsou věc zakládání dokladu.
        $initialStatus = ((string) ($data['status'] ?? 'draft')) === 'received' ? 'received' : 'draft';

        $sql = 'INSERT INTO purchase_invoices
            (supplier_id, vendor_id, vendor_is_vat_payer, varsymbol, vendor_invoice_number, document_kind,
             issue_date, tax_date, delivery_date, due_date, received_at, received_at_source,
             currency_id, exchange_rate, exchange_rate_date, exchange_rate_source,
             reverse_charge, prices_include_vat, language, note_above_items, note_below_items,
             vendor_snapshot, own_snapshot,
             advance_paid_amount,
             payment_currency_id, payment_exchange_rate,
             paid_amount_payment_ccy, paid_amount_invoice_ccy, exchange_diff_base,
             payment_account_number, payment_bank_code, payment_iban, payment_bic,
             payment_variable_symbol, payment_account_source, payment_account_checked_at,
             payment_method, payment_method_source,
             status, vat_classification_code, vat_deduction, vat_deduction_percent, tax_deductible, is_fixed_asset, expense_category_id, created_by,
             vendor_number_seq, stock_vat_reduced)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $supplierId,
            $vendorId,
            $vendorIsVatPayer,
            $manualVarsymbol,
            $vendorInvoiceNumber,
            $documentKind,
            (string) $data['issue_date'],
            empty($data['tax_date']) ? null : (string) $data['tax_date'],
            // Datum dodání (§ 25 vstup) je evidenční — zákonné DUZP zůstává v tax_date.
            empty($data['delivery_date']) ? null : (string) $data['delivery_date'],
            (string) $data['due_date'],
            $receivedAt,
            $receivedAtSource,
            (int) $data['currency_id'],
            $exchangeRate,
            $exchangeRateDate,
            $exchangeRateSource,
            !empty($data['reverse_charge']) ? 1 : 0,
            !empty($data['prices_include_vat']) ? 1 : 0,
            (string) ($data['language'] ?? 'cs'),
            $data['note_above_items'] ?? null,
            $data['note_below_items'] ?? null,
            json_encode($vendorSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            isset($data['own_snapshot']) && is_array($data['own_snapshot'])
                ? json_encode($data['own_snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null,
            (float) ($data['advance_paid_amount'] ?? 0),
            isset($data['payment_currency_id']) && $data['payment_currency_id'] ? (int) $data['payment_currency_id'] : null,
            isset($data['payment_exchange_rate']) ? (float) $data['payment_exchange_rate'] : null,
            isset($data['paid_amount_payment_ccy']) ? (float) $data['paid_amount_payment_ccy'] : null,
            isset($data['paid_amount_invoice_ccy']) ? (float) $data['paid_amount_invoice_ccy'] : null,
            isset($data['exchange_diff_base']) ? (float) $data['exchange_diff_base'] : null,
            ...$this->paymentColumns($data),
            $paymentMethod,
            $paymentMethodSource,
            $initialStatus,
            isset($data['vat_classification_code']) ? (string) $data['vat_classification_code'] : null,
            $vatDeduction,
            max(0.0, min(100.0, (float) ($data['vat_deduction_percent'] ?? 100))),
            (array_key_exists('tax_deductible', $data) && !$data['tax_deductible']) ? 0 : 1,
            !empty($data['is_fixed_asset']) ? 1 : 0,
            $expenseCategoryId,
            $userId,
            max(0, (int) ($data['vendor_number_seq'] ?? 0)),
            $this->stockVatReduced($data, $supplierId, $vatDeduction),
        ]);

        $newId = (int) $pdo->lastInsertId();

        // Vazba dobropisu na opravovanou fakturu (migrace 1096) — INSERT výš je poziční a
        // křehký, proto ji dosadíme samostatným UPDATE jen když ji volající poslal. Tenant/
        // /self/kind validaci řeší Action; tady jen persistujeme int|null.
        if (array_key_exists('parent_purchase_invoice_id', $data)) {
            $parentId = ($data['parent_purchase_invoice_id'] ?? null) ? (int) $data['parent_purchase_invoice_id'] : null;
            if ($parentId !== null) {
                $u = $pdo->prepare('UPDATE purchase_invoices SET parent_purchase_invoice_id = ?
                                     WHERE id = ? AND supplier_id = ?');
                $u->execute([$parentId, $newId, $supplierId]);
            }
        }

        // Zakázka (issue #29) — týmž aditivním způsobem jako vazba dobropisu výš, aby
        // poziční INSERT zůstal beze změny. Tenant vazbu ověřuje Action
        // (TenantReferenceGuard), tady jen persistujeme int|null.
        $projectId = (isset($data['project_id']) && (int) $data['project_id'] > 0)
            ? (int) $data['project_id']
            : null;
        if ($projectId !== null) {
            $pdo->prepare('UPDATE purchase_invoices SET project_id = ?
                            WHERE id = ? AND supplier_id = ?')
                ->execute([$projectId, $newId, $supplierId]);
        }

        // Doklad založený rovnou jako PŘIJATÝ musí dostat naše interní číslo hned tady.
        // Generování varsymbolu jinak visí na přechodu draft→received
        // ({@see \MyInvoice\Action\PurchaseInvoice\TransitionPurchaseInvoiceStatusAction}),
        // který tahle cesta z definice přeskočí — doklad pak v seznamu svítí jako „#id“
        // a nemá číslo, pod kterým by ho účetní našla. Stejná past už jednou vznikla
        // u AI auto-paid (markAlreadyPaid) a řešila se až backfillem; pravidlo proto drží
        // ZAKLÁDÁNÍ dokladu, ne každý volající zvlášť.
        // Řada z číselníku (ověřená akcí přes NumberSeriesSelection) musí být na dokladu
        // dřív, než dostane číslo.
        if (isset($data['number_series_id']) && (int) $data['number_series_id'] > 0
            && $this->db->hasColumn('purchase_invoices', 'number_series_id')) {
            $pdo->prepare('UPDATE purchase_invoices SET number_series_id = ? WHERE id = ? AND supplier_id = ?')
                ->execute([(int) $data['number_series_id'], $newId, $supplierId]);
        }

        if ($initialStatus === 'received' && $manualVarsymbol === null) {
            $this->ensureVarsymbol($newId, $supplierId);
        }

        return $newId;
    }

    /**
     * Forma úhrady pro NOVÝ doklad (migrace 1128).
     *
     * Volající poslal hodnotu → bereme ji i s jeho zdrojem ('manual' z editoru,
     * 'ai' z extrakce). Nic neposlal → zkusíme předvolbu dodavatele
     * (`clients.default_payment_method`, NULL = dodavatel „nemá názor") a otiskneme
     * source='vendor'. Jinak 'bank_transfer'/'default'.
     *
     * @param array<string,mixed> $data
     * @return array{0:string,1:string}
     */
    private function resolvePaymentMethodForCreate(array $data, int $vendorId): array
    {
        if (array_key_exists('payment_method', $data) && PaymentMethods::isValidPurchase($data['payment_method'])) {
            return [
                PaymentMethods::normalize($data['payment_method']),
                PaymentMethods::normalizeSource($data['payment_method_source'] ?? 'manual'),
            ];
        }

        $vendorDefault = $this->vendorDefaultPaymentMethod($vendorId);
        if ($vendorDefault !== null) {
            return [$vendorDefault, 'vendor'];
        }

        return [PaymentMethods::DEFAULT, 'default'];
    }

    /** Uložený zdroj formy úhrady dokladu (default, když řádek/sloupec nejde přečíst). */
    private function currentPaymentMethodSource(int $id, int $supplierId): string
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT payment_method_source FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
            );
            $stmt->execute([$id, $supplierId]);
            $v = $stmt->fetchColumn();
        } catch (\Throwable) {
            return 'default';
        }
        return $v === false ? 'default' : PaymentMethods::normalizeSource($v);
    }

    /**
     * Nastaví formu úhrady s respektem k prioritě zdrojů (manual > ai > vendor > default).
     * Používá ji AI extrakce — nikdy nesmí přebít ruční volbu účetní.
     *
     * @return bool true = zapsáno, false = silnější zdroj hodnotu ubránil
     */
    public function setPaymentMethod(int $id, int $supplierId, string $method, string $source): bool
    {
        if (!PaymentMethods::isValidPurchase($method)) {
            return false;
        }
        $source = PaymentMethods::normalizeSource($source);
        if (!PaymentMethods::canOverride($this->currentPaymentMethodSource($id, $supplierId), $source)) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET payment_method = ?, payment_method_source = ?
              WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([PaymentMethods::normalize($method), $source, $id, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Volba „uhradit hotově z této pokladny" (migrace 1327). Samostatný setter, ne
     * další sloupec v pozičním INSERT/UPDATE výš — zápis je nezávislý na zbytku
     * dokladu a vlastnictví pokladny váže volající (TenantReferenceGuard).
     * NULL = volba zrušena; {@see \MyInvoice\Service\Accounting\Cash\CashSettlementService}
     * na to reaguje smazáním dřív založeného pokladního dokladu.
     */
    public function setCashRegisterId(int $id, int $supplierId, ?int $registerId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET cash_register_id = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$registerId !== null && $registerId > 0 ? $registerId : null, $id, $supplierId]);
    }

    /**
     * Vyúčtování s přeplatkem (`advance_overpayment`): odpočty záloh smí převýšit částku
     * faktury ({@see \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction::assertPartialWithinInvoice()}).
     * Smysl má jen u konečné faktury; u jiného druhu dokladu se uloží vždy 0.
     */
    public function setAdvanceOverpayment(int $id, int $supplierId, bool $overpayment): void
    {
        $this->db->pdo()->prepare(
            "UPDATE purchase_invoices SET advance_overpayment = CASE WHEN document_kind = 'invoice' THEN ? ELSE 0 END
              WHERE id = ? AND supplier_id = ?"
        )->execute([$overpayment ? 1 : 0, $id, $supplierId]);
    }

    /** Předvolená forma úhrady dodavatele; null = neurčeno (nebo sloupec ještě není). */
    private function vendorDefaultPaymentMethod(int $vendorId): ?string
    {
        if ($vendorId <= 0) {
            return null;
        }
        try {
            $stmt = $this->db->pdo()->prepare('SELECT default_payment_method FROM clients WHERE id = ?');
            $stmt->execute([$vendorId]);
            $v = $stmt->fetchColumn();
        } catch (\Throwable) {
            // Sloupec chybí (starší DB bez migrace 1128) → chovej se jako „bez předvolby".
            return null;
        }
        return $v === false ? null : PaymentMethods::normalizeNullable($v);
    }

    /**
     * Z payloadu (`$data['payment']`) vytáhne 7 sloupců platebního účtu v pořadí
     * shodném s INSERT/UPDATE: account_number, bank_code, iban, bic, variable_symbol,
     * source, checked_at.
     *
     * `source` + `checked_at` se nastaví jen když je účet skutečně použitelný
     * (CZ účet+kód nebo IBAN), případně když volající vynutí `payment['checked']=true`
     * (lazy AI re-extrakce proběhla bez výsledku → gate proti opakování). Jinak
     * zůstávají NULL, aby lazy doplnění mohlo později proběhnout.
     *
     * @param array<string,mixed> $data
     * @return array{0:?string,1:?string,2:?string,3:?string,4:?string,5:?string,6:?string}
     */
    private function paymentColumns(array $data): array
    {
        $p = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $account = self::nullableString($p['account_number'] ?? null);
        $bank    = self::nullableString($p['bank_code'] ?? null);
        $iban    = self::nullableString($p['iban'] ?? null);
        $bic     = self::nullableString($p['bic'] ?? null);
        $vs      = self::nullableString($p['variable_symbol'] ?? null);

        $hasAccount = ($account !== null && $bank !== null) || $iban !== null;
        $allowed = ['isdoc', 'ai', 'ai_reextract', 'qr_image', 'manual'];
        $source = ($hasAccount && in_array($p['source'] ?? '', $allowed, true))
            ? (string) $p['source']
            : null;
        $checkedAt = ($hasAccount || !empty($p['checked'])) ? date('Y-m-d H:i:s') : null;

        return [$account, $bank, $iban, $bic, $vs, $source, $checkedAt];
    }

    private static function nullableString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    /**
     * Aktualizuje platební účet dodavatele (pro „Zaplatit pomocí QR"). Funguje
     * v jakémkoli stavu (účet chceme editovat i u received/booked). Použito
     * dedikovaným endpointem (ruční editace, source='manual') i lazy doplněním
     * z ISDOC/AI při otevření QR modalu.
     *
     * @param array<string,mixed> $payment account_number/bank_code/iban/bic/variable_symbol/source/checked
     */
    public function updatePaymentAccount(int $id, array $payment, int $supplierId): void
    {
        [$account, $bank, $iban, $bic, $vs, $source, $checkedAt] = $this->paymentColumns(['payment' => $payment]);
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET
                 payment_account_number = ?, payment_bank_code = ?, payment_iban = ?, payment_bic = ?,
                 payment_variable_symbol = ?, payment_account_source = ?, payment_account_checked_at = ?
               WHERE id = ? AND supplier_id = ?'
        )->execute([$account, $bank, $iban, $bic, $vs, $source, $checkedAt, $id, $supplierId]);
        $this->refreshPaymentRegistryCheck($id, $supplierId);
    }

    /** Lazy extrakce účtu proběhla bez výsledku — zapíše jen otisk, údaje účtu nechá být. */
    public function markPaymentAccountChecked(int $id, int $supplierId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET payment_account_checked_at = NOW() WHERE id = ? AND supplier_id = ?'
        )->execute([$id, $supplierId]);
    }

    public function refreshPaymentRegistryCheck(int $id, int $supplierId): void
    {
        $dicExpr = \MyInvoice\Service\Report\VatLedgerService::purchaseCounterpartyDicExpr($this->db, 'pi', 'c');
        $query = $this->db->pdo()->prepare(
            "SELECT pi.vendor_id, ($dicExpr) AS vendor_dic,
                    pi.payment_account_number, pi.payment_bank_code, pi.payment_iban
               FROM purchase_invoices pi JOIN clients c ON c.id = pi.vendor_id AND c.supplier_id = pi.supplier_id
              WHERE pi.supplier_id = ? AND pi.id = ?"
        );
        $query->execute([$supplierId, $id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $this->vatRegistry::dicDigits($row['vendor_dic']) === null) {
            return;
        }

        $payee = $this->vatRegistry::invoicePayee($row);
        $check = $this->vatRegistry->check($row['vendor_dic'], $payee);
        if ($check['checked_at'] === null) {
            return;
        }

        $snapshot = [
            'vendor_id' => (int) $row['vendor_id'],
            'dic' => $check['dic'],
            'payee' => $payee,
            'status' => $check['account_verified'],
            'checked_at' => $check['checked_at'],
        ];
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET payment_registry_check = ?
              WHERE supplier_id = ? AND id = ? AND vendor_id = ?
                AND payment_account_number <=> ? AND payment_bank_code <=> ? AND payment_iban <=> ?'
        )->execute([json_encode($snapshot, JSON_THROW_ON_ERROR), $supplierId, $id, $row['vendor_id'], ...array_values($payee)]);
    }

    private function currentRegistryCheck(array $invoice): ?array
    {
        $snapshot = json_decode((string) ($invoice['payment_registry_check'] ?? ''), true);
        if (!is_array($snapshot) || (int) $invoice['vendor_id'] !== $snapshot['vendor_id']
            || $this->vatRegistry::dicDigits($invoice['vendor_dic'] ?? null) !== $this->vatRegistry::dicDigits($snapshot['dic'])
            || $this->vatRegistry::invoicePayee($invoice) !== $snapshot['payee']) {
            return null;
        }

        return ['status' => $snapshot['status'], 'checked_at' => $snapshot['checked_at']];
    }

    /**
     * Nezaplacené přijaté faktury vhodné do platebního příkazu (status received/booked
     * a zbývá k úhradě). Vrací platební údaje příjemce + DIČ dodavatele (pro CRPDPH
     * ověření). Volitelný filtr měny (= měna účtu plátce).
     *
     * @param int|null $limit Bez LIMIT/OFFSET, když null (zpětně kompatibilní default).
     * @param bool $includeNonTransfer Zahrnout i faktury hrazené jinak než převodem
     *                                 (inkaso apod.) — viz {@see paymentCandidatesWhere}.
     * @return list<array<string,mixed>>
     */
    public function listPaymentCandidates(int $supplierId, ?string $currency = null, ?int $limit = null, int $offset = 0, bool $includeNonTransfer = false): array
    {
        [$where, $params] = $this->paymentCandidatesWhere($supplierId, $currency, $includeNonTransfer);
        $sql = "SELECT pi.id, pi.vendor_invoice_number, pi.varsymbol, pi.document_kind,
                       pi.vendor_id, pi.issue_date, pi.due_date,
                       pi.total_with_vat,
                       GREATEST(" . PayablePredicate::remainingExpression('pi') . ", 0) AS amount_to_pay,
                       pi.rounding,
                       (pi.pdf_path IS NOT NULL AND pi.pdf_path <> '') AS has_pdf,
                       pi.payment_account_number, pi.payment_bank_code, pi.payment_iban, pi.payment_bic,
                       pi.payment_variable_symbol, pi.payment_constant_symbol,
                       pi.payment_method, pi.payment_method_source,
                       pi.payment_account_source, pi.payment_account_checked_at, pi.payment_ordered_at,
                       cur.code AS currency, cur.symbol AS currency_symbol,
                       c.company_name AS vendor_company_name, c.dic AS vendor_dic, c.ic AS vendor_ic,
                       -- Zápis, jehož zdrojem je tenhle doklad — otevírá náhled dokladu
                       -- bez odskoku ze stránky. Poddotaz, ne JOIN: k dokladu může být
                       -- víc zápisů (oprava, doúčtování) a JOIN by řádek zduplikoval.
                       (SELECT je.id FROM journal_entries je
                         WHERE je.supplier_id = pi.supplier_id
                           AND je.source_type = 'purchase_invoice'
                           AND je.source_id = pi.id
                           AND je.posted_at IS NOT NULL
                         ORDER BY je.id ASC LIMIT 1) AS journal_entry_id
                  FROM purchase_invoices pi
                  JOIN clients c     ON c.id   = pi.vendor_id
                  JOIN currencies cur ON cur.id = pi.currency_id
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY pi.due_date ASC, pi.id ASC";
        // LIMIT/OFFSET inlinujeme jako validované inty (vzor StockItemRepository::list) —
        // native prepared statements neumí LIMIT/OFFSET s parametrem typu string.
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['id']             = (int) $r['id'];
            $r['vendor_id']      = (int) $r['vendor_id'];
            $r['total_with_vat'] = (float) $r['total_with_vat'];
            $r['amount_to_pay']  = (float) $r['amount_to_pay'];
            $r['rounding']       = (float) ($r['rounding'] ?? 0);
            $r['has_pdf']        = (bool) $r['has_pdf'];
            $r['journal_entry_id'] = $r['journal_entry_id'] !== null ? (int) $r['journal_entry_id'] : null;
        }
        return $rows;
    }

    /** COUNT(*) se STEJNÝM WHERE jako {@see listPaymentCandidates} (bez LIMIT), pro paginaci. */
    public function countPaymentCandidates(int $supplierId, ?string $currency = null, bool $includeNonTransfer = false): int
    {
        [$where, $params] = $this->paymentCandidatesWhere($supplierId, $currency, $includeNonTransfer);
        $sql = "SELECT COUNT(*)
                  FROM purchase_invoices pi
                  JOIN clients c     ON c.id   = pi.vendor_id
                  JOIN currencies cur ON cur.id = pi.currency_id
                 WHERE " . implode(' AND ', $where);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Sdílený WHERE pro {@see listPaymentCandidates} i {@see countPaymentCandidates} —
     * drž obojí v syncu, jinak se rozejde stránkování s totálem.
     *
     * `payment_method = 'bank_transfer'` je OPT-OUT filtr, ne natvrdo: inkaso (SIPO),
     * karta, dobírka ani zápočet se převodem neplatí a v příkazu k úhradě by vedly na
     * DVOJÍ platbu. Ale protože hodnota může být nastavená CHYBNĚ (AI, předvolba
     * dodavatele), musí jít filtr vypnout — jinak by taková faktura z obrazovky zmizela
     * BEZE STOPY a nikdo by ji nikdy nezaplatil. Proto `$includeNonTransfer`.
     *
     * Daňový doklad k poskytnuté záloze (DDKP, § 28 ZDPH) NENÍ platební cíl a filtr je
     * u něj NEPODMÍNĚNÝ — peníze odešly už na zálohovou fakturu, DDKP jen dokládá nárok
     * na odpočet DPH (343/314). Jeho `amount_to_pay` je přitom generated sloupec
     * `total_with_vat − advance_paid_amount`, takže nese PLNÉ BRUTTO už zaplacené zálohy;
     * bez tohoto filtru by DDKP ve stavu `received`/`booked` spadl do příkazu k úhradě
     * a dodavateli by odešla druhá platba. Stejné pravidlo drží StatementMatcher:630/768/823
     * (párování) a BankPostingService:702 (protiúčet); vydanou větev kryje strukturálně
     * InvoicePaymentService::PAYABLE_TYPES.
     *
     * @return array{0:list<string>,1:list<mixed>}
     */
    private function paymentCandidatesWhere(int $supplierId, ?string $currency, bool $includeNonTransfer = false): array
    {
        $where = [
            "pi.supplier_id = ?",
            "pi.status IN ('received','booked')",
            \MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard::allowedSql(),
            PayablePredicate::outstandingBalanceCondition('pi'),
            "pi.document_kind <> 'tax_document'",
        ];
        $params = [$supplierId];
        if (!$includeNonTransfer) {
            $where[] = "pi.payment_method = 'bank_transfer'";
        }
        if ($currency !== null && $currency !== '') {
            $where[] = 'cur.code = ?';
            $params[] = strtoupper($currency);
        }
        return [$where, $params];
    }

    /**
     * Označí faktury jako zařazené do (vyexportovaného) platebního příkazu.
     * Status NEpřeklápí — to je samostatné rozhodnutí (mark_paid přes setStatus).
     *
     * @param list<int> $ids
     */
    public function markPaymentOrdered(array $ids, int $supplierId): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "UPDATE purchase_invoices SET payment_ordered_at = NOW()
              WHERE supplier_id = ? AND id IN ($place)"
        );
        $stmt->execute(array_merge([$supplierId], $ids));
    }

    /**
     * Update draft přijaté faktury. Volající má ověřit, že je `status='draft'`.
     */
    /**
     * @param bool $requireUnbooked Optimistický zámek (Epic F6, L1): UPDATE podmíněný
     *                              `booked_at IS NULL`. Vrací false, když doklad mezitím
     *                              někdo zaúčtoval (řádek existuje, ale booked_at je set).
     */
    public function updateDraft(int $id, array $data, int $supplierId, bool $requireUnbooked = false): bool
    {
        $guard = new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db);
        return $guard->transaction(function () use ($guard, $id, $data, $supplierId, $requireUnbooked): bool {
            if (array_key_exists('document_kind', $data) || array_key_exists('parent_purchase_invoice_id', $data)) {
                $guard->lockPeriods($supplierId);
                $blocker = $this->postedCreditClassificationBlocker($id, $supplierId, $data);
                if ($blocker !== null) throw new \InvalidArgumentException($blocker);
            }
            return $this->updateDraftLocked($id, $data, $supplierId, $requireUnbooked);
        });
    }

    private function updateDraftLocked(int $id, array $data, int $supplierId, bool $requireUnbooked): bool
    {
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

        $kindStmt = $this->db->pdo()->prepare(
            'SELECT document_kind, status, vendor_id, vendor_snapshot, stock_vat_reduced FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $kindStmt->execute([$id, $supplierId]);
        $currentRow = $kindStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $currentKind = (string) ($currentRow['document_kind'] ?? '');

        // Snapshot dodavatele: koncept nese údaje karty (editor nemá vlastní pole DIČ dokladu),
        // takže se při uložení obnoví z karty. Změna dodavatele ho obnoví vždy, i u přijatého
        // dokladu: snapshot cizího kontaktu by doklad nepopisoval.
        $vendorSnapshotSet = '';
        $vendorSnapshotParam = null;
        $newVendorId = (int) ($data['vendor_id'] ?? 0);
        if ($newVendorId > 0 && $currentRow !== []
            && (($currentRow['status'] ?? '') === 'draft' || $newVendorId !== (int) $currentRow['vendor_id'])) {
            $current = is_string($currentRow['vendor_snapshot'] ?? null)
                ? json_decode((string) $currentRow['vendor_snapshot'], true) : null;
            $vendorSnapshotParam = json_encode(
                self::refreshedVendorSnapshot($this->buildVendorSnapshot($newVendorId), is_array($current) ? $current : null),
                JSON_UNESCAPED_UNICODE,
            );
            $vendorSnapshotSet = ', vendor_snapshot = ?';
        }

        // Druh dokladu píšeme JEN když ho volající poslal — stejně jako kurz, formu úhrady
        // nebo vazbu dobropisu níž. Bez téhle podmínky by částečný PUT (samotné DUZP,
        // poznámka) překlopil zálohu/účtenku/dobropis na 'invoice' jen proto, že klíč
        // v těle nebyl.
        if (array_key_exists('document_kind', $data)) {
            $documentKind = (string) ($data['document_kind'] ?? 'invoice');
            if (!in_array($documentKind, ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'], true)) {
                $documentKind = 'invoice';
            }
        } else {
            $documentKind = $currentKind !== '' ? $currentKind : 'invoice';
        }

        // Odchod z DDKP (daňový doklad k poskytnuté záloze, § 28 ZDPH) je destruktivní jen
        // tehdy, když na dokladu VISÍ VAZBA: patří k zálohové faktuře, nebo přes něj někdo
        // vyúčtoval konečnou fakturu. Pak by překlopením vznikl fantomový závazek v plné
        // výši už zaplacené zálohy, duplicitní náklad i duplicitní odpočet.
        // Samostatný DDKP bez vazeb žádnou takovou stopu nemá — a přesně tak vypadá doklad,
        // který AI klasifikovala špatně (obyčejná faktura s nadpisem „Daňový doklad"). Ten
        // musí jít opravit; dřív se změna druhu tiše zahodila a v editoru se pořád vracel
        // starý typ. Blokujeme proto jen vázaný DDKP, a hlasitě
        // ({@see taxDocumentKindChangeBlocker()} — týž SSOT používá i updateDocumentKind()).
        if ($currentKind === 'tax_document' && $documentKind !== 'tax_document') {
            $blocker = $this->taxDocumentKindChangeBlocker($id, $supplierId);
            if ($blocker !== null) {
                throw new \InvalidArgumentException($blocker);
            }
        }

        $vendorInvoiceNumber = trim((string) ($data['vendor_invoice_number'] ?? ''));
        if ($vendorInvoiceNumber === '') {
            throw new \InvalidArgumentException('vendor_invoice_number je povinné');
        }
        if (strlen($vendorInvoiceNumber) > 50) {
            throw new \InvalidArgumentException('vendor_invoice_number má max 50 znaků');
        }

        // Snapshot plátcovství dodavatele (migrace 0133) přepisujeme jen když ho volající
        // explicitně poslal (editor faktury / import, který stav zná). Ostatní update cesty
        // ho neposílají → zmrazený stav dokladu zůstává nedotčený (klíč pro historické doklady).
        $hasVendorVatPayer = array_key_exists('vendor_is_vat_payer', $data);
        $vendorIsVatPayer = null;
        if ($hasVendorVatPayer) {
            $vendorIsVatPayer = $data['vendor_is_vat_payer'] === null
                ? null
                : ((bool) $data['vendor_is_vat_payer'] ? 1 : 0);
        }

        // Platební účet pro QR platbu měníme jen když ho volající explicitně poslal
        // (editor faktury). Ostatní update cesty `payment` neposílají → účet zůstává.
        $hasPayment = array_key_exists('payment', $data);
        $paymentSet = '';
        $paymentParams = [];
        if ($hasPayment) {
            $paymentParams = $this->paymentColumns($data);
            $paymentSet = ', payment_account_number = ?, payment_bank_code = ?, payment_iban = ?, payment_bic = ?,'
                . ' payment_variable_symbol = ?, payment_account_source = ?, payment_account_checked_at = ?';
        }

        // C6 (§ 73/1/a): zdroj data přijetí přepisujeme jen když ho volající poslal —
        // jinak by manuální update bez received_at otisk 'manual' degradoval zpět na 'import'.
        $receivedAt = IsoDate::isBlank($data['received_at'] ?? null) ? null : (string) $data['received_at'];
        $hasReceivedAtSource = $receivedAt !== null && array_key_exists('received_at_source', $data);
        $receivedAtSourceParam = null;
        $receivedAtSourceSet = '';
        if ($hasReceivedAtSource) {
            $receivedAtSourceParam = ($data['received_at_source'] === 'manual') ? 'manual' : 'import';
            $receivedAtSourceSet = ', received_at_source = ?';
        }

        // Vazba dobropisu na opravovanou fakturu (migrace 1096). Přepisujeme jen když ji
        // volající explicitně poslal (editor dokladu) — ostatní update cesty ji neposílají
        // → uložená vazba zůstává nedotčená. Tenant/self/kind validaci dělá Action.
        // Zakázka (issue #29): píšeme JEN když ji volající skutečně poslal. Bezpodmínečný
        // zápis by ji každému volajícímu, který pole vynechá (bankovní párování, AI import,
        // status transition), tiše vynuloval — a s ní by z výsledovky zmizel náklad akce.
        $hasProject = array_key_exists('project_id', $data);
        $projectParam = null;
        $projectSet = '';
        if ($hasProject) {
            $projectParam = ($data['project_id'] ?? null) && (int) $data['project_id'] > 0
                ? (int) $data['project_id']
                : null;
            $projectSet = ', project_id = ?';
        }

        $hasParent = array_key_exists('parent_purchase_invoice_id', $data);
        $parentParam = null;
        $parentSet = '';
        if ($hasParent) {
            $parentParam = ($data['parent_purchase_invoice_id'] ?? null) ? (int) $data['parent_purchase_invoice_id'] : null;
            $parentSet = ', parent_purchase_invoice_id = ?';
        }

        // Forma úhrady (migrace 1128) — píšeme jen když ji volající poslal A jeho zdroj
        // smí přepsat ten uložený (manual > ai > vendor > default). Bez téhle brány by
        // AI re-extrakce nebo změna předvolby dodavatele tiše přebila to, co účetní
        // ručně nastavila. Ostatní update cesty pole neposílají → zůstává nedotčené.
        $hasPaymentMethod = array_key_exists('payment_method', $data)
            && PaymentMethods::isValidPurchase($data['payment_method']);
        $paymentMethodSet = '';
        $paymentMethodParams = [];
        if ($hasPaymentMethod) {
            $newSource = PaymentMethods::normalizeSource($data['payment_method_source'] ?? 'manual');
            if (PaymentMethods::canOverride($this->currentPaymentMethodSource($id, $supplierId), $newSource)) {
                $paymentMethodSet = ', payment_method = ?, payment_method_source = ?';
                $paymentMethodParams = [PaymentMethods::normalize($data['payment_method']), $newSource];
            } else {
                $hasPaymentMethod = false;
            }
        }

        // Kurz (migrace 1303): píšeme jen sloupce, které volající SKUTEČNĚ poslal. Dřív se
        // zapisovaly všechny tři při každém PUT — volající, který je vynechal, si tím kurz
        // vynuloval (`exchange_rate = NULL`) a zdroj degradoval na výchozí hodnotu.
        // Korunový doklad kurz mít nesmí (past pro agregace) → u CZK vždy NULL, ať pošle
        // volající cokoliv; symetrie s ExchangeRateApplier::applyToInvoice() na vydané straně.
        $isCzk = $this->isCzkCurrency($data['currency_id'] ?? null);
        $rateSet = '';
        $rateParams = [];
        if ($isCzk) {
            $rateSet = ', exchange_rate = NULL, exchange_rate_date = NULL';
        } else {
            if (array_key_exists('exchange_rate', $data)) {
                $rateSet .= ', exchange_rate = ?';
                $rateParams[] = isset($data['exchange_rate']) ? (float) $data['exchange_rate'] : null;
            }
            if (array_key_exists('exchange_rate_date', $data)) {
                $rateSet .= ', exchange_rate_date = ?';
                $rateParams[] = empty($data['exchange_rate_date']) ? null : (string) $data['exchange_rate_date'];
            }
        }
        if (array_key_exists('exchange_rate_source', $data)) {
            $rateSet .= ', exchange_rate_source = ?';
            $rateParams[] = ExchangeRateSources::normalize($data['exchange_rate_source']);
        }

        $advanceAmountSet = '';
        $advanceAmountParams = [];
        if (array_key_exists('advance_paid_amount', $data)) {
            $amount = round((float) $data['advance_paid_amount'], 2);
            $advanceAmountSet = ", advance_paid_amount_source = IF(advance_paid_amount = ?, advance_paid_amount_source, 'manual'), advance_paid_amount = ?";
            $advanceAmountParams = [$amount, $amount];
        }

        $sql = 'UPDATE purchase_invoices SET
                vendor_id = ?, vendor_invoice_number = ?, document_kind = ?,
                issue_date = ?, tax_date = ?, delivery_date = ?, due_date = ?, received_at = COALESCE(?, received_at),
                currency_id = ?'
              . $rateSet . ',
                reverse_charge = ?, prices_include_vat = ?, language = ?,
                note_above_items = ?, note_below_items = ?'
              . $advanceAmountSet . ',
                payment_currency_id = ?, payment_exchange_rate = ?,
                paid_amount_payment_ccy = ?, paid_amount_invoice_ccy = ?, exchange_diff_base = ?,
                vat_classification_code = ?, vat_deduction = ?, vat_deduction_percent = ?, stock_vat_reduced = ?, tax_deductible = ?, is_fixed_asset = ?, expense_category_id = ?'
              . $receivedAtSourceSet
              . $projectSet
              . $parentSet
              . ($hasVendorVatPayer ? ', vendor_is_vat_payer = ?' : '')
              . $vendorSnapshotSet
              . $paymentSet
              . $paymentMethodSet
              . ($hasVarsymbol ? ', varsymbol = ?' : '')
              . ' WHERE id = ? AND supplier_id = ?'
              . ($requireUnbooked ? ' AND booked_at IS NULL' : '');

        $params = [
            (int) $data['vendor_id'],
            $vendorInvoiceNumber,
            $documentKind,
            (string) $data['issue_date'],
            empty($data['tax_date']) ? null : (string) $data['tax_date'],
            // Datum dodání (§ 25 vstup) je evidenční — zákonné DUZP zůstává v tax_date.
            empty($data['delivery_date']) ? null : (string) $data['delivery_date'],
            (string) $data['due_date'],
            $receivedAt,
            (int) $data['currency_id'],
            ...$rateParams,
            !empty($data['reverse_charge']) ? 1 : 0,
            !empty($data['prices_include_vat']) ? 1 : 0,
            (string) ($data['language'] ?? 'cs'),
            $data['note_above_items'] ?? null,
            $data['note_below_items'] ?? null,
            ...$advanceAmountParams,
            isset($data['payment_currency_id']) && $data['payment_currency_id'] ? (int) $data['payment_currency_id'] : null,
            isset($data['payment_exchange_rate']) ? (float) $data['payment_exchange_rate'] : null,
            isset($data['paid_amount_payment_ccy']) ? (float) $data['paid_amount_payment_ccy'] : null,
            isset($data['paid_amount_invoice_ccy']) ? (float) $data['paid_amount_invoice_ccy'] : null,
            isset($data['exchange_diff_base']) ? (float) $data['exchange_diff_base'] : null,
            isset($data['vat_classification_code']) ? (string) $data['vat_classification_code'] : null,
            $vatDeduction = self::tenantVatDeduction(
                $this->db->pdo(),
                $supplierId,
                $data,
                in_array($data['vat_deduction'] ?? 'full', ['full', 'none', 'proportional', 'reduced'], true) ? (string) ($data['vat_deduction'] ?? 'full') : 'full',
            ),
            max(0.0, min(100.0, (float) ($data['vat_deduction_percent'] ?? 100))),
            $this->stockVatReduced($data, $supplierId, $vatDeduction, !empty($currentRow['stock_vat_reduced'])),
            (array_key_exists('tax_deductible', $data) && !$data['tax_deductible']) ? 0 : 1,
            !empty($data['is_fixed_asset']) ? 1 : 0,
            isset($data['expense_category_id']) && $data['expense_category_id'] ? (int) $data['expense_category_id'] : null,
        ];
        if ($hasReceivedAtSource) $params[] = $receivedAtSourceParam;
        if ($hasProject) $params[] = $projectParam;
        if ($hasParent) $params[] = $parentParam;
        if ($hasVendorVatPayer) $params[] = $vendorIsVatPayer;
        if ($vendorSnapshotSet !== '') $params[] = $vendorSnapshotParam;
        if ($hasPayment) {
            array_push($params, ...$paymentParams);
        }
        if ($hasPaymentMethod) {
            array_push($params, ...$paymentMethodParams);
        }
        if ($hasVarsymbol) $params[] = $manualVarsymbol;
        $params[] = $id;
        $params[] = $supplierId;

        $taxHeader = $this->sourceTaxHeader($id, $supplierId);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $this->dropSourceTaxIfHeaderChanged($id, $supplierId, $taxHeader);

        if ($requireUnbooked && $stmt->rowCount() === 0) {
            // rowCount 0 = buď booked_at podmínka nesedla, nebo identická data (MySQL
            // počítá changed rows). Rozliš dotazem — locked jen když booked_at není NULL.
            // Vědomě akceptovaný double-race: mezi UPDATE a tímto SELECTem může účetní
            // doklad zase odemknout → falešné 200 u no-op zápisu (ms okno, bez dopadu
            // na data — UPDATE nic nezměnil).
            $check = $this->db->pdo()->prepare(
                'SELECT 1 FROM purchase_invoices WHERE id = ? AND supplier_id = ? AND booked_at IS NULL'
            );
            $check->execute([$id, $supplierId]);
            return $check->fetchColumn() !== false;
        }
        return true;
    }

    /**
     * Smaže fakturu — ON DELETE CASCADE smaže i items.
     * Volající kontroluje, že je status=draft.
     */
    public function delete(int $id, int $supplierId): void
    {
        $this->db->pdo()
            ->prepare('DELETE FROM purchase_invoices WHERE id = ? AND supplier_id = ?')
            ->execute([$id, $supplierId]);
    }

    /**
     * Přepíše items a přesměruje vazby před smazáním starých řádků.
     * Volá se z SetItems action; následuje recompute z PurchaseInvoiceCalculator.
     *
     * @param bool $keepDomesticItemCodes viz {@see reconcileReverseChargeItemCodes()}
     */
    public function replaceItems(int $purchaseInvoiceId, array $items, bool $keepDomesticItemCodes = false): void
    {
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $this->replaceItemsInTransaction($purchaseInvoiceId, $items, $keepDomesticItemCodes);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function replaceItemsInTransaction(int $purchaseInvoiceId, array $items, bool $keepDomesticItemCodes): void
    {
        $pdo = $this->db->pdo();
        $header = $pdo->prepare('SELECT supplier_id, status, document_kind, is_fixed_asset, COALESCE(tax_date,issue_date) AS posting_on FROM purchase_invoices WHERE id = ? FOR UPDATE');
        $header->execute([$purchaseInvoiceId]);
        $invoice = $header->fetch(PDO::FETCH_ASSOC);
        $supplierId = (int) ($invoice['supplier_id'] ?? 0);

        $columns = implode(', ', StoredPurchaseItemColumns::COLUMNS);
        $old = $pdo->prepare(
            "SELECT id, description, item_kind, {$columns} FROM purchase_invoice_items
              WHERE purchase_invoice_id = ? ORDER BY order_index, id FOR UPDATE"
        );
        $old->execute([$purchaseInvoiceId]);
        $stored = $old->fetchAll(PDO::FETCH_ASSOC);
        $storedOrder = array_map('intval', array_column($stored, 'id'));
        $items = array_values($items);
        $matches = StoredPurchaseItemColumns::match($items, $stored);
        PurchaseItemReferences::guardReceipts($pdo, $supplierId, array_values(array_diff_key($storedOrder, array_flip($matches))));
        $items = StoredPurchaseItemColumns::carryOver($items, $stored, $matches);
        $items = array_map(
            static fn (array $item): array => InvoiceItemKind::isText($item)
                ? InvoiceItemKind::normalize($item)
                : TimeBilling::normalizeInvoiceItem($item),
            $items,
        );
        // Uložené řádky s tuzemským kódem a jejich daň PŘED přepisem: nezměněný řádek
        // si kód 40/41 smí nechat, jen když už nesl daň dodavatele.
        $storedDomestic = [];
        if ($keepDomesticItemCodes) {
            $marks = implode(',', array_fill(0, count(self::MIXED_DOCUMENT_DOMESTIC_CODES), '?'));
            $old = $pdo->prepare(
                "SELECT description, quantity, duration_minutes, unit, unit_price_without_vat, vat_rate_id,
                        vat_classification_code, total_vat
                   FROM purchase_invoice_items
                  WHERE purchase_invoice_id = ? AND vat_classification_code IN ({$marks}) FOR UPDATE"
            );
            $old->execute([$purchaseInvoiceId, ...self::MIXED_DOCUMENT_DOMESTIC_CODES]);
            foreach ($old->fetchAll(PDO::FETCH_ASSOC) ?: [] as $o) {
                $storedDomestic[self::itemSignature($o)][] = (float) $o['total_vat'];
            }
        }
        // Daň v Kč ze zdroje převodu (sloupce SOURCE_TAX_COLUMNS) zůstává u položky, jejíž
        // daňové údaje (množství, cena, sazba, kód zařazení) se nezměnily - jinak by
        // přepis položek, třeba jen jiný popis, změnil přiznání. Hlavičku hlídá
        // {@see dropSourceTaxIfHeaderChanged()}. Z těla požadavku se sloupce nepřebírají.
        $sourceTax = $pdo->prepare(
            'SELECT id, order_index, description, quantity, unit_price_without_vat, vat_rate_id, vat_classification_code,
                    import_tax_base_czk, import_tax_vat_czk, import_projection_vat_czk, import_tax_excluded
               FROM purchase_invoice_items
              WHERE purchase_invoice_id = ?
                AND (import_tax_base_czk IS NOT NULL OR import_tax_vat_czk IS NOT NULL OR import_projection_vat_czk IS NOT NULL OR import_tax_excluded <> 0)
              ORDER BY order_index, id FOR UPDATE'
        );
        $sourceTax->execute([$purchaseInvoiceId]);
        $storedSourceTax = $sourceTax->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $keepItemIds = [];
        $replacementIds = [];
        $newOrder = [];

        $insertText = $pdo->prepare(
            "INSERT INTO purchase_invoice_items (purchase_invoice_id, description, item_kind, quantity, unit,
                 unit_price_without_vat, vat_rate_id, vat_rate_snapshot, order_index)
             VALUES (?, ?, 'text', 0, '', 0, ?, ?, ?)"
        );
        $stmt = $pdo->prepare(
            'INSERT INTO purchase_invoice_items
                (purchase_invoice_id, description, quantity, duration_minutes, unit, unit_price_without_vat,
                 vat_rate_id, vat_rate_snapshot,
                 total_without_vat, total_vat, total_with_vat, order_index,
                 vat_classification_code, is_fixed_asset, expense_kind, expense_account_code,
                 counter_account_code, posting_rule_key,
                 accrual_from, accrual_to, stock_item_id, stock_direct_consumption, seller_item_code, item_ean,
                 intrastat_cn8_code, intrastat_country_of_origin, advance_purchase_invoice_id, purchase_order_line_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $vatRates = $this->vatRateMap();
        $textRateId = InvoiceItemKind::textRowRateId($items, $pdo, $vatRates);

        // Reverse charge + země dodavatele — určuje klasifikační kód:
        //   CZ vendor → '40'/'41'/'42' (tuzemsko podle sazby)
        //   CZ vendor + RC → '5' (přenesená povinnost)
        //   EU vendor s 0% → '24e' (přijetí služby z EU, ř.5) — typický pro Microsoft Ireland apod.
        //   non-EU vendor s 0% → '24' (přijetí služby ze 3. země, ř.12) — Anthropic, GitHub apod.
        $metaStmt = $pdo->prepare(
            'SELECT pi.supplier_id, pi.reverse_charge, pi.vat_classification_code, co.iso2,
                    COALESCE(pi.tax_date, pi.issue_date) AS doc_date
               FROM purchase_invoices pi
               JOIN clients c     ON c.id  = pi.vendor_id
               JOIN countries co  ON co.id = c.country_id
              WHERE pi.id = ?'
        );
        $metaStmt->execute([$purchaseInvoiceId]);
        $meta = $metaStmt->fetch(PDO::FETCH_ASSOC) ?: ['supplier_id' => 0, 'reverse_charge' => 0, 'vat_classification_code' => null, 'iso2' => 'CZ', 'doc_date' => null];
        $reverseCharge = (bool) $meta['reverse_charge'];
        $countryIso = (string) ($meta['iso2'] ?? 'CZ');

        // Hlavička s kódem „bez nároku" (42, „mimo" a jejich per-tenant obdoby) je vědomé
        // rozhodnutí o celém dokladu. Položka bez vlastního kódu ho převezme; jinak by jí
        // výchozí kód podle sazby (40/41) uplatnil odpočet, který hlavička odepírá.
        // Kód s nárokem se nepřebírá: hlavička je u něj jen dominantní kód řádků a 12%
        // položka pod hlavičkou 40 by skončila na ř. 40 místo ř. 41.
        $headerNoClaimCode = null;
        $headerCode = trim((string) ($meta['vat_classification_code'] ?? ''));
        if (!$reverseCharge && $headerCode !== '' && (int) $meta['supplier_id'] > 0
            && PurchaseVatTreatment::isNoClaimCode(
                $headerCode,
                \MyInvoice\Service\Report\VatLedgerService::classificationMapFor($pdo, (int) $meta['supplier_id']),
            )
        ) {
            $headerNoClaimCode = $headerCode;
        }

        // Skladová karta na řádku (volitelná, Epic SKLAD/ESHOP) — jen NAZNAČUJE
        // kartu pro předvyplnění příjemkového wizardu; skutečný pohyb dělá až
        // příjemka. Guard vlastnictví: přijmeme jen id patřící témuž tenantovi.
        $ownedStock = [];
        $stockIds = [];
        foreach ($items as $it) {
            $sid = is_array($it) && isset($it['stock_item_id']) && $it['stock_item_id'] !== null && $it['stock_item_id'] !== ''
                ? (int) $it['stock_item_id'] : 0;
            if ($sid > 0) {
                $stockIds[] = $sid;
            }
        }
        if ($stockIds !== [] && $supplierId > 0) {
            $stockIds = array_values(array_unique($stockIds));
            $ph = implode(',', array_fill(0, count($stockIds), '?'));
            $q = $pdo->prepare("SELECT id FROM stock_items WHERE supplier_id = ? AND id IN ($ph)");
            $q->execute(array_merge([$supplierId], $stockIds));
            $ownedStock = array_flip(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []));
        }
        $ownedAdvances = $this->ownedDeductibleAdvances($supplierId, $items);
        $ownedOrderLines = $this->ownedPurchaseOrderLines($supplierId, $items);
        // Základní sazba pro rok dokladu (číselník daňových konstant) — určuje, kdy
        // sazba znamená "tuzemská základní" v auto-klasifikaci.
        $docYear = !empty($meta['doc_date']) ? (int) substr((string) $meta['doc_date'], 0, 4) : (int) date('Y');
        $standardRate = $this->taxConstants->vatRateStandard($docYear);

        // Plátcovství TENANTA k datu dokladu. Tuzemský režim přenesené povinnosti (§ 92a)
        // funguje jen MEZI PLÁTCI — identifikovaná osoba ani neplátce v něm být nemůže,
        // takže by jí kód '5' vyrobil samovyměření na ř. 10 a větu KH B.1, které nedluží.
        // Samovyměření u ZAHRANIČNÍHO plnění (23/24/24e/25) zůstává: to se identifikované
        // osoby týká (§ 108) a je hlavním důvodem existence celého režimu.
        $docDate = !empty($meta['doc_date']) ? (string) $meta['doc_date'] : date('Y-m-d');
        $tenantIsVatPayer = true;
        if ($supplierId > 0 && $this->db->hasTable('supplier_vat_status_history')) {
            $tenantIsVatPayer = VatStatusService::flagsAt($pdo, $supplierId, $docDate)['is_vat_payer'];
        }

        $originCountries = $this->knownOriginCountries($items);

        foreach ($items as $i => $item) {
            $orderIndex = (int) ($item['order_index'] ?? $i);
            if (InvoiceItemKind::isText($item)) {
                $insertText->execute([
                    $purchaseInvoiceId, (string) $item['description'], $textRateId, $vatRates[$textRateId] ?? 0, $orderIndex,
                ]);
                $newOrder[(int) $pdo->lastInsertId()] = $orderIndex;
                continue;
            }

            $vatRateId = (int) ($item['vat_rate_id'] ?? 0);
            $rate = $vatRates[$vatRateId] ?? 0.0;
            $sid = isset($item['stock_item_id']) && $item['stock_item_id'] !== null && $item['stock_item_id'] !== ''
                ? (int) $item['stock_item_id'] : 0;
            $stockItemId = ($sid > 0 && isset($ownedStock[$sid])) ? $sid : null;

            // §DM: `expense_kind` je autoritativní klasifikace, `is_fixed_asset` zůstává jako
            // příznak pro DPH (VatLedgerService → ř. 47 DPHDP3) a evidenci majetku. Držíme je
            // v souladu na JEDNOM místě, jinak se dva zdroje pravdy rozejdou hned prvním
            // uložením: expense_kind='fixed_asset' ⇔ is_fixed_asset=1.
            $kind = ExpenseKind::tryFromNullable(
                isset($item['expense_kind']) && $item['expense_kind'] !== '' ? (string) $item['expense_kind'] : null
            );
            $legacyFixed = !empty($item['is_fixed_asset']);
            if ($kind === null && $legacyFixed) {
                $kind = ExpenseKind::FixedAsset;   // starý caller posílá jen boolean
            }
            $isFixedAsset = $kind !== null
                ? ($kind === ExpenseKind::FixedAsset ? 1 : 0)
                : ($legacyFixed ? 1 : 0);

            // Auto-klasifikace pro DPH přiznání / KH — pokud caller (importer / manual create)
            // neuvedl explicitní kód, default podle sazby + RC + country. Bez tohohle by
            // faktura NEDORAZILA do výkazů (VatClassificationMapper SKIPNE code=NULL).
            $code = $item['vat_classification_code'] ?? null;
            if ($code === null) {
                $code = $headerNoClaimCode ?? self::defaultClassificationCode(
                    $rate,
                    $reverseCharge,
                    $countryIso,
                    $standardRate,
                    PublicAuthorityFeeText::indicatesPublicAuthorityFee((string) ($item['description'] ?? '')),
                    $tenantIsVatPayer,
                    self::supplyIsGoods($kind, $stockItemId !== null),
                );
            }

            [$accrualFrom, $accrualTo] = self::normalizeAccrualRange($item['accrual_from'] ?? null, $item['accrual_to'] ?? null);
            $posting = ItemPostingAccounts::normalizeInput($item);
            $direct = in_array($item['stock_direct_consumption'] ?? false, [true, 1, '1'], true);
            if ($direct) {
                if ($stockItemId === null || $invoice['document_kind'] !== 'invoice' || $invoice['is_fixed_asset']
                    || ($kind !== null && $kind !== ExpenseKind::Material) || !empty($item['purchase_order_line_id'])
                    || !empty($item['advance_purchase_invoice_id']) || (float) ($item['quantity'] ?? 1) <= 0
                    || !\MyInvoice\Service\Stock\StockDirectConsumption::permitted($pdo, $supplierId, $stockItemId, (string) $invoice['posting_on'])) {
                    throw new \MyInvoice\Service\PurchaseInvoice\PurchaseItemReferenceException('stock_direct_consumption_unavailable',
                        'Přímá spotřeba vyžaduje schválenou kartu materiálu platnou k datu dokladu a účetní způsob A.');
                }
                if (isset($matches[$i])) PurchaseItemReferences::guardReceipts($pdo, $supplierId, [$storedOrder[$matches[$i]]]);
            }

            $stmt->execute([
                $purchaseInvoiceId,
                (string) ($item['description'] ?? ''),
                (float) ($item['quantity'] ?? 1),
                $item['duration_minutes'],
                (string) ($item['unit'] ?? 'ks'),
                (float) ($item['unit_price_without_vat'] ?? 0),
                $vatRateId,
                $rate,
                $orderIndex,
                $code !== null ? (string) $code : null,
                $isFixedAsset,
                $kind?->value,
                // Účet na řádku (nepovinný) — platnost ověřuje PostingService proti osnově
                // tenanta; tady se jen normalizuje prázdný řetězec na NULL.
                isset($item['expense_account_code']) && trim((string) $item['expense_account_code']) !== ''
                    ? trim((string) $item['expense_account_code'])
                    : null,
                $posting['counter_account_code'],
                $posting['posting_rule_key'],
                // Časové rozlišení nákladu (§DČR) — období od–do. Prázdné → NULL (bez rozlišení).
                // Odklad na 381 dělá až uzávěrka; tady se jen ULOŽÍ zadané období.
                $accrualFrom,
                $accrualTo,
                $stockItemId,
                (int) $direct,
                self::itemCode($item['seller_item_code'] ?? null),
                self::itemEan($item['item_ean'] ?? null),
                self::cn8Code($item['intrastat_cn8_code'] ?? null),
                self::originCountry($item['intrastat_country_of_origin'] ?? null, $originCountries),
                // Odpočet zálohy (migrace 2307): jen záloha firmy, kterou lze vyúčtovat.
                isset($ownedAdvances[(int) ($item['advance_purchase_invoice_id'] ?? 0)])
                    ? (int) $item['advance_purchase_invoice_id']
                    : null,
                // Řádek objednávky (migrace 1331): z něj bere cenu příjem z objednávky
                // a příjem z faktury jím uzavírá objednávku. Jen řádek objednávky firmy.
                isset($ownedOrderLines[(int) ($item['purchase_order_line_id'] ?? 0)])
                    ? (int) $item['purchase_order_line_id']
                    : null,
            ]);

            $newId = (int) $pdo->lastInsertId();
            $newOrder[$newId] = $orderIndex;
            if (isset($matches[$i])) {
                $replacementIds[$storedOrder[$matches[$i]]] = $newId;
            }

            if ($storedSourceTax !== []) {
                $kept = self::unchangedSourceTax($storedSourceTax, $storedOrder, $item, $i, $vatRateId, $code !== null ? (string) $code : null);
                if ($kept !== null) {
                    $pdo->prepare('UPDATE purchase_invoice_items SET import_tax_base_czk = ?, import_tax_vat_czk = ?, import_projection_vat_czk = ?, import_tax_excluded = ?
                                    WHERE id = ? AND purchase_invoice_id = ?')
                        ->execute([$kept['import_tax_base_czk'], $kept['import_tax_vat_czk'], $kept['import_projection_vat_czk'],
                            (int) $kept['import_tax_excluded'], $newId, $purchaseInvoiceId]);
                }
            }

            if ($keepDomesticItemCodes && in_array((string) $code, self::MIXED_DOCUMENT_DOMESTIC_CODES, true)) {
                $sig = self::itemSignature([
                    'description' => $item['description'] ?? '', 'quantity' => $item['quantity'] ?? 1,
                    'duration_minutes' => $item['duration_minutes'], 'unit' => $item['unit'] ?? 'ks',
                    'unit_price_without_vat' => $item['unit_price_without_vat'] ?? 0,
                    'vat_rate_id' => $vatRateId, 'vat_classification_code' => $code,
                ]);
                // Nezměněný řádek: rozhoduje uložená daň. Nový nebo změněný: nese daň, má-li sazbu.
                $carriesSupplierVat = isset($storedDomestic[$sig]) && $storedDomestic[$sig] !== []
                    ? abs((float) array_shift($storedDomestic[$sig])) > 0.0
                    : $rate > 0.0;
                if ($carriesSupplierVat) {
                    $keepItemIds[] = $newId;
                }
            }
        }

        if ($storedOrder !== []) {
            PurchaseItemReferences::remap($pdo, $supplierId, $purchaseInvoiceId, $replacementIds);
            $pdo->prepare(
                "DELETE FROM purchase_invoice_items WHERE purchase_invoice_id = ?
                  AND id IN (SELECT id FROM JSON_TABLE(?, '$[*]' COLUMNS(id BIGINT UNSIGNED PATH '$')) old_rows)"
            )->execute([$purchaseInvoiceId, json_encode($storedOrder, JSON_THROW_ON_ERROR)]);

            if ($invoice['status'] === 'draft') {
                asort($newOrder, SORT_NUMERIC);
                $newPositions = array_flip(array_keys($newOrder));
                $positionMap = [];
                foreach ($storedOrder as $index => $oldId) {
                    if (isset($replacementIds[$oldId])) {
                        $positionMap[$index + 1] = $newPositions[$replacementIds[$oldId]] + 1;
                    }
                }
                (new DraftItemDimensionRealign($this->db))->realignPositions(
                    $supplierId, 'purchase_invoice', $purchaseInvoiceId, count($storedOrder), $positionMap,
                );
            }
        }

        $this->reconcileReverseChargeItemCodes($purchaseInvoiceId, $keepDomesticItemCodes, $keepDomesticItemCodes ? $keepItemIds : null);

        // Odrážky hlášení AI extrakce u řádků, které teď druh nákladu mají, zmizí.
        if ($supplierId > 0) {
            (new ExtractionReviewSync($this->db))->afterItemsChanged($supplierId, $purchaseInvoiceId);
        }
    }

    /**
     * Zálohy firmy, jejichž odpočet smí řádek nést (zálohová faktura nebo samostatný DDKP,
     * stejně jako {@see linkAdvance()}). Cizí nebo neexistující id se zahodí, stejně jako
     * skladová karta jiné firmy. Shodu s vazbou dokladu hlídá zaúčtování.
     *
     * @param list<array<string,mixed>> $items
     * @return array<int,true>
     */
    private function ownedDeductibleAdvances(int $supplierId, array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            $id = is_array($it) ? (int) ($it['advance_purchase_invoice_id'] ?? 0) : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || $supplierId <= 0) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->pdo()->prepare(
            "SELECT id FROM purchase_invoices
              WHERE supplier_id = ? AND id IN ({$ph})
                AND (document_kind = 'advance' OR (document_kind = 'tax_document' AND parent_purchase_invoice_id IS NULL))"
        );
        $q->execute([$supplierId, ...array_values($ids)]);
        return array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
    }

    /**
     * Řádky nákupních objednávek firmy, na které smí řádek faktury odkazovat. Cizí nebo
     * neexistující id se zahodí, stejně jako skladová karta jiné firmy.
     *
     * @param list<array<string,mixed>> $items
     * @return array<int,true>
     */
    private function ownedPurchaseOrderLines(int $supplierId, array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            $id = is_array($it) && is_numeric($it['purchase_order_line_id'] ?? null) ? (int) $it['purchase_order_line_id'] : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || $supplierId <= 0) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $q = $this->db->pdo()->prepare("SELECT id FROM purchase_order_lines WHERE supplier_id = ? AND id IN ({$ph})");
        $q->execute([$supplierId, ...array_values($ids)]);
        return array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
    }

    /** Tuzemské kódy přijatého plnění — u dokladu s přenesenou povinností nikdy nepatří na řádek. */
    public const DOMESTIC_INPUT_CODES = ['40', '41', '42'];

    /** Kódy odpočtu daně dodavatele, které smíšený doklad s přenesením vědomě nese vedle řádku § 92a. */
    public const MIXED_DOCUMENT_DOMESTIC_CODES = ['40', '41'];

    /**
     * Srovná kódy řádků dokladu s přenesenou povinností (issue #119).
     *
     * Kód řádku má v evidenci DPH přednost před hlavičkou ({@see \MyInvoice\Service\Report\VatLedgerService}).
     * Řádek, který dostal tuzemský kód 40/41/42 ještě před zatržením přenesené
     * povinnosti nebo s dodavatelem omylem z CZ, editor při každém uložení posílá
     * zpět, takže by na dokladu zůstal natrvalo: daň na výstupu nevznikne a
     * identifikované osobě doklad z přiznání zmizí celý (ř. 40 nevyplňuje).
     * Takový řádek převezme kód přenesené povinnosti z hlavičky, a když ho hlavička
     * nemá, odvodí se znovu jako u nového řádku. Jiné kódy řádků (23/24/24e/25/5,
     * mimo, osvobozené) zůstávají, jsou to vědomá volba.
     *
     * `$keepDomesticItemCodes`: doklad měl přenesení v hlavičce už před uložením. Kód 40/41
     * pak zůstává u tuzemské položky smíšeného dokladu s daní dodavatele (§ 92a vedle
     * běžného plnění): uložený řádek, který daň dodavatele už nesl (total_vat ≠ 0), nebo
     * řádek v tomto uložení nový či změněný se sazbou ({@see replaceItems()} předá jejich
     * id v `$keepItemIds`). Starý doklad s kódem 40 a nulovou daní se dál přepíše, jinak
     * by mu uložení samo zvedlo částku k úhradě o daň.
     * Neplátci (identifikované osobě) a u zahraničního dodavatele se přepisuje vždy:
     * odpočet tuzemské daně dodavatele tam nedává smysl.
     *
     * @return int počet opravených řádků
     */
    /** @param list<int>|null $keepItemIds */
    public function reconcileReverseChargeItemCodes(int $purchaseInvoiceId, bool $keepDomesticItemCodes = false, ?array $keepItemIds = null): int
    {
        $pdo = $this->db->pdo();
        $metaStmt = $pdo->prepare(
            'SELECT pi.supplier_id, pi.reverse_charge, pi.vat_classification_code, co.iso2,
                    COALESCE(pi.tax_date, pi.issue_date) AS doc_date
               FROM purchase_invoices pi
               LEFT JOIN clients c    ON c.id  = pi.vendor_id
               LEFT JOIN countries co ON co.id = c.country_id
              WHERE pi.id = ?'
        );
        $metaStmt->execute([$purchaseInvoiceId]);
        $meta = $metaStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($meta) || !(bool) $meta['reverse_charge']) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count(self::DOMESTIC_INPUT_CODES), '?'));
        $itemsStmt = $pdo->prepare(
            "SELECT id, vat_rate_id, description, vat_classification_code, total_vat, expense_kind, stock_item_id
               FROM purchase_invoice_items
              WHERE purchase_invoice_id = ? AND vat_classification_code IN ({$marks})"
        );
        $itemsStmt->execute([$purchaseInvoiceId, ...self::DOMESTIC_INPUT_CODES]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($items === []) {
            return 0;
        }

        $supplierId = (int) $meta['supplier_id'];
        $headerRcCode = null;
        $headerCode = $meta['vat_classification_code'] !== null ? (string) $meta['vat_classification_code'] : '';
        if ($headerCode !== '') {
            $rc = $pdo->prepare(
                "SELECT 1 FROM vat_classifications
                  WHERE code = ? AND is_reverse_charge = 1 AND archived = 0
                    AND direction IN ('purchase','both')
                    AND (supplier_id IS NULL OR supplier_id = ?)
                  LIMIT 1"
            );
            $rc->execute([$headerCode, $supplierId]);
            if ($rc->fetchColumn() !== false) {
                $headerRcCode = $headerCode;
            }
        }

        $docDate = !empty($meta['doc_date']) ? (string) $meta['doc_date'] : date('Y-m-d');
        $standardRate = $this->taxConstants->vatRateStandard((int) substr($docDate, 0, 4));
        $tenantIsVatPayer = true;
        if ($supplierId > 0 && $this->db->hasTable('supplier_vat_status_history')) {
            $tenantIsVatPayer = VatStatusService::flagsAt($pdo, $supplierId, $docDate)['is_vat_payer'];
        }
        // Daň dodavatele na tuzemském řádku nese jen tuzemský dodavatel (§ 92a je tuzemský
        // režim). Kód 40 u zahraničního dodavatele je pozůstatek omylem zvolené země (#119).
        $vendorIsDomestic = strtoupper((string) ($meta['iso2'] ?? 'CZ')) === 'CZ';
        $vatRates = $this->vatRateMap();
        $update = $pdo->prepare('UPDATE purchase_invoice_items SET vat_classification_code = ? WHERE id = ?');
        $fixed = 0;
        foreach ($items as $item) {
            if ($keepDomesticItemCodes && $tenantIsVatPayer && $vendorIsDomestic
                && in_array((string) $item['vat_classification_code'], self::MIXED_DOCUMENT_DOMESTIC_CODES, true)
                && ($keepItemIds !== null
                    ? in_array((int) $item['id'], $keepItemIds, true)
                    : abs((float) $item['total_vat']) > 0.0)
            ) {
                continue;
            }
            $code = $headerRcCode ?? self::defaultClassificationCode(
                $vatRates[(int) $item['vat_rate_id']] ?? 0.0,
                true,
                (string) ($meta['iso2'] ?? 'CZ'),
                $standardRate,
                PublicAuthorityFeeText::indicatesPublicAuthorityFee((string) ($item['description'] ?? '')),
                $tenantIsVatPayer,
                self::supplyIsGoods(
                    ExpenseKind::tryFromNullable($item['expense_kind'] !== null ? (string) $item['expense_kind'] : null),
                    $item['stock_item_id'] !== null,
                ),
            );
            if ($code === null || in_array($code, self::DOMESTIC_INPUT_CODES, true)) {
                continue;
            }
            $update->execute([$code, (int) $item['id']]);
            $fixed++;
        }
        return $fixed;
    }

    /**
     * Otisk řádku pro poznání nezměněné položky mezi uloženým stavem a novým tělem
     * ({@see replaceItems()} řádky maže a vkládá znovu, id se nezachovají).
     *
     * @param array<string,mixed> $row
     */
    /**
     * Uložená položka s daní v Kč ze zdroje, která odpovídá nové položce: podle `id`, bez něj
     * podle pořadí. Vrátí ji jen se stejným množstvím, cenou, sazbou a kódem zařazení.
     *
     * @param list<array<string,mixed>> $stored položky s daní ze zdroje
     * @param list<int> $order id všech uložených položek v pořadí
     * @param array<string,mixed> $item
     * @return ?array<string,mixed>
     */
    private static function unchangedSourceTax(array $stored, array $order, array $item, int $position, int $vatRateId, ?string $code): ?array
    {
        $itemId = isset($item['id']) && is_numeric($item['id']) ? (int) $item['id'] : ($order[$position] ?? 0);
        foreach ($stored as $row) {
            if ((int) $row['id'] !== $itemId) {
                continue;
            }
            $same = abs((float) $row['quantity'] - (float) ($item['quantity'] ?? 1)) < 0.00005
                && abs((float) $row['unit_price_without_vat'] - (float) ($item['unit_price_without_vat'] ?? 0)) < 0.0000005
                && (int) $row['vat_rate_id'] === $vatRateId
                && (string) ($row['vat_classification_code'] ?? '') === (string) ($code ?? '');
            return $same ? $row : null;
        }
        return null;
    }

    private static function itemSignature(array $row): string
    {
        $num = static fn (mixed $v): string => number_format((float) ($v ?? 0), 4, '.', '');
        return implode('|', [
            trim((string) ($row['description'] ?? '')),
            $num($row['quantity'] ?? 1),
            ($row['duration_minutes'] ?? null) === null ? '' : (string) (int) $row['duration_minutes'],
            (string) ($row['unit'] ?? ''),
            $num($row['unit_price_without_vat'] ?? 0),
            (string) (int) ($row['vat_rate_id'] ?? 0),
            (string) ($row['vat_classification_code'] ?? ''),
        ]);
    }

    /**
     * Období řádku jako dvojice. Obrácené období (od > do) uzávěrka neumí rozpustit,
     * takže se neuloží vůbec místo toho, aby tiše vyrobilo nesmyslný odklad na 381.
     * Na rozdíl od vydané strany ({@see InvoiceRepository::accrualPeriod()}) se neúplná
     * dvojice zachovává: editor přijaté faktury ji ukládá jako rozpracovaný stav a
     * uzávěrka řádek bez obou dat nebere.
     *
     * @return array{0:?string,1:?string}
     */
    public static function normalizeAccrualRange(mixed $from, mixed $to): array
    {
        $f = self::normalizeAccrualDate($from);
        $t = self::normalizeAccrualDate($to);
        if ($f !== null && $t !== null && $f > $t) {
            return [null, null];
        }
        return [$f, $t];
    }

    /**
     * Normalizace data časového rozlišení řádku (§DČR) — přijme YYYY-MM-DD, jinak NULL.
     * Prázdný řetězec / null / neplatný formát = NULL (bez rozlišení, dosavadní chování).
     */
    private static function normalizeAccrualDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($s, 0, 10));
        return $d !== false ? $d->format('Y-m-d') : null;
    }

    /**
     * Default vat_classification_code podle sazby + RC + země dodavatele pro PŘIJATÉ faktury.
     *
     * Mapování:
     *   CZ vendor:
     *     RC + 21%      → '5'  (přenesená povinnost tuzemsko)
     *     21% standard  → '40' (přijaté plnění tuzemsko — základní)
     *     12% standard  → '41' (přijaté plnění tuzemsko — snížená)
     *     0%            → null (osvobozeno bez nároku — user si vybere)
     *   EU vendor (DE, SK, AT, IE, …):
     *     0% → '24e' (přijetí služby z EU, ř.5 — typický pro Microsoft Ireland)
     *     21%/12% → tuzemsko sazby (vendor v EU vykazuje českou DPH — vzácné)
     *   Non-EU vendor (US, UK, atd.):
     *     0% → '24' (přijetí služby ze 3. země / od neusazené osoby, ř.12 — Anthropic, GitHub)
     *     jinak tuzemsko sazby
     *
     * Povahu plnění u RC + základní sazby určuje `$isGoods` ({@see supplyIsGoods()}):
     * zboží → '23' (EU) / '25' (3. země), služba i neznámá povaha → '24e' / '24'.
     * Default 0%+zahraničí mapujeme na SLUŽBY, což je častější CZ IT use case.
     * AI import sem u RC dokladů nespadne: nastavuje explicitní kód (23/24/25 dle
     * supply_nature) + tuzemskou sazbu 21 % už v AiPdfExtractoru (issue #116).
     */
    public static function defaultClassificationCode(
        float $rate,
        bool $reverseCharge,
        ?string $vendorCountryIso2 = null,
        // Základní sazba pro rok dokladu (číselník daňových konstant). Default 21
        // drží zpětnou kompatibilitu pro volání bez kontextu (CLI backfill).
        float $standardRate = 21.0,
        // Poplatek orgánu veřejné moci ({@see PublicAuthorityFeeText}) — plnění
        // MIMO předmět daně, nikdy se nesamovyměřuje ani u zahraničního „dodavatele".
        bool $publicAuthorityFee = false,
        // Je TENANT plátcem DPH k datu dokladu? Neplátce ani identifikovaná osoba nemůže
        // být v tuzemském § 92a ani odpočítat tuzemskou daň → mimo zahraniční
        // samovyměření dostanou kód „mimo".
        bool $tenantIsVatPayer = true,
        // Povaha plnění řádku: true = zboží, false = služba, null = nepoznáno.
        ?bool $isGoods = null,
    ): ?string {
        $r = (int) round($rate);
        $std = (int) round($standardRate);
        $iso = strtoupper((string) ($vendorCountryIso2 ?? 'CZ'));
        $euCountries = [
            'AT','BE','BG','HR','CY','DK','EE','FI','FR','DE','GR','HU','IE','IT',
            'LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE',
        ];
        $isEu = in_array($iso, $euCountries, true);
        $isForeign = $iso !== 'CZ' && $iso !== '';

        // Zahraniční dodavatel + nulová sazba → reverse charge SLUŽBA (drtivě
        // nejčastější případ: digitální předplatná Anthropic/GitHub/Apple/Google).
        // EU → ř.5 (kód 24e), 3. země / neusazená osoba → ř.12 (kód 24). Pořízení
        // nebo dovoz ZBOŽÍ (ř.3 / ř.7) se ze samotné sazby nepozná → tam kód vybírá
        // AI dle povahy plnění (supply_nature) nebo uživatel ručně. Dřív se mimo-EU
        // 0 % defaultovalo na 25 (ř.7 dovoz zboží), což u služeb bylo věcně špatně.
        // Poplatek orgánu veřejné moci (soudní, správní, kolek) — orgán nejedná jako
        // osoba povinná k dani (§ 5 odst. 4 ZDPH / čl. 13 směrnice), plnění tedy NENÍ
        // předmětem daně a příjemci nevzniká povinnost přiznat daň ani u zahraničního
        // soudu/úřadu. Žádný kód → doklad zůstane mimo přiznání i KH (issue #30).
        if ($r === 0 && $publicAuthorityFee) {
            return null;
        }
        if ($isForeign && $r === 0) {
            return $isEu ? '24e' : '24';
        }
        // Zahraniční dodavatel + RC + základní sazba → samovyměření podle povahy plnění.
        // Zboží (skladová karta, materiál, drobný hmotný majetek): EU → pořízení z JČS
        // (kód 23, ř. 3 + KH A.2), 3. země → dovoz (kód 25, ř. 7). Jinak služba: EU → 24e
        // (ř. 5), 3. země → 24 (ř. 12). Neznámá povaha padá na službu stejně jako u 0 %;
        // dřív EU + 21 % dostalo vždy '23' a služba z EU skončila na ř. 3 (issue #150).
        // Tuzemský § 92a ('5') se zahraničním dodavatelem uplatnit nelze.
        // Snížená sazba (5–15 %) se samovyměřuje stejně (ř. 4/6/8/13): dřív propadla na
        // tuzemské '41', tedy odpočet bez daně na výstupu, a evidence DPH bez kódu by
        // ji přitom zařadila jako službu ze zahraničí.
        if ($isForeign && $reverseCharge && ($r >= $std || ($r >= 5 && $r <= 15))) {
            if ($isGoods === true) {
                return $isEu ? '23' : '25';
            }
            return $isEu ? '24e' : '24';
        }
        // Neplátce ani identifikovaná osoba tuzemskou daň neodpočítá a tuzemský § 92a
        // pro ně neplatí: mimo zahraniční samovyměření výše jde každý řádek mimo přiznání
        // i KH. Kód 40/41 by v dokladu i předkontaci předstíral odpočet (a 343), který
        // evidence DPH stejně zahodí; řádek bez kódu by u dokladu s příznakem
        // reverse_charge evidence zařadila jako tuzemské samovyměření.
        if (!$tenantIsVatPayer) {
            return \MyInvoice\Service\Migration\Shared\VatReturnLineClassifier::PURCHASE_OUTSIDE_SCOPE_CODE;
        }
        // CZ tuzemsko (nebo zahraniční vendor s CZ DPH, vzácné). Tuzemský § 92a jen pro plátce.
        if ($reverseCharge && $r >= $std) return '5';
        // Tuzemský § 92a doklad se vystavuje BEZ vyčíslené daně (sazba 0 %) — dřív takový
        // doklad propadl na null a do přiznání (ř.10 + KH B.1) se vůbec nedostal.
        if ($reverseCharge && $r === 0)   return '5';
        if ($r >= $std)                   return '40';
        // Snížené sazby 5–15 % (12 aktuální, 10/15 historické). Pásmo 16 až <std
        // záměrně nemapujeme (např. německá 19 % není česká DPH → user vybere ručně).
        if ($r >= 5 && $r <= 15)          return '41';
        return null;
    }

    /**
     * Povaha plnění řádku přijatého dokladu pro {@see defaultClassificationCode()}.
     *
     * Zboží = vazba na skladovou kartu, materiál nebo drobný hmotný majetek. Služba =
     * služba nebo drobný nehmotný majetek. Dlouhodobý majetek bývá hmotný i nehmotný,
     * takže o povaze nevypovídá, stejně jako nevyplněný druh nákladu (null).
     */
    public static function supplyIsGoods(?ExpenseKind $kind, bool $hasStockItem): ?bool
    {
        if ($hasStockItem) {
            return true;
        }
        return match ($kind) {
            ExpenseKind::Material, ExpenseKind::SmallAsset => true,
            ExpenseKind::Service, ExpenseKind::SmallIntangible => false,
            default => null,
        };
    }

    /** KN8 z dokladu („7318.16.39“, „73181639“): po odstranění teček přesně 8 číslic, jiný tvar se zahodí. */
    private static function cn8Code(mixed $value): ?string
    {
        $code = is_scalar($value) ? str_replace('.', '', trim((string) $value)) : '';
        return preg_match('/^\d{8}$/D', $code) === 1 ? $code : null;
    }

    /** @param array<string,true> $known kódy, které zná číselník zemí */
    private static function originCountry(mixed $value, array $known): ?string
    {
        $code = is_scalar($value) ? strtoupper(trim((string) $value)) : '';
        return isset($known[$code]) || in_array($code, StockItemIntrastatValidator::NON_ISO_ORIGIN_CODES, true) ? $code : null;
    }

    /** Dvoupísmenné kódy z řádků, které zná číselník zemí. @return array<string,true> */
    private function knownOriginCountries(array $items): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            static fn (mixed $it): string => is_array($it) && is_scalar($it['intrastat_country_of_origin'] ?? null)
                ? strtoupper(trim((string) $it['intrastat_country_of_origin'])) : '',
            $items,
        ), static fn (string $c): bool => preg_match('/^[A-Z]{2}$/D', $c) === 1)));
        if ($codes === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare('SELECT iso2 FROM countries WHERE iso2 IN (' . implode(',', array_fill(0, count($codes), '?')) . ')');
        $stmt->execute($codes);
        return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
    }

    /** Kód zboží z řádku: oříznutý, prázdný nebo delší než sloupec je NULL (zkrácený by se mohl shodovat s jinou kartou). */
    private static function itemCode(mixed $value): ?string
    {
        $code = is_scalar($value) ? trim((string) $value) : '';
        return $code === '' || mb_strlen($code) > 80 ? null : $code;
    }

    /** EAN z řádku: platný tvar i kontrolní číslice, jinak NULL (špatně přečtený kód se neuloží). */
    private static function itemEan(mixed $value): ?string
    {
        return is_scalar($value) ? PohodaStock::ean((string) $value) : null;
    }

    /**
     * Doplní hlavičkovou klasifikaci z řádků, pokud na hlavičce žádná není.
     *
     * Kód na řádcích derivuje {@see defaultClassificationCode()} (zná zemi dodavatele,
     * plátcovství tenanta i povahu plnění), takže hlavička ho jen přebírá — nikdy
     * nerozhoduje sama. Dřív ji dopočítával VatClassificationDefaulter, který zemi
     * dodavatele nezná: doklad v tuzemském režimu přenesené povinnosti (§ 92e stavební
     * práce, 21 %) tak dostal '24e' → ř. 5 + KH A.2 (služba z EU) místo ř. 10 + KH B.1.
     *
     * Bere kód s největším součtem |total_with_vat| — u dokladu s víc kódy je hlavička
     * jen orientační, rozhoduje řádek (výkazy čtou COALESCE(položka, hlavička)).
     * Řádky BEZ kódu se do volby nepočítají, ale prázdná hlavička je legitimní výsledek:
     * u plnění mimo předmět daně (§ 5 odst. 4) i u osvobozeného tuzemského plnění
     * se kód nepřiřazuje záměrně.
     */
    public function syncHeaderClassificationFromItems(int $purchaseInvoiceId, int $supplierId): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT pii.vat_classification_code AS code,
                    SUM(ABS(COALESCE(pii.total_with_vat, 0))) AS weight
               FROM purchase_invoice_items pii
               JOIN purchase_invoices pi ON pi.id = pii.purchase_invoice_id
              WHERE pii.purchase_invoice_id = ?
                AND pi.supplier_id = ?
                AND pii.vat_classification_code IS NOT NULL
           GROUP BY pii.vat_classification_code
           ORDER BY weight DESC, code ASC
              LIMIT 1'
        );
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $code = $stmt->fetchColumn();
        if ($code === false) {
            return;
        }
        $pdo->prepare(
            'UPDATE purchase_invoices
                SET vat_classification_code = ?
              WHERE id = ? AND supplier_id = ?
                AND (vat_classification_code IS NULL OR vat_classification_code = "")'
        )->execute([(string) $code, $purchaseInvoiceId, $supplierId]);
    }

    /**
     * Zafixuje exchange_rate + date + source. NULL rate = vyresetovat.
     */
    public function setExchangeRate(int $id, ?float $rate, ?string $rateDate, string $source, int $supplierId): void
    {
        $taxHeader = $this->sourceTaxHeader($id, $supplierId);
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices
                          SET exchange_rate = ?, exchange_rate_date = ?, exchange_rate_source = ?
                        WHERE id = ? AND supplier_id = ?')
            ->execute([$rate, $rateDate, ExchangeRateSources::normalize($source), $id, $supplierId]);
        $this->dropSourceTaxIfHeaderChanged($id, $supplierId, $taxHeader);
    }

    /** Sloupce položky s daní v Kč ze zdroje převodu ({@see VatLedgerService}: `import_tax_*`, `import_projection_vat_czk`). */
    public const SOURCE_TAX_COLUMNS = ['import_tax_base_czk', 'import_tax_vat_czk', 'import_projection_vat_czk', 'import_tax_excluded'];

    /**
     * Údaje hlavičky, ze kterých se počítá základ a daň položek v Kč. Daň v Kč ze zdroje
     * převodu (ABRA, POHODA - samovyměření kurzem ke dni plnění) platí jen pro ně; změna
     * měny, kurzu, režimu přenesení nebo cen s DPH ji zneplatní.
     *
     * @return ?array<string,string>
     */
    private function sourceTaxHeader(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT currency_id, exchange_rate, reverse_charge, prices_include_vat FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : array_map(static fn (mixed $v): string => (string) $v, $row);
    }

    /** Změnila-li se hlavička ({@see sourceTaxHeader()}), daň v Kč ze zdroje převodu položky ztrácí. */
    private function dropSourceTaxIfHeaderChanged(int $id, int $supplierId, ?array $before): void
    {
        if ($before === null || $this->sourceTaxHeader($id, $supplierId) === $before) {
            return;
        }
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_items i JOIN purchase_invoices pi ON pi.id = i.purchase_invoice_id AND pi.supplier_id = ?
                SET i.import_tax_base_czk = NULL, i.import_tax_vat_czk = NULL, i.import_projection_vat_czk = NULL, i.import_tax_excluded = 0
              WHERE i.purchase_invoice_id = ?'
        )->execute([$supplierId, $id]);
    }

    /**
     * Je měna dokladu koruna? Rozhoduje o tom, jestli se kurz vůbec smí uložit
     * (viz createDraft/updateDraft). Výsledek cachujeme per instanci — měny se
     * v průběhu requestu nemění.
     */
    private function isCzkCurrency(mixed $currencyId): bool
    {
        $cid = (int) ($currencyId ?? 0);
        if ($cid <= 0) {
            return false;
        }
        if (!array_key_exists($cid, $this->czkCurrencyCache)) {
            $stmt = $this->db->pdo()->prepare('SELECT code FROM currencies WHERE id = ?');
            $stmt->execute([$cid]);
            $this->czkCurrencyCache[$cid] = strtoupper((string) ($stmt->fetchColumn() ?: '')) === 'CZK';
        }

        return $this->czkCurrencyCache[$cid];
    }

    public function hasCashReceipt(int $supplierId, int $id): bool
    {
        $pdo = $this->db->pdo();
        $check = $pdo->prepare(
            "SELECT 1 FROM purchase_cash_intake WHERE supplier_id = ? AND purchase_invoice_id = ? AND action = 'receipt'"
            . ($pdo->inTransaction() ? ' FOR UPDATE' : '')
        );
        $check->execute([$supplierId, $id]);
        return (bool) $check->fetchColumn();
    }

    /**
     * Status transition. Volající ověří povolené přechody (state machine).
     * Side-efekty (timestamp pole) tady — booked_at, paid_at, cancelled_at.
     *
     * @param bool $requireUnbooked Optimistický zámek (Epic F6, L1): UPDATE podmíněný
     *                              `booked_at IS NULL`. Vrací false, když doklad mezitím
     *                              někdo zaúčtoval (guard-check → zápis TOCTOU okno).
     */
    public function setStatus(int $id, string $newStatus, int $supplierId, ?string $paidDate = null, ?int $bookedBy = null, bool $requireUnbooked = false): bool
    {
        if ($newStatus === 'received' && !$this->db->pdo()->inTransaction()) {
            // Odemykání musí sdílet transakci s current-read kontrolou předpisu.
            return \MyInvoice\Infrastructure\Database\TransactionFailure::retrying($this->db->pdo(), fn (): bool =>
                (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(
                    fn (): bool => $this->setStatus($id, $newStatus, $supplierId, $paidDate, $bookedBy, $requireUnbooked),
                ),
            );
        }
        if (!in_array($newStatus, ['draft', 'received', 'booked', 'paid', 'cancelled'], true)) {
            throw new \InvalidArgumentException("Invalid status: $newStatus");
        }

        $wasDraft = false;
        $wasCancelled = false;
        if ($newStatus === 'received') {
            $lock = $this->db->pdo()->prepare('SELECT status, booked_at FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$supplierId, $id]);
            $current = $lock->fetch(\PDO::FETCH_ASSOC);
            if (($current['status'] ?? null) === 'cancelled' && $this->hasCashReceipt($supplierId, $id)) {
                return false;
            }
            $wasDraft = ($current['status'] ?? null) === 'draft';
            $wasCancelled = ($current['status'] ?? null) === 'cancelled';
            if ($wasDraft && (!$requireUnbooked || $current['booked_at'] === null)) {
                $this->procurementMatching->consume($supplierId, $id);
            }
        }

        $sets = ['status = ?'];
        $params = [$newStatus];

        if ($newStatus === 'booked') {
            $sets[] = 'booked_at = NOW()';
            // Epic F6: kdo zaúčtoval (zámek pro roli client) — nepřepisuj dřívějšího autora.
            $sets[] = 'booked_by = COALESCE(booked_by, ?)';
            $params[] = $bookedBy;
        } elseif ($newStatus === 'paid') {
            $sets[] = 'paid_at = ?';
            $params[] = $paidDate ?? date('Y-m-d');
        } elseif ($newStatus === 'cancelled') {
            array_unshift($sets, "flow_cancelled_draft = IF(status = 'draft', 1, 0)");
            $sets[] = 'cancelled_at = NOW()';
        } elseif ($newStatus === 'received') {
            // Reverse transition (paid→received / cancelled→received) — vyčisti timestamp
            // odpovídajícího "exit" stavu, aby data byla konzistentní.
            $sets[] = 'paid_at = NULL';
            $sets[] = 'cancelled_at = NULL';
            // Epic F6: návrat do received odemyká omylem zabookovanou PF (unbook endpoint
            // pro PF neexistuje) — ale jen bez aktivního posted zápisu; s ním zámek drží
            // deník (stejná still_posted sémantika jako BookInvoiceAction::unbook /
            // JournalAction::unlockSourceAfterReverse — nejdřív reverse).
            if (!$this->hasActivePostedEntry($id, $supplierId)) {
                $sets[] = 'booked_at = NULL';
                $sets[] = 'booked_by = NULL';
            }
        }

        $params[] = $id;
        $params[] = $supplierId;

        $sql = 'UPDATE purchase_invoices SET ' . implode(', ', $sets)
             . ' WHERE id = ? AND supplier_id = ?'
             . ($requireUnbooked ? ' AND booked_at IS NULL' : '')
             . ($newStatus === 'cancelled' ? " AND status <> 'cancelled'" : '');
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        if (in_array($newStatus, ['received', 'booked'], true) && $stmt->rowCount() > 0) {
            (new \MyInvoice\Service\PurchaseInvoice\AdvanceCoveredPaidStatus($this->db))->expirePaidDecision($supplierId, $id);
        }
        if ($wasCancelled && $stmt->rowCount() > 0) {
            (new LinkedAdvanceAmount($this->db))->onRestored($supplierId, $id);
        }

        if ($wasDraft && $stmt->rowCount() > 0) {
            WebhookEvents::enqueue($this->db->pdo(), $supplierId, WebhookEvents::PURCHASE_RECEIVED, ['purchase_invoice_id' => $id]);
            (new \MyInvoice\Service\PurchaseInvoice\PurchaseReceivedPaymentStatus($this->db))
                ->afterDraftReceived($supplierId, $id);
        }

        // State machine nezná no-op přechod (status se vždy mění), takže rowCount 0
        // při requireUnbooked = booked_at podmínka nesedla → doklad mezitím zaúčtován.
        return (!$requireUnbooked && $newStatus !== 'cancelled') || $stmt->rowCount() > 0;
    }

    /** Aktivní posted zápis k PF (posted_at NOT NULL, reversed_by NULL) — drží zámek. */
    private function hasActivePostedEntry(int $id, int $supplierId): bool
    {
        // Bez zámku období: příjem konceptu PF nesmí čekat na běžící uzávěrku.
        return (new \MyInvoice\Service\Accounting\DocumentPostingGroup($this->db))
            ->hasActive($supplierId, 'purchase_invoice', $id);
    }

    /**
     * Propojí finální fakturu ($finalId) se zálohou ($advanceId). Vazba se ukládá
     * NA FINÁLNÍ fakturu (advance_purchase_invoice_id), 1:1 (UNIQUE index).
     *
     * Validace: oba doklady patří tenantovi, $advanceId je advance, $finalId NENÍ
     * advance, a oba mají stejného dodavatele. Pokud finální nemá vyplněnou zálohu
     * (advance_paid_amount = 0), doplní ji = total_with_vat zálohy, aby amount_to_pay
     * ukázal zbývající úhradu. Návrh AI (advance_link_suggested_id) se zároveň vyčistí.
     *
     * @throws \RuntimeException při porušení validace
     */
    public function linkAdvance(int $finalId, int $advanceId, int $supplierId): void
    {
        if ($finalId === $advanceId) {
            throw new \RuntimeException('Nelze propojit doklad sám se sebou.');
        }
        // Vazba přiřadí záloze celou stranu čerpání faktury na 314; nesmí se potkat
        // s čerpáním po dvojicích (purchase_advance_deductions). Zámky dokladů jako čerpání.
        $pdo = $this->db->pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) $pdo->beginTransaction();
        try {
            AdvanceDeductionRepository::assertLinkAllowed($pdo, $supplierId, 'purchase_invoice', $finalId, $advanceId);
            $this->linkAdvanceLocked($finalId, $advanceId, $supplierId);
            if ($ownTx) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function linkAdvanceLocked(int $finalId, int $advanceId, int $supplierId): void
    {
        $final   = $this->find($finalId, $supplierId);
        $advance = $this->find($advanceId, $supplierId);
        if ($final === null || $advance === null) {
            throw new \RuntimeException('Doklad nenalezen.');
        }
        // Vyúčtovat lze zálohovou fakturu, ale i SAMOSTATNÝ daňový doklad k platbě.
        //
        // U nákupu zaplaceného kartou žádná zálohová faktura nevzniká: prodejce vystaví
        // rovnou „daňový doklad ke dni přijaté úplaty" (§ 28/8 ZDPH) a fakturu na zboží
        // pošle až s dodáním. Ten doklad zálohovou fakturu NAHRAZUJE — visí na 314 a
        // uplatňuje se z něj odpočet. Dokud šlo propojit jen `advance`, neměl uživatel
        // konečnou fakturu čím spárovat: 314 zůstalo nevypořádané a hrozilo, že se DPH
        // uplatní podruhé, protože nic nedrželo informaci, že už byla nárokována.
        //
        // DDKP navázaný na zálohovou fakturu se propojuje PŘES NI, ne přímo — jinak by
        // se tatáž záloha dala vyúčtovat dvakrát (jednou přes zálohu, jednou přes DDKP).
        $advanceKind = (string) ($advance['document_kind'] ?? '');
        $advanceIsStandaloneDdkp = $advanceKind === 'tax_document'
            && ($advance['parent_purchase_invoice_id'] ?? null) === null;
        if ($advanceKind !== 'advance' && !$advanceIsStandaloneDdkp) {
            throw new \RuntimeException($advanceKind === 'tax_document'
                ? 'Tenhle daňový doklad k platbě patří k zálohové faktuře — propoj konečnou fakturu s ní.'
                : 'Propojit lze jen se zálohovou fakturou nebo se samostatným daňovým dokladem k platbě.');
        }
        if (in_array((string) ($final['document_kind'] ?? ''), ['advance', 'tax_document'], true)) {
            throw new \RuntimeException('Zálohu nelze vyúčtovávat jinou zálohou ani daňovým dokladem k platbě.');
        }
        // Zúčtování 321 MD / 314 D nese jen zápis faktury; účtence ani dobropisu by záloha zůstala na 314 otevřená.
        if ((string) ($final['document_kind'] ?? 'invoice') !== 'invoice') {
            throw new \RuntimeException('Zálohu vyúčtovává jen faktura. Změňte druh dokladu na fakturu a propojení zopakujte.');
        }
        if ((int) $final['vendor_id'] !== (int) $advance['vendor_id']) {
            throw new \RuntimeException('Záloha i finální faktura musí být od stejného dodavatele.');
        }
        if (($advance['status'] ?? '') === 'cancelled') {
            throw new \RuntimeException('Stornovanou zálohovou fakturu nelze propojit.');
        }
        if ((int) $final['currency_id'] !== (int) $advance['currency_id']) {
            throw new \RuntimeException('Záloha i finální faktura musí být ve stejné měně.');
        }
        // Hlavičkou vyúčtovává zálohu jen jedna faktura (uq_pi_advance_link); další ji čerpá
        // ze zbytku přes PurchaseAdvanceLinks::append(). Bez téhle kontroly by uživatel
        // dostal syrovou chybu unikátního klíče.
        $taken = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices WHERE supplier_id = ? AND advance_purchase_invoice_id = ? AND id <> ? LIMIT 1'
        );
        $taken->execute([$supplierId, $advanceId, $finalId]);
        if ($taken->fetchColumn() !== false) {
            throw new \RuntimeException('Záloha je už vyúčtovaná jinou fakturou. Další faktura ji čerpá jen ze zbytku, navažte ji v detailu faktury tlačítkem Spárovat se zálohou.');
        }

        $advanceTotal = (new LinkedAdvanceAmount($this->db))
            ->forFinal($supplierId, $advance, (float) $final['total_with_vat'], $finalId);
        (new LinkedAdvanceAmount($this->db))->setHeaderLink($supplierId, $finalId, $advanceId, $advanceTotal);
    }

    /** Viz {@see \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount::paidAdvanceAmount()}. */
    private function paidAdvanceAmount(int $advanceId, int $supplierId): float
    {
        return (new \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount($this->db))->paidAdvanceAmount($advanceId, $supplierId);
    }

    /**
     * Zruší propojení finální faktury se zálohou (advance_paid_amount ponecháme — ruční korekce).
     *
     * Zaúčtovaný doklad rozpojit NELZE. Zúčtování zálohy se do zápisu promítá právě
     * podle téhle vazby (PostingService::appendAdvanceSettlementPurchase přidává
     * 321 MD / 314 D). Po rozpojení by v deníku zůstaly řádky odkazující na vazbu,
     * která už neexistuje, a re-post by vygeneroval jiný zápis — doklad a deník by
     * se rozešly. Zrcadlo guardu na vydané větvi
     * ({@see InvoiceRepository::unlinkAdvance}, kde se stejně chrání finál
     * s odpočtovými řádky § 37a).
     *
     * @throws \RuntimeException když je doklad zaúčtovaný
     */
    public function unlinkAdvance(int $finalId, int $supplierId, ?int $advanceId = null): void
    {
        // Faktura s víc zálohami: vazbu nesou řádky čerpání, odpojí je vlastník vazby.
        if ((new PurchaseAdvanceLinks($this->db))->unlinkDocument($supplierId, $finalId, $advanceId)) {
            return;
        }
        if ($advanceId !== null) {
            $q = $this->db->pdo()->prepare('SELECT advance_purchase_invoice_id FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
            $q->execute([$finalId, $supplierId]);
            $current = $q->fetchColumn();
            if ($current === false || $current === null || (int) $current !== $advanceId) {
                throw new \RuntimeException('Faktura tuto zálohu nevyúčtovává.');
            }
        }
        if ($this->hasActivePostedEntry($finalId, $supplierId)) {
            throw new \RuntimeException(
                'Zaúčtovanou fakturu nelze odpojit od zálohy — zúčtování zálohy je součástí '
                . 'účetního zápisu. Nejdřív zápis stornuj, teprve pak vazbu zruš.'
            );
        }

        // Odpočet v hlavičce, který doplnilo propojení (stejný výpočet jako linkAdvance), se vrátí
        // na 0, jinak by faktura bez vazby dál vypadala jako uhrazená zálohou. Ruční korekce
        // (jiná částka) zůstává. Shodně s vydanou stranou (InvoiceRepository::unlinkAdvance).
        $final = $this->find($finalId, $supplierId);
        $linkedId = (int) ($final['advance_purchase_invoice_id'] ?? 0);
        $reset = false;
        if ($final !== null && $linkedId > 0 && (float) ($final['advance_paid_amount'] ?? 0) > 0) {
            $adv = $this->db->pdo()->prepare(
                "SELECT a.id, a.status, a.total_with_vat, a.paid_amount_invoice_ccy, f.advance_paid_amount_source
                   FROM purchase_invoices a JOIN purchase_invoices f ON f.id = ? AND f.supplier_id = a.supplier_id
                  WHERE a.id = ? AND a.supplier_id = ?"
            );
            $adv->execute([$finalId, $linkedId, $supplierId]);
            $advance = $adv->fetch(PDO::FETCH_ASSOC);
            if ($advance !== false) {
                $linked = (new \MyInvoice\Service\PurchaseInvoice\LinkedAdvanceAmount($this->db))
                    ->forFinal($supplierId, $advance, (float) $final['total_with_vat'], $finalId);
                // Částka s původem `linked` je z propojení vždy, i když ji dnešní výpočet dá jinou
                // (převzatý zápis, který ji omezoval, už je stornovaný).
                $reset = $advance['advance_paid_amount_source'] === 'linked'
                    || ($advance['advance_paid_amount_source'] === null && $linked > 0 && abs((float) $final['advance_paid_amount'] - $linked) < 0.005);
            }
        }

        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices
                          SET advance_purchase_invoice_id = NULL'
                . ($reset ? ', advance_paid_amount = 0' : '') . '
                        WHERE id = ? AND supplier_id = ?')
            ->execute([$finalId, $supplierId]);
    }

    /** Uloží AI návrh propojení se zálohou (suggest & confirm) — neaplikuje vazbu. */
    public function suggestAdvanceLink(int $finalId, int $advanceId, int $supplierId): void
    {
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices
                          SET advance_link_suggested_id = ?
                        WHERE id = ? AND supplier_id = ? AND advance_purchase_invoice_id IS NULL')
            ->execute([$advanceId, $finalId, $supplierId]);
    }

    /** Zahodí AI návrh propojení. */
    public function dismissAdvanceSuggestion(int $finalId, int $supplierId): void
    {
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices
                          SET advance_link_suggested_id = NULL
                        WHERE id = ? AND supplier_id = ?')
            ->execute([$finalId, $supplierId]);
    }

    /**
     * Kandidáti k propojení: nespárované zálohy (document_kind='advance') stejného
     * dodavatele jako finální faktura $finalId, které ještě nejsou navázané na žádnou
     * finální fakturu. Seřazené od nejnovějších.
     *
     * @return list<array<string,mixed>>
     */
    public function advanceCandidates(int $finalId, int $supplierId): array
    {
        $final = $this->find($finalId, $supplierId);
        if ($final === null || (string) ($final['document_kind'] ?? 'invoice') !== 'invoice') return [];
        return $this->advanceCandidatesFor(
            (int) $final['vendor_id'], (int) $final['currency_id'], (float) $final['total_with_vat'], $supplierId, $finalId,
        );
    }

    /**
     * Jádro {@see advanceCandidates()} pro doklad, který ještě nemusí být uložený (editor
     * nové konečné faktury): dodavatel, měna a částka z formuláře, `$excludeId` = doklad sám.
     *
     * Nabízí zálohové faktury a samostatné DDKP (nákup kartou) s kladnou částkou:
     *   - zálohovou fakturu, dokud z ní něco zbývá, i když ji už čerpá jiná faktura,
     *     převod nebo saldokonto ({@see PurchaseAdvanceDraw}),
     *   - samostatný DDKP jen tehdy, když ho ještě nic nevyúčtovalo a dodavatel nemá
     *     zálohovou fakturu bez DDKP na stejnou částku: takový DDKP k ní patří (převod
     *     z účetního programu ho nemusel navázat) a faktura vyúčtuje zálohu, ne DDKP zvlášť.
     *     Jinak by šla tatáž záloha odečíst dvakrát,
     *   - opravný (záporný) DDKP ani zálohu s nulovou či zápornou částkou nikdy: nejde o úhradu,
     *     kterou by konečná faktura mohla odečíst.
     * Každý kandidát nese druh dokladu, způsob odpočtu (`deduction_mode`: `tax_document` =
     * řádky podle DDKP, `opening` = řádek s DPH u zálohy z počátečních stavů, `header` =
     * uhrazená záloha v hlavičce), čísla navázaných DDKP a zbytek k čerpání (`remaining`;
     * null u zálohy odečítané hlavičkou, kterou zatím nic nečerpá). `source_draw_unverified` =
     * zbytek nezahrnuje odpočet ze zdroje převodu, jehož výši zápis nedokládá.
     *
     * @return list<array<string,mixed>>
     */
    public function advanceCandidatesFor(int $vendorId, int $currencyId, float $totalWithVat, int $supplierId, int $excludeId = 0): array
    {
        // Řazení: nejdřív stejná měna, pak nejbližší HRUBÁ částka (total_with_vat) k
        // finální faktuře — záloha bývá ve výši celé/části faktury. Porovnáváme proti
        // total_with_vat (před odečtem zálohy), NE amount_to_pay (to bývá 0, když je
        // faktura už uhrazená zálohou). Nakonec nejnovější.
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                    pi.status, pi.issue_date, pi.total_with_vat, pi.paid_amount_invoice_ccy, cur.code AS currency,
                    " . AdvanceSettledSql::purchase('pi') . " AS partially_drawn,
                    " . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction::advanceHasTaxDocumentSql('pi') . " AS has_tax_document,
                    " . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction::advanceFromOpeningSql('pi') . " AS opening_balance,
                    (SELECT GROUP_CONCAT(COALESCE(NULLIF(td.vendor_invoice_number, ''), NULLIF(td.varsymbol, ''), CONCAT('#', td.id))
                                         ORDER BY td.issue_date, td.id SEPARATOR ', ')
                       FROM purchase_invoices td
                      WHERE td.supplier_id = pi.supplier_id AND td.parent_purchase_invoice_id = pi.id
                        AND td.document_kind = 'tax_document' AND td.status NOT IN ('draft', 'cancelled')) AS tax_document_numbers
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.vendor_id = ?
                AND " . self::advanceCandidateSql('pi') . "
                AND pi.id <> ?
              ORDER BY (pi.currency_id = ?) DESC,
                       ABS(pi.total_with_vat - ?) ASC,
                       pi.issue_date DESC, pi.id DESC
              LIMIT 50"
        );
        $stmt->execute([$supplierId, $vendorId, $excludeId, $currencyId, $totalWithVat]);
        $draws = new PurchaseAdvanceDraw($this->db);
        $deduction = new \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction($this->db);
        $own = $excludeId > 0 ? (new PurchaseAdvanceLinks($this->db))->advanceIds($supplierId, $excludeId) : [];
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (in_array((int) $r['id'], $own, true)) {
                continue;
            }
            $mode = (int) $r['has_tax_document'] === 1 ? 'tax_document' : ((int) $r['opening_balance'] === 1 ? 'opening' : 'header');
            // Zbytek zálohy u zálohy, kterou už čerpá jiná faktura, a u zálohy odečítané
            // řádky (DDKP, počáteční stavy); nezaplacenou nevyúčtovanou zálohu odečítanou
            // hlavičkou lze navázat i předem.
            $remaining = null;
            $unverified = false;
            if ((int) $r['partially_drawn'] === 1) {
                ['remaining' => $remaining, 'shareable' => $shareable, 'source_draw_unverified' => $unverified] = $draws->balance($supplierId, $r, $excludeId);
                if ($remaining <= 0.005 || !$shareable) {
                    continue;
                }
            } elseif ($mode !== 'header') {
                $remaining = $deduction->deductionTotal($supplierId, (int) $r['id']);
            }
            $out[] = [
                'id'                    => (int) $r['id'],
                'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
                'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
                'document_kind'         => (string) $r['document_kind'],
                'status'                => (string) $r['status'],
                'issue_date'            => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
                'total_with_vat'        => (float) $r['total_with_vat'],
                'currency'              => (string) $r['currency'],
                'remaining'             => $remaining,
                'source_draw_unverified' => $unverified,
                'deduction_mode'        => $mode,
                'opening_reason'        => $mode === 'opening' ? $deduction->openingAdvanceReason($supplierId, (int) $r['id']) : null,
                'tax_document_numbers'  => $r['tax_document_numbers'] !== null && (string) $r['document_kind'] === 'advance'
                    ? (string) $r['tax_document_numbers'] : null,
            ];
        }
        return $out;
    }

    /**
     * Doklad `$alias` lze nabídnout konečné faktuře k odečtení zálohy ({@see advanceCandidatesFor()}):
     *   - zálohová faktura s kladnou částkou, dokud ji lze čerpat ({@see PurchaseAdvanceDraw::drawableSql()}),
     *   - SAMOSTATNÝ daňový doklad k platbě s kladnou částkou: u nákupu placeného kartou je
     *     jedinou zálohou, která existuje. DDKP patřící k zálohové faktuře se nabízet nesmí
     *     (vyúčtuje se přes ni), stejně jako samostatný DDKP, ke kterému má dodavatel zálohovou
     *     fakturu bez DDKP na stejnou částku vystavenou nejpozději v den DDKP: patří k ní,
     *     jen ho převod nenavázal. Jinak by šla tatáž záloha vyúčtovat dvakrát.
     * Opravný (záporný) DDKP ani záloha s nulovou částkou nejsou úhrada k odečtení.
     */
    public static function advanceCandidateSql(string $alias): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
        return "({$alias}.total_with_vat > 0 AND {$alias}.status != 'cancelled'
                 AND ({$alias}.document_kind = 'advance'
                      OR ({$alias}.document_kind = 'tax_document' AND {$alias}.parent_purchase_invoice_id IS NULL
                          AND NOT EXISTS (SELECT 1 FROM purchase_invoices own_adv
                                           WHERE own_adv.supplier_id = {$alias}.supplier_id AND own_adv.vendor_id = {$alias}.vendor_id
                                             AND own_adv.document_kind = 'advance' AND own_adv.currency_id = {$alias}.currency_id
                                             AND own_adv.status NOT IN ('draft', 'cancelled')
                                             AND own_adv.issue_date <= {$alias}.issue_date
                                             AND ABS(own_adv.total_with_vat - {$alias}.total_with_vat) < 0.005
                                             AND NOT " . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction::advanceHasTaxDocumentSql('own_adv') . ")))
                 -- Záloha už čerpaná jinou fakturou se nabízí, dokud z ní něco zbývá (PurchaseAdvanceDraw).
                 AND " . PurchaseAdvanceDraw::drawableSql($alias) . ')';
    }

    /**
     * Opačný směr párování — z detailu zálohy ($advanceId) nabídne nepropojené finální
     * faktury (document_kind = 'invoice', bez advance_purchase_invoice_id) stejného
     * dodavatele. Vlastní propojení proběhne přes linkAdvance($finalId, $advanceId).
     * Řazení: stejná měna → nejbližší hrubá částka → nejnovější.
     *
     * @return list<array<string,mixed>>
     */
    public function settlementCandidates(int $advanceId, int $supplierId): array
    {
        $advance = $this->find($advanceId, $supplierId);
        if ($advance === null) return [];
        return $this->settlementCandidatesFor(
            $advanceId, (int) $advance['vendor_id'], (int) $advance['currency_id'],
            (float) $advance['total_with_vat'], $supplierId,
        );
    }

    /**
     * Jádro {@see settlementCandidates()} bez volání find() — používá i unsettled_notice
     * v {@see find()} samotném, kde by volání settlementCandidates($id, ...) rekurzivně
     * zavolalo find($id, ...) znovu (nekonečná rekurze). Volající si vendor/currency/total
     * nese v ruce (buď z už načteného řádku, nebo z find() ve veřejné metodě výše).
     *
     * @return list<array<string,mixed>>
     */
    private function settlementCandidatesFor(int $advanceId, int $vendorId, int $currencyId, float $totalWithVat, int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                    pi.status, pi.issue_date, pi.total_with_vat, pi.total_vat, cur.code AS currency
               FROM purchase_invoices pi
               JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND pi.vendor_id = ?
                AND pi.document_kind = 'invoice'
                AND pi.status != 'cancelled'
                AND pi.advance_purchase_invoice_id IS NULL
                AND pi.id <> ?
                -- Faktura, která už čerpá zálohu v saldokontu, se vazbou nepáruje (linkAdvance ji odmítne).
                AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions pad
                                 WHERE pad.supplier_id = pi.supplier_id AND pad.final_invoice_id = pi.id)
              ORDER BY (pi.currency_id = ?) DESC,
                       ABS(pi.total_with_vat - ?) ASC,
                       pi.issue_date DESC, pi.id DESC
              LIMIT 50"
        );
        $stmt->execute([$supplierId, $vendorId, $advanceId, $currencyId, $totalWithVat]);
        return array_map(fn (array $r) => [
            'id'                    => (int) $r['id'],
            'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
            'document_kind'         => (string) $r['document_kind'],
            'status'                => (string) $r['status'],
            'issue_date'            => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat'        => (float) $r['total_with_vat'],
            'total_vat'             => (float) $r['total_vat'],
            'currency'              => (string) $r['currency'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Rychlé hledání přijatých faktur podle čísla dokladu (naše varsymbol nebo číslo
     * dodavatele) pro globální search box. Malý limit (dropdown).
     *
     * @return list<array{id:int, varsymbol:?string, vendor_invoice_number:?string,
     *   document_kind:?string, status:string, issue_date:?string, total_with_vat:float,
     *   currency:string, company_name:string}>
     */
    public function searchQuick(string $q, int $supplierId, int $limit = 6): array
    {
        $q = trim($q);
        if ($q === '') return [];
        $esc = addcslashes($q, '%_\\');
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                    pi.status, pi.issue_date, pi.total_with_vat,
                    COALESCE(cur.code, 'CZK') AS currency, c.company_name
               FROM purchase_invoices pi
               JOIN clients c ON c.id = pi.vendor_id
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              WHERE pi.supplier_id = ?
                AND (pi.varsymbol LIKE ? OR pi.vendor_invoice_number LIKE ?)
              ORDER BY pi.issue_date DESC, pi.id DESC
              LIMIT " . (int) $limit
        );
        $stmt->execute([$supplierId, '%' . $esc . '%', '%' . $esc . '%']);
        return array_map(static fn (array $r) => [
            'id'                    => (int) $r['id'],
            'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
            'document_kind'         => $r['document_kind'] !== null ? (string) $r['document_kind'] : null,
            'status'                => (string) $r['status'],
            'issue_date'            => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat'        => (float) $r['total_with_vat'],
            'currency'              => (string) $r['currency'],
            'company_name'          => (string) $r['company_name'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Rychlé hledání přijatých faktur ve více firmách naráz, když je aktivní firma
     * nenašla. O tom, zda smí uživatel výsledek firmy vidět, rozhoduje VOLAJÍCÍ.
     *
     * Naše číslo i číslo dodavatele se porovnávají od začátku, aby obě větve šly po
     * indexech (supplier_id, varsymbol) a (supplier_id, vendor_invoice_number).
     *
     * @param list<int> $supplierIds
     * @return list<array{id:int, supplier_id:int, varsymbol:?string, vendor_invoice_number:?string,
     *   document_kind:?string, status:string, issue_date:?string, total_with_vat:float,
     *   currency:string, company_name:string}>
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
            "SELECT pi.id, pi.supplier_id, pi.varsymbol, pi.vendor_invoice_number, pi.document_kind,
                    pi.status, pi.issue_date, pi.total_with_vat,
                    COALESCE(cur.code, 'CZK') AS currency, c.company_name
               FROM (
                     (SELECT id FROM purchase_invoices WHERE supplier_id IN ($in) AND varsymbol LIKE ? LIMIT $limit)
                     UNION
                     (SELECT id FROM purchase_invoices WHERE supplier_id IN ($in) AND vendor_invoice_number LIKE ? LIMIT $limit)
                    ) hit
               JOIN purchase_invoices pi ON pi.id = hit.id
               JOIN clients c ON c.id = pi.vendor_id
          LEFT JOIN currencies cur ON cur.id = pi.currency_id
              ORDER BY pi.issue_date DESC, pi.id DESC
              LIMIT $limit"
        );
        $stmt->execute([...$supplierIds, $prefix, ...$supplierIds, $prefix]);
        return array_map(static fn (array $r) => [
            'id'                    => (int) $r['id'],
            'supplier_id'           => (int) $r['supplier_id'],
            'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
            'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
            'document_kind'         => $r['document_kind'] !== null ? (string) $r['document_kind'] : null,
            'status'                => (string) $r['status'],
            'issue_date'            => $r['issue_date'] !== null ? (string) $r['issue_date'] : null,
            'total_with_vat'        => (float) $r['total_with_vat'],
            'currency'              => (string) $r['currency'],
            'company_name'          => (string) $r['company_name'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Najde nespárovanou zálohu (advance) téhož dodavatele, jejíž číslo dokladu nebo
     * variabilní symbol odpovídá odkazu z faktury (např. "zaplaceno zálohou č. X").
     * Porovnává bez mezer (variabilní symbol může být na dokladu rozdělený). Vrací
     * id pro AI návrh propojení, nebo null. Konzervativní (přesná shoda) — návrh
     * uživatel stejně potvrzuje.
     */
    public function findAdvanceByReference(int $supplierId, int $vendorId, string $reference): ?int
    {
        $norm = preg_replace('/\s+/', '', trim($reference)) ?? '';
        if ($norm === '') return null;
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id FROM purchase_invoices pi
              WHERE pi.supplier_id = ? AND pi.vendor_id = ?
                AND pi.document_kind = 'advance'
                AND pi.status != 'cancelled'
                AND (REPLACE(COALESCE(pi.vendor_invoice_number,''), ' ', '') = ?
                  OR REPLACE(COALESCE(pi.varsymbol,''), ' ', '') = ?)
                AND NOT " . AdvanceSettledSql::purchase('pi') . "
              ORDER BY pi.issue_date DESC LIMIT 1"
        );
        $stmt->execute([$supplierId, $vendorId, $norm, $norm]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    /** Maximální počet pokusů přeskočit obsazené interní číslo (poslední pojistka). */
    private const MAX_VARSYMBOL_SKIP = 1000;

    /**
     * Vestavěná výchozí šablona interního čísla přijaté faktury (= dosavadní chování).
     * {PP}=daňový prefix, {YY}{MM}=období, {CCC}=čítač → např. PF2602001.
     */
    public const PURCHASE_DEFAULT_TEMPLATE = '{PP}{YY}{MM}{CCC}';

    /**
     * Vygeneruje další interní číslo přijaté faktury pro tenant + období dle
     * per-supplier šablony (supplier.purchase_invoice_number_format), nebo dle
     * vestavěného defaultu {PP}{YY}{MM}{CCC} (např. PF2602001). Atomicky inkrementuje
     * counter (INSERT … ON DUPLICATE KEY).
     *
     * Placeholdery šablony: {PP} daňový prefix (PF/PN/KU/KN/NU/NN), {YYYY}/{YY}/{MM}
     * datum, {C+} čítač (padding dle počtu C). Scope čítače plyne ze šablony: má-li
     * {MM} → měsíční řada, jinak {YYYY}/{YY} → roční, jinak jediná řada.
     *
     * Samoopravné (paralela k vydaným, #85/#103): když je counter pozadu za již
     * použitými čísly (ruční číslo „dopředu", import, úprava v DB), vygenerované
     * číslo nevezme — skočí za nejvyšší skutečně použité číslo dané řady a najde
     * první volné. Unique index `uq_pi_supplier_varsymbol` je definitivní pojistka.
     *
     * $period je YYYYMM (období data pro číslování, {@see PurchaseNumberingDate}); čítačový klíč se z něj odvodí dle scope.
     * $kind = typ dokladu; řadu (šablonu a klíč počítadla) určuje {@see PurchaseNumberSeries}.
     */
    public function nextVarsymbol(int $supplierId, ?string $period = null, string $prefix = 'PF', string $kind = 'invoice'): string
    {
        $period   = $period ?? date('Ym');
        $prefix   = preg_match('/^[A-Z]{2}$/', $prefix) ? $prefix : 'PF';
        ['key' => $seriesKey, 'template' => $template] = $this->purchaseSeries($supplierId, $kind);
        $counterPeriod = PurchaseNumberSeries::counterKey($seriesKey, $template, $period);

        // Stejná pojistka proti díře na konci řady jako u vydaných dokladů.
        $this->gapGuard?->clamp(
            'purchase_invoice_counters',
            ['supplier_id' => $supplierId, 'period' => $counterPeriod],
            fn (): int => $this->highestUsedPurchaseCounter($supplierId, $template, $period),
        );

        $n        = $this->bumpPurchaseCounter($supplierId, $counterPeriod);
        $rendered = $this->renderPurchaseNumber($template, $prefix, $period, $n);

        // Happy path: counter sedí, číslo je volné.
        if (!$this->purchaseVarsymbolExists($supplierId, $rendered)) {
            return $rendered;
        }

        // Counter pozadu → skoč rovnou za nejvyšší použité číslo řady, pak dolaď mezery.
        $highest = $this->highestUsedPurchaseCounter($supplierId, $template, $period);
        if ($highest >= $n) {
            $n        = $this->liftPurchaseCounterTo($supplierId, $counterPeriod, $highest + 1);
            $rendered = $this->renderPurchaseNumber($template, $prefix, $period, $n);
        }

        $attempts = 0;
        while ($this->purchaseVarsymbolExists($supplierId, $rendered)) {
            if (++$attempts > self::MAX_VARSYMBOL_SKIP) {
                throw new \RuntimeException(
                    'Nepodařilo se najít volné interní číslo přijaté faktury ani po '
                    . self::MAX_VARSYMBOL_SKIP . " pokusech (období {$period}). Zadej číslo ručně."
                );
            }
            $n        = $this->bumpPurchaseCounter($supplierId, $counterPeriod);
            $rendered = $this->renderPurchaseNumber($template, $prefix, $period, $n);
        }

        return $rendered;
    }

    /**
     * Řada přijatého dokladu daného typu (šablona + klíč řady), viz {@see PurchaseNumberSeries}.
     *
     * @return array{key: string, template: string}
     */
    public function purchaseSeries(int $supplierId, ?string $kind): array
    {
        return PurchaseNumberSeries::resolve($this->purchaseSeriesSettings($supplierId), $kind);
    }

    /** @return array<string,mixed> nastavení číslování přijatých dokladů firmy */
    public function purchaseSeriesSettings(int $supplierId): array
    {
        $cols = implode(', ', PurchaseNumberSeries::supplierColumns());
        $stmt = $this->db->pdo()->prepare("SELECT {$cols} FROM supplier WHERE id = ? LIMIT 1");
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : [];
    }

    private function renderPurchaseNumber(string $template, string $prefix, string $period, int $counter): string
    {
        return PurchaseNumberSeries::render($template, $prefix, $period, $counter);
    }

    /** Atomický increment counteru období; vrací novou hodnotu (≥1). */
    private function bumpPurchaseCounter(int $supplierId, string $period): int
    {
        $pdo = $this->db->pdo();
        // LAST_INSERT_ID(expr) vrátí nově nastavenou hodnotu i při UPDATE větvi (MariaDB).
        $pdo->prepare(
            'INSERT INTO purchase_invoice_counters (supplier_id, period, last_number)
             VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)'
        )->execute([$supplierId, $period]);
        $n = (int) $pdo->lastInsertId();
        return $n === 0 ? 1 : $n;
    }

    private function purchaseVarsymbolExists(int $supplierId, string $varsymbol): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices WHERE supplier_id = ? AND varsymbol = ? LIMIT 1'
        );
        $stmt->execute([$supplierId, $varsymbol]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Nejvyšší čítač mezi přijatými fakturami daného období, jejichž interní číslo
     * odpovídá šabloně po dosazení data ({PP} = libovolný 2písmenný prefix → čítač
     * se počítá napříč daňovými typy). 0 = žádná shoda. Jen zrychlený skok —
     * korektnost garantuje exact-match smyčka v nextVarsymbol().
     */
    public function highestUsedPurchaseCounter(int $supplierId, string $template, string $period): int
    {
        [$regex, $likePrefix] = $this->buildPurchaseMatcher($template, $period);
        if ($regex === null) {
            return 0;
        }
        $like = $likePrefix . '%';
        $stmt = $this->db->pdo()->prepare(
            "SELECT varsymbol FROM purchase_invoices
              WHERE supplier_id = ? AND varsymbol IS NOT NULL AND varsymbol <> '' AND varsymbol LIKE ?"
        );
        $stmt->execute([$supplierId, $like]);

        $max = 0;
        while (($vs = $stmt->fetchColumn()) !== false) {
            if (preg_match($regex, (string) $vs, $m)) {
                $val = (int) $m[1];
                if ($val > $max) {
                    $max = $val;
                }
            }
        }
        return $max;
    }

    /**
     * Postaví [PCRE regex, LIKE prefix] pro zpětné vyparsování čítače z interního čísla.
     * Datumové placeholdery se dosadí konkrétně, {PP} → daňový prefix, {C+} → (\d+).
     * LIKE prefix = literály (+ '__' za {PP}) až po první {C+} pro zúžení skenu.
     *
     * @return array{0: ?string, 1: string}  [regex nebo null (šablona bez čítače), likePrefix]
     */
    private function buildPurchaseMatcher(string $template, string $period): array
    {
        if (!preg_match('/\{C+\}/', $template)) {
            return [null, ''];
        }
        $withDate = strtr($template, [
            '{YYYY}' => substr($period, 0, 4),
            '{YY}'   => substr($period, 2, 2),
            '{MM}'   => substr($period, 4, 2),
        ]);
        // Sentinely mimo regex/LIKE escaping.
        $marked = str_replace('{PP}', "\x00P\x00", $withDate);
        $marked = preg_replace('/\{C+\}/', "\x00C\x00", $marked) ?? $marked;
        $parts  = preg_split('/(\x00P\x00|\x00C\x00)/', $marked, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        $regex = '';
        $likePrefix = '';
        $beforeCounter = true;
        foreach ($parts as $p) {
            if ($p === "\x00P\x00") {
                // Jen skutečné daňové prefixy: šablona faktur by jinak brala za svá
                // i čísla vlastní řady účtenek (UC2610001) a přeskakovala je.
                $regex .= '(?:' . implode('|', PurchaseNumberSeries::TAX_PREFIXES) . ')';
                if ($beforeCounter) {
                    $likePrefix .= '__';
                }
            } elseif ($p === "\x00C\x00") {
                $regex .= '(\d+)';
                $beforeCounter = false;
            } elseif ($p !== '') {
                $regex .= preg_quote($p, '/');
                if ($beforeCounter) {
                    $likePrefix .= $this->escapeLikePurchase($p);
                }
            }
        }
        return ['/^' . $regex . '$/', $likePrefix];
    }

    /** Escapuje znaky se zvláštním významem v LIKE (% _ \). */
    private function escapeLikePurchase(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** Zvedne counter období na minimálně $value (GREATEST, nikdy nesnižuje); vrací výslednou hodnotu. */
    private function liftPurchaseCounterTo(int $supplierId, string $period, int $value): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_invoice_counters (supplier_id, period, last_number)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number))'
        )->execute([$supplierId, $period, $value]);
        $sel = $pdo->prepare(
            'SELECT last_number FROM purchase_invoice_counters WHERE supplier_id = ? AND period = ?'
        );
        $sel->execute([$supplierId, $period]);
        return (int) $sel->fetchColumn();
    }

    /** Nastaví counter řady přesně na $value (přečíslování srovná řadu na skutečně použitá čísla). */
    public function setPurchaseCounter(int $supplierId, string $counterKey, int $value): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_counters (supplier_id, period, last_number)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE last_number = VALUES(last_number)'
        )->execute([$supplierId, $counterKey, max(0, $value)]);
    }

    /**
     * Po změně daňového uplatnění (vat_deduction / tax_deductible) přepíše daňový
     * PREFIX ({PP}) auto-generovaného interního čísla na ten odpovídající novému
     * typu — číselnou řadu i datum ponechá. Např. PF2602001 → NN2602001.
     *
     * No-op pro: draft (bez čísla), šablonu bez {PP} (pevný prefix, např. legacy
     * 'PF-…'), ručně zadaná / cizí čísla (neodpovídají šabloně) a když prefix sedí.
     */
    public function reprefixVarsymbol(int $id, int $supplierId): void
    {
        $seriesColumn = $this->db->hasColumn('purchase_invoices', 'number_series_id') ? 'number_series_id' : 'NULL AS number_series_id';
        $stmt = $this->db->pdo()->prepare(
            "SELECT varsymbol, vat_deduction, tax_deductible, document_kind, {$seriesColumn} FROM purchase_invoices WHERE id = ? AND supplier_id = ?"
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return;

        $vs = (string) ($row['varsymbol'] ?? '');
        if ($vs === '') return; // draft / bez čísla

        // Číslo z nové řady číselníku má šablonu své řady (prefix řady dosazený).
        $native = $this->numberSeriesAllocator()->nativeById($supplierId, $row['number_series_id'] !== null ? (int) $row['number_series_id'] : null);
        $template = $native !== null
            ? str_replace('{PREFIX}', (string) $native['prefix'], (string) $native['template'])
            : $this->purchaseSeries($supplierId, (string) ($row['document_kind'] ?? 'invoice'))['template'];
        // Bez {PP} se daňový prefix v čísle nevyskytuje → není co přepisovat (např. legacy 'PF-…').
        if (!str_contains($template, '{PP}')) return;

        $expected = self::varsymbolPrefix((string) ($row['vat_deduction'] ?? 'full'), (bool) ($row['tax_deductible'] ?? 1));
        $newVs = $this->swapTemplatePrefix($template, $vs, $expected);
        if ($newVs === null || $newVs === $vs) return; // ruční / cizí číslo, nebo prefix už sedí

        // Čísla z řady sdílí čítač napříč prefixy, takže obsazené cílové číslo znamená
        // číslo mimo řadu (převod, ruční zadání). To se nepřepisuje, uložení nesmí spadnout.
        $taken = $this->db->pdo()->prepare('SELECT 1 FROM purchase_invoices WHERE supplier_id = ? AND varsymbol = ? AND id <> ? LIMIT 1');
        $taken->execute([$supplierId, $newVs, $id]);
        if ($taken->fetchColumn() !== false) return;

        $this->db->pdo()->prepare('UPDATE purchase_invoices SET varsymbol = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$newVs, $id, $supplierId]);
    }

    /**
     * Nahradí daňový prefix ({PP}) v interním čísle dle šablony za $newPrefix, ostatní
     * segmenty (datum, čítač, literály) zachová. Vrací null, když číslo neodpovídá
     * struktuře šablony (ruční / cizí číslo). Date-agnostické.
     */
    private function swapTemplatePrefix(string $template, string $varsymbol, string $newPrefix): ?string
    {
        $tokens = preg_split('/(\{PP\}|\{YYYY\}|\{YY\}|\{MM\}|\{C+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex  = '';
        foreach ($tokens as $tok) {
            $regex .= match (true) {
                $tok === '{PP}'                       => '(?<pp>[A-Z]{2})',
                $tok === '{YYYY}'                     => '\d{4}',
                $tok === '{YY}'                       => '\d{2}',
                $tok === '{MM}'                       => '(?:0[1-9]|1[0-2])',
                (bool) preg_match('/^\{C+\}$/', $tok) => '\d+',
                $tok === ''                           => '',
                default                               => preg_quote($tok, '/'),
            };
        }
        if (!preg_match('/^' . $regex . '$/', $varsymbol, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        [$pp, $offset] = $m['pp'];
        if ($pp === $newPrefix) {
            return $varsymbol;
        }
        return substr($varsymbol, 0, $offset) . $newPrefix . substr($varsymbol, $offset + strlen($pp));
    }

    /**
     * Prefix interního čísla přijaté faktury podle daňového typu:
     *   plný nárok    → PF (uznatelný) / PN (neuznatelný)
     *   poměrný §75   → KU / KN
     *   krácený §76   → KR / RN   (koeficient — vypořádání na úrovni roku)
     *   bez nároku    → NU / NN
     * Prefix musí být přesně 2 velká písmena ([A-Z]{2}, viz swapTemplatePrefix).
     */
    public static function varsymbolPrefix(string $vatDeduction, bool $taxDeductible): string
    {
        return match ($vatDeduction) {
            'none'         => $taxDeductible ? 'NU' : 'NN',
            'proportional' => $taxDeductible ? 'KU' : 'KN',
            'reduced'      => $taxDeductible ? 'KR' : 'RN',
            default        => $taxDeductible ? 'PF' : 'PN',
        };
    }

    /**
     * Přiřadí varsymbol fakture, pokud ho nemá. Idempotentní — pokud už ho má, nedělá nic.
     * Měsíc a rok čísla plyne z data pro číslování podle nastavení firmy ({@see PurchaseNumberingDate}).
     */
    public function ensureVarsymbol(int $id, int $supplierId): string
    {
        $pdo = $this->db->pdo();
        $seriesColumn = $this->db->hasColumn('purchase_invoices', 'number_series_id') ? 'number_series_id' : 'NULL AS number_series_id';
        $stmt = $pdo->prepare("SELECT varsymbol, issue_date, received_at, tax_date, vat_deduction, tax_deductible, document_kind, {$seriesColumn} FROM purchase_invoices WHERE id = ? AND supplier_id = ?");
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException("Purchase invoice #$id not found.");
        }
        if (!empty($row['varsymbol'])) {
            return (string) $row['varsymbol'];
        }

        $numberingDate = PurchaseNumberingDate::of($row, PurchaseNumberingDate::stored($this->db, $supplierId));
        $period = str_replace('-', '', substr($numberingDate, 0, 7));
        $prefix = self::varsymbolPrefix((string) ($row['vat_deduction'] ?? 'full'), (bool) ($row['tax_deductible'] ?? 1));

        // Číslo se čerpá ve stejné transakci, která ho zapíše na doklad (viz
        // NumberSeriesGapGuard): selhání zápisu ho vrátí do řady.
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }
        try {
            // Řada z číselníku: volba na dokladu, jinak výchozí řada. Převedená řada nebo
            // prázdný číselník čísluje dosavadní cestou podle druhu dokladu.
            $chosen = $row['number_series_id'] !== null ? (int) $row['number_series_id'] : null;
            $date = new \DateTimeImmutable($numberingDate);
            $native = $this->numberSeriesAllocator()->nativeFor($supplierId, 'purchase', $chosen, $date);
            $varsymbol = $native !== null
                ? $this->numberSeriesAllocator()->allocate($supplierId, $native, $date, $prefix)
                : $this->nextVarsymbol($supplierId, $period, $prefix, (string) ($row['document_kind'] ?? 'invoice'));
            $usedSeries = $native !== null ? (int) $native['id'] : null;
            if ($usedSeries !== $chosen) {
                $pdo->prepare('UPDATE purchase_invoices SET varsymbol = ?, number_series_id = ? WHERE id = ? AND supplier_id = ?')
                    ->execute([$varsymbol, $usedSeries, $id, $supplierId]);
            } else {
                $pdo->prepare('UPDATE purchase_invoices SET varsymbol = ? WHERE id = ? AND supplier_id = ?')
                    ->execute([$varsymbol, $id, $supplierId]);
            }
            if ($ownTransaction) $pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $varsymbol;
    }

    private ?\MyInvoice\Service\NumberSeries\NumberSeriesAllocator $numberSeriesAllocator = null;

    /** Číselník řad; repository se staví i ručně (testy), proto si ho skládá sama. */
    private function numberSeriesAllocator(): \MyInvoice\Service\NumberSeries\NumberSeriesAllocator
    {
        return $this->numberSeriesAllocator ??= new \MyInvoice\Service\NumberSeries\NumberSeriesAllocator(
            $this->db,
            new NumberSeriesRepository($this->db),
        );
    }

    /**
     * Update totálů z items (volá PurchaseInvoiceCalculator).
     */
    /** Update jen rounding pole (volá AI import po extract). */
    public function setRounding(int $id, int $supplierId, float $rounding): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET rounding = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$rounding, $id, $supplierId]);
    }

    /**
     * Uloží (nebo vyčistí) ruční rekapitulaci DPH dle dokladu (§ 73 ZDPH).
     * Sanitizuje vstup na list `{rate, base, vat}` (čísla zaokrouhlená na 2 des. místa);
     * prázdné/`null` → NULL (žádný override, kalkulátor počítá standardně).
     *
     * @param list<array{rate?: float|int, base?: float|int|null, vat?: float|int|null}>|null $overrides
     */
    public function setVatOverrides(int $id, int $supplierId, ?array $overrides): void
    {
        $clean = [];
        foreach ($overrides ?? [] as $o) {
            if (!is_array($o) || !isset($o['rate']) || !is_numeric($o['rate'])) {
                continue;
            }
            $entry = ['rate' => round((float) $o['rate'], 2)];
            if (array_key_exists('base', $o) && $o['base'] !== null && is_numeric($o['base'])) {
                $entry['base'] = round((float) $o['base'], 2);
            }
            if (array_key_exists('vat', $o) && $o['vat'] !== null && is_numeric($o['vat'])) {
                $entry['vat'] = round((float) $o['vat'], 2);
            }
            // Override bez base i vat nemá smysl (= žádná změna pro tu sazbu).
            if (array_key_exists('base', $entry) || array_key_exists('vat', $entry)) {
                $clean[] = $entry;
            }
        }
        $json = $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET vat_overrides = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$json, $id, $supplierId]);
    }

    /**
     * Zapíše (nebo vyčistí) diagnostický popis problému z AI extrakce.
     * UI ho zobrazí jako žluté upozornění, aby si uživatel data ověřil
     * (typicky: AI sečetla subtotaly jako další položky).
     */
    public function setExtractionWarning(int $id, int $supplierId, ?string $warning): void
    {
        // Vyčištění hlášení (Beru na vědomí / kontrola dokončena) maže i strukturované
        // podklady ke kontrole — bez hlášení už není co kontrolovat.
        $this->db->pdo()->prepare(
            $warning === null
                ? 'UPDATE purchase_invoices SET extraction_warning = NULL, extraction_review = NULL WHERE id = ? AND supplier_id = ?'
                : 'UPDATE purchase_invoices SET extraction_warning = ? WHERE id = ? AND supplier_id = ?'
        )->execute($warning === null ? [$id, $supplierId] : [$warning, $id, $supplierId]);
    }

    /**
     * Strukturované podklady ke kontrole AI extrakce (migrace 1893), např. návrhy
     * druhu nákladu po řádcích. Null podklady smaže.
     *
     * @param array<string,mixed>|null $review
     */
    public function setExtractionReview(int $id, int $supplierId, ?array $review): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET extraction_review = ? WHERE id = ? AND supplier_id = ?'
        )->execute([
            $review === null ? null : json_encode($review, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $id,
            $supplierId,
        ]);
    }

    /**
     * Přidá další varování k existujícímu (oddělené prázdným řádkem) místo přepsání.
     * Prázdná faktura → nastaví jen nové; prázdný vstup → no-op. Pro importéry, které
     * mohou přidat varování (rekapitulace DPH) vedle už existujícího (AI mismatch).
     */
    public function appendExtractionWarning(int $id, int $supplierId, string $warning): void
    {
        $warning = trim($warning);
        if ($warning === '') {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT extraction_warning FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $current = $stmt->fetchColumn();
        $combined = ($current === false || $current === null || trim((string) $current) === '')
            ? $warning
            : rtrim((string) $current) . "\n\n" . $warning;
        $pdo->prepare(
            'UPDATE purchase_invoices SET extraction_warning = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$combined, $id, $supplierId]);
    }

    /**
     * Připíše k automaticky založenému dokladu varování o pravděpodobné duplicitě
     * s jiným datem vystavení ({@see VendorNumberDuplicates::likely()}). Shody lze předat,
     * pokud je volající zjistil dřív (rozhodoval podle nich o stavu dokladu).
     *
     * @param list<array<string,mixed>>|null $matches
     * @return bool zda se varování připsalo
     */
    public function flagLikelyVendorDuplicate(int $id, int $supplierId, ?array $matches = null): bool
    {
        $matches ??= VendorNumberDuplicates::likelyForInvoice($this->db->pdo(), $id, $supplierId);
        $warning = VendorNumberDuplicates::likelyWarning($matches);
        if ($warning === null) {
            return false;
        }
        $this->appendExtractionWarning($id, $supplierId, $warning);

        return true;
    }

    /**
     * Označí přijatou fakturu identifikátorem importní dávky (#232). Volá se po
     * úspěšném vytvoření dokladu při hromadném AI importu, ať jde dávka později
     * dohledat/filtrovat v seznamu. Idempotentní (přepíše na stejnou hodnotu).
     */
    public function setImportBatchId(int $id, int $supplierId, string $batchId): void
    {
        $batchId = substr(trim($batchId), 0, 32);
        if ($batchId === '') {
            return;
        }
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET import_batch_id = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$batchId, $id, $supplierId]);
    }

    /**
     * Smí doklad OPUSTIT druh `tax_document` (DDKP, daňový doklad k poskytnuté záloze,
     * § 28 ZDPH)? Vrací `null` = ano, jinak hlášku pro uživatele.
     *
     * DDKP je všude výjimka: mimo náklady, mimo závazky, mimo příkaz k úhradě, vlastní
     * větev v {@see \MyInvoice\Service\Accounting\PostingService} (343/314 místo 5xx/321).
     * Ztratit ji smí jen doklad, na kterém žádná z těch vazeb nevisí:
     *   - `parent_purchase_invoice_id` = DDKP patřící k zálohové faktuře (odpočet DPH
     *     ze zálohy je navázaný na ni),
     *   - jiný doklad ho vyúčtoval jako zálohu (`advance_purchase_invoice_id`) —
     *     konečná faktura na něm drží zúčtování zálohy.
     * Samostatný DDKP bez vazeb je typicky jen špatná AI klasifikace obyčejné faktury
     * (nadpis „Daňový doklad") — tu musí jít opravit, ne ji jen stornovat.
     *
     * Jediné místo, kde tohle pravidlo žije: volá ho {@see updateDraft()} (editor
     * dokladu, tvrdě výjimkou) i {@see updateDocumentKind()} (rychlá změna ze seznamu).
     */
    public function taxDocumentKindChangeBlocker(int $id, int $supplierId): ?string
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT document_kind, parent_purchase_invoice_id
               FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || (string) $row['document_kind'] !== 'tax_document') {
            return null;
        }
        if (($row['parent_purchase_invoice_id'] ?? null) !== null) {
            return 'Daňový doklad k platbě je navázaný na zálohovou fakturu a jeho DPH už byla '
                . 'uplatněna — druh dokladu proto změnit nelze. Nejdřív zrušte vazbu na zálohu, '
                . 'nebo doklad stornujte.';
        }
        $used = $pdo->prepare(
            'SELECT 1 FROM purchase_invoices
              WHERE supplier_id = ? AND advance_purchase_invoice_id = ? LIMIT 1'
        );
        $used->execute([$supplierId, $id]);
        if ($used->fetchColumn() !== false) {
            return 'Daňovým dokladem k platbě je už vyúčtovaná konečná faktura — druh dokladu '
                . 'proto změnit nelze. Nejdřív zrušte vyúčtování na konečné faktuře.';
        }
        return null;
    }

    /**
     * Rychlá změna typu dokladu (#232) — pro opravu po AI importu, kdy AI účtenku
     * klasifikuje jako `receipt` („Doklad o úhradě"), ale účetní ji chce vést jako
     * `invoice`. Řádkové totály ani `prices_include_vat` NEmění (jsou uložené), jde
     * jen o metadata/zařazení. Přechod z/na `advance` je vyloučen (má vazby na
     * settlement — ten se řeší jen v editoru); stornovaný doklad měnit nelze.
     *
     * @return string|null  chybová hláška (pro UI), nebo null při úspěchu
     */
    /**
     * Zařadí doklad k zakázce / vyřadí ho z ní (issue #29). Samostatně od update(),
     * protože dimenzi lze měnit i u ZAÚČTOVANÉHO dokladu — viz
     * {@see \MyInvoice\Action\PurchaseInvoice\SetPurchaseInvoiceProjectAction}.
     * Tenant scope zakázky ověřuje Action (TenantReferenceGuard).
     */
    public function updateProject(int $id, int $supplierId, ?int $projectId): void
    {
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices SET project_id = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$projectId, $id, $supplierId]);
    }

    public function updateDocumentKind(int $id, int $supplierId, string $kind): ?string
    {
        $guard = new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db);
        return $guard->transaction(function () use ($guard, $id, $supplierId, $kind): ?string {
            $guard->lockPeriods($supplierId);
            $blocker = $this->postedCreditClassificationBlocker($id, $supplierId, ['document_kind' => $kind]);
            return $blocker ?? $this->updateDocumentKindLocked($id, $supplierId, $kind);
        });
    }

    private function postedCreditClassificationBlocker(int $id, int $supplierId, array $data): ?string
    {
        $q = $this->db->pdo()->prepare('SELECT document_kind, parent_purchase_invoice_id FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $q->execute([$supplierId, $id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $kind = array_key_exists('document_kind', $data) ? (string) ($data['document_kind'] ?? 'invoice') : $row['document_kind'];
        if (!in_array($kind, ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document'], true)) $kind = 'invoice';
        $parent = array_key_exists('parent_purchase_invoice_id', $data) ? (($data['parent_purchase_invoice_id'] ?? null) ? (int) $data['parent_purchase_invoice_id'] : null) : ($row['parent_purchase_invoice_id'] === null ? null : (int) $row['parent_purchase_invoice_id']);
        if ($row['document_kind'] === 'invoice' && in_array($kind, ['receipt', 'credit_note'], true)
            && (new PurchaseAdvanceLinks($this->db))->advanceIds($supplierId, $id) !== []) {
            return 'Doklad vyúčtovává zálohu, což umí jen faktura. Nejprve zrušte propojení se zálohou.';
        }
        if ($kind !== 'credit_note' && $row['document_kind'] !== 'credit_note') return null;
        if ($kind === $row['document_kind'] && $parent === ($row['parent_purchase_invoice_id'] === null ? null : (int) $row['parent_purchase_invoice_id'])) return null;
        if (!$this->hasActivePostedEntry($id, $supplierId)) return null;
        return 'Druh ani vazbu dobropisu nelze měnit, dokud má doklad zaúčtovaný zápis. Nejprve proveďte řízené storno.';
    }

    private function updateDocumentKindLocked(int $id, int $supplierId, string $kind): ?string
    {
        $allowed = ['invoice', 'receipt', 'credit_note', 'advance'];
        if (!in_array($kind, $allowed, true)) {
            return 'Neplatný typ dokladu.';
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT document_kind, status FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return 'Doklad nenalezen.';
        }
        $current = (string) $row['document_kind'];
        if ($current === $kind) {
            return null; // no-op
        }
        if ((string) $row['status'] === 'cancelled') {
            return 'Stornovaný doklad nelze měnit.';
        }
        if ($current === 'advance' || $kind === 'advance') {
            return 'Změnu na/ze zálohy proveďte v editoru dokladu (má vazby na vyúčtování).';
        }
        // Do 'tax_document' se přepnout nedá (není v $allowed); ODEJÍT z něj smí jen DDKP
        // bez vazeb — týž SSOT jako v updateDraft().
        if ($current === 'tax_document') {
            $blocker = $this->taxDocumentKindChangeBlocker($id, $supplierId);
            if ($blocker !== null) {
                return $blocker;
            }
        }
        $pdo->prepare(
            'UPDATE purchase_invoices SET document_kind = ? WHERE id = ? AND supplier_id = ?'
        )->execute([$kind, $id, $supplierId]);
        return null;
    }

    /**
     * Posledních N importních dávek (#232) — pro dropdown „dohledat import" v seznamu
     * přijatých. Vrací id dávky, čas první faktury v dávce a počet dokladů.
     *
     * @return list<array{import_batch_id:string, created_at:string, count:int}>
     */
    public function recentImportBatches(int $supplierId, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->db->pdo()->prepare(
            'SELECT import_batch_id, MIN(created_at) AS created_at, COUNT(*) AS cnt
               FROM purchase_invoices
              WHERE supplier_id = ? AND import_batch_id IS NOT NULL
              GROUP BY import_batch_id
              ORDER BY created_at DESC
              LIMIT ' . $limit
        );
        $stmt->execute([$supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'import_batch_id' => (string) $r['import_batch_id'],
                'created_at'      => (string) $r['created_at'],
                'count'           => (int) $r['cnt'],
            ];
        }
        return $out;
    }

    public function updateTotals(int $id, float $withoutVat, float $vat, float $withVat, float $rounding): void
    {
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoices
                          SET total_without_vat = ?, total_vat = ?, total_with_vat = ?, rounding = ?
                        WHERE id = ?')
            ->execute([$withoutVat, $vat, $withVat, $rounding, $id]);
    }

    private const ACTIVE_FOR_IMPORT = " AND (status <> 'cancelled' OR EXISTS (
        SELECT 1 FROM purchase_cash_intake pci
        JOIN cash_documents cd ON cd.supplier_id = pci.supplier_id AND cd.id = pci.cash_document_id
        WHERE pci.supplier_id = purchase_invoices.supplier_id AND pci.purchase_invoice_id = purchase_invoices.id
          AND pci.action = 'receipt' AND cd.status <> 'reversed'
    ))";

    /**
     * Vrátí ID faktury s daným pdf_hash u tenanta, nebo null. Pro dedup při PDF uploadu / inbox scanu.
     */
    public function findIdByPdfHash(int $supplierId, string $sha256, bool $activeOnly = false): ?int
    {
        // `$activeOnly`: stornovaný doklad dedup importu neblokuje — storno znamená „tenhle
        // doklad neplatí", takže znovu nahraný originál má vzniknout jako nový doklad.
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM purchase_invoices WHERE supplier_id = ? AND pdf_hash = ?'
                . ($activeOnly ? self::ACTIVE_FOR_IMPORT : '') . ' LIMIT 1'
        );
        $stmt->execute([$supplierId, $sha256]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Vrátí ID faktury s daným source_hash u tenanta, nebo null.
     *
     * Protějšek {@see findIdByPdfHash} pro STROJOVÝ originál (ISDOC/ISDOCX/XML). Holý
     * `.isdoc` žádné PDF nearchivuje, takže `pdf_hash` u něj zůstává prázdný a bez téhle
     * cesty by opakovaný sken téhož souboru pokaždé znovu prošel celým importem (nový
     * doklad sice neodmítl unikátní klíč, ale report ho počítal jako `created`).
     */
    public function findIdBySourceHash(int $supplierId, string $sha256, bool $activeOnly = false): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM purchase_invoices WHERE supplier_id = ? AND source_hash = ?'
                . ($activeOnly ? self::ACTIVE_FOR_IMPORT : '') . ' LIMIT 1'
        );
        $stmt->execute([$supplierId, $sha256]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Vrátí ID faktury s daným vendor_invoice_number u (tenant, vendor, issue_date) tuple,
     * nebo null pokud neexistuje. Respektuje UNIQUE KEY uq_pi_vendor_invoice — caller
     * tím detekuje "tahle faktura už je v systému" před voláním createDraft (které by
     * jinak hodilo SQLSTATE 23000 duplicate key).
     */
    public function findIdByVendorInvoice(int $supplierId, int $vendorId, string $vendorInvoiceNumber, string $issueDate, bool $activeOnly = false): ?int
    {
        // `$activeOnly` viz findIdByPdfHash(); unikátní klíč stornovaný doklad dál drží,
        // nový proto dostane další pořadí ({@see importDuplicateSeq()}).
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM purchase_invoices
              WHERE supplier_id = ? AND vendor_id = ?
                AND vendor_invoice_number = ? AND issue_date = ?'
                . ($activeOnly ? self::ACTIVE_FOR_IMPORT : '') . '
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $vendorId, $vendorInvoiceNumber, $issueDate]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Pořadí `vendor_number_seq` pro importovaný doklad, jehož číslo a datum už nese jen
     * stornovaný doklad téhož dodavatele (0 = shoda neexistuje). Import (AI, ISDOC, fronta)
     * se ptá jen na nestornované duplikáty, unikátní klíč ale drží i storno.
     */
    public function importDuplicateSeq(int $supplierId, int $vendorId, string $vendorInvoiceNumber, string $issueDate): int
    {
        return VendorNumberDuplicates::nextSeq($this->db->pdo(), $supplierId, $vendorId, $vendorInvoiceNumber, $issueDate);
    }

    /**
     * Dohledá JEDNOZNAČNÉHO kandidáta na opravovanou fakturu dobropisu — běžnou fakturu
     * (`document_kind = 'invoice'`) téhož tenanta a dodavatele s daným číslem dokladu.
     * Vrací id JEN když existuje právě jeden takový doklad; při 0 nebo víc shodách null
     * (dohad do dat nepatří — stejná logika jako předvyplnění v migraci 1096).
     */
    public function findUniqueInvoiceIdByVendorNumber(int $supplierId, int $vendorId, string $vendorInvoiceNumber): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM purchase_invoices
              WHERE supplier_id = ? AND vendor_id = ?
                AND document_kind = \'invoice\'
                AND vendor_invoice_number = ?
              LIMIT 2'
        );
        $stmt->execute([$supplierId, $vendorId, $vendorInvoiceNumber]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * Set archived PDF metadata po úspěšném uložení souboru na disk.
     */
    public function setPdfMetadata(int $id, int $supplierId, string $path, string $hash, int $size, ?string $originalName): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices
                SET pdf_path = ?, pdf_hash = ?, pdf_size_bytes = ?, pdf_original_name = ?, pdf_uploaded_at = NOW()
              WHERE id = ? AND supplier_id = ?'
        )->execute([$path, $hash, $size, $originalName, $id, $supplierId]);
    }

    /**
     * Zápis metadat ZDROJOVÉHO artefaktu (strojový originál — ISDOC/ISDOCX/…).
     * Write-once: `AND source_path IS NULL` zaručí, že re-import / re-extrakce
     * nepřepíše evidenční stopu (kterou už jednou uloženou nesmíme měnit).
     */
    public function setSourceMetadata(int $id, int $supplierId, string $path, string $hash, int $size, ?string $originalName, string $format): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices
                SET source_path = ?, source_hash = ?, source_size_bytes = ?, source_original_name = ?,
                    source_format = ?, source_uploaded_at = NOW()
              WHERE id = ? AND supplier_id = ? AND source_path IS NULL'
        )->execute([$path, $hash, $size, $originalName, $format, $id, $supplierId]);
    }

    /**
     * Update totals na úrovni jedné položky (volá Calculator).
     */
    public function updateItemTotals(int $itemId, float $withoutVat, float $vatAmount, float $withVat): void
    {
        $this->db->pdo()
            ->prepare('UPDATE purchase_invoice_items
                          SET total_without_vat = ?, total_vat = ?, total_with_vat = ?
                        WHERE id = ?')
            ->execute([$withoutVat, $vatAmount, $withVat, $itemId]);
    }

    /**
     * Výchozí měna nové přijaté faktury bez `currency_id`, stejné pořadí jako u vydané faktury
     * ({@see \MyInvoice\Service\Invoice\InvoiceDefaults::resolve()}): výchozí měna partnera,
     * výchozí měna firmy, jinak CZK firmy. Bere jen měny firmy; 0 = firma žádnou měnu nemá.
     */
    public function defaultCurrencyId(int $supplierId, int $vendorId): int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(
                    (SELECT cur.id FROM clients cl JOIN currencies cur ON cur.id = cl.currency_default_id AND cur.supplier_id = cl.supplier_id
                      WHERE cl.id = ? AND cl.supplier_id = ?),
                    (SELECT cur.id FROM supplier s JOIN currencies cur ON cur.id = s.default_currency_id AND cur.supplier_id = s.id
                      WHERE s.id = ?),
                    (SELECT cur.id FROM currencies cur WHERE cur.supplier_id = ?
                      ORDER BY cur.is_default DESC, (cur.code = 'CZK') DESC, cur.id ASC LIMIT 1)
                )"
        );
        $stmt->execute([$vendorId, $supplierId, $supplierId, $supplierId]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /**
     * @return array<int, float> map [vat_rate_id => rate_percent]
     */
    public function vatRateMap(): array
    {
        $rows = $this->db->pdo()->query('SELECT id, rate_percent FROM vat_rates')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(int) $r['id']] = (float) $r['rate_percent'];
        return $out;
    }

    /**
     * Snapshot dodavatele z aktuální karty (stejný tvar, jaký doklad dostane při pořízení).
     *
     * @return array<string,mixed>
     */
    public function cardVendorSnapshot(int $vendorId): array
    {
        return $this->buildVendorSnapshot($vendorId);
    }

    /**
     * Přepíše snapshot dodavatele dokladu (převzetí údajů z karty). Deník se nemění:
     * popis zápisu i partner jdou z dokladu, ale DIČ do zápisu nevstupuje.
     *
     * @param array<string,mixed> $snapshot
     */
    public function replaceVendorSnapshot(int $id, int $supplierId, array $snapshot): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET vendor_snapshot = ? WHERE id = ? AND supplier_id = ?'
        )->execute([json_encode($snapshot, JSON_UNESCAPED_UNICODE), $id, $supplierId]);
    }

    /**
     * Snapshot dodavatele obnovený z karty při uložení konceptu. Editor vlastní pole DIČ
     * dokladu nemá, takže koncept nese údaje karty. Výjimka: doklad nese platné české DIČ
     * a karta české DIČ nemá (karta s DIČ jiného státu nebo bez DIČ, typicky dohledaná podle
     * IČO). Tuzemské plnění se v KH vykazuje pod českým DIČ, proto zůstává to z dokladu.
     *
     * @param array<string,mixed> $card
     * @param array<string,mixed>|null $current
     * @return array<string,mixed>
     */
    public static function refreshedVendorSnapshot(array $card, ?array $current): array
    {
        $currentDic = is_array($current)
            && (!isset($current['id']) || (int) $current['id'] === (int) ($card['id'] ?? 0))
            ? ($current['dic'] ?? null) : null;
        if (\MyInvoice\Service\Vat\CounterpartyDic::isCzech(is_string($currentDic) ? $currentDic : null)
            && !\MyInvoice\Service\Vat\CounterpartyDic::isCzech(isset($card['dic']) ? (string) $card['dic'] : null)) {
            $card['dic'] = $currentDic;
        }

        return $card;
    }

    /**
     * Postaví vendor_snapshot z aktuálního stavu clients row.
     */
    private function buildVendorSnapshot(int $vendorId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.id, c.company_name, c.first_name, c.last_name, c.ic, c.dic, c.tax_number,
                    c.street, c.city, c.zip, c.main_email, c.phone, c.language,
                    co.iso2 AS country_iso2, co.name_cs AS country_name_cs, co.name_en AS country_name_en
               FROM clients c
               JOIN countries co ON co.id = c.country_id
              WHERE c.id = ?'
        );
        $stmt->execute([$vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? ['id' => $vendorId] : $row;
    }

    /**
     * Group items by vat rate for breakdown table.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    private function buildVatBreakdown(array $items): array
    {
        $buckets = [];
        foreach (InvoiceItemKind::amountLines($items) as $item) {
            $rate = (float) ($item['vat_rate_snapshot'] ?? 0);
            $key = number_format($rate, 2, '.', '');
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'vat_rate'    => $rate,
                    'without_vat' => 0.0,
                    'vat'         => 0.0,
                    'with_vat'    => 0.0,
                ];
            }
            $buckets[$key]['without_vat'] += (float) ($item['total_without_vat'] ?? 0);
            $buckets[$key]['vat']         += (float) ($item['total_vat'] ?? 0);
            $buckets[$key]['with_vat']    += (float) ($item['total_with_vat'] ?? 0);
        }
        ksort($buckets);
        return array_values($buckets);
    }

    private function castInvoice(array $row): array
    {
        unset($row['advance_paid_amount_source']);
        foreach (['id', 'supplier_id', 'vendor_id', 'currency_id', 'payment_currency_id',
                  'created_by', 'pdf_size_bytes', 'source_size_bytes', 'expense_category_id',
                  'advance_purchase_invoice_id', 'advance_link_suggested_id',
                  'parent_purchase_invoice_id', 'cash_register_id', 'project_id'] as $f) {
            if (isset($row[$f]) && $row[$f] !== null) $row[$f] = (int) $row[$f];
        }
        $row['reverse_charge'] = isset($row['reverse_charge']) ? (bool) $row['reverse_charge'] : false;
        $row['prices_include_vat'] = isset($row['prices_include_vat']) ? (bool) $row['prices_include_vat'] : false;
        $row['is_fixed_asset'] = isset($row['is_fixed_asset']) ? (bool) $row['is_fixed_asset'] : false;
        if (array_key_exists('advance_overpayment', $row)) {
            $row['advance_overpayment'] = (bool) $row['advance_overpayment'];
        }
        // §DM — jen v seznamu (list() ho počítá přes EXISTS). Podmíněně: v detailu sloupec
        // není a natvrdo dosazené false by lhalo o dokladu, který drobný majetek má.
        if (array_key_exists('has_small_asset', $row)) {
            $row['has_small_asset'] = (bool) $row['has_small_asset'];
        }
        $row['tax_deductible'] = !array_key_exists('tax_deductible', $row) || (bool) $row['tax_deductible'];
        $vatDeduction = (string) ($row['vat_deduction'] ?? '');
        if (array_key_exists('stock_vat_reduced', $row)) $row['stock_vat_reduced'] = (bool) $row['stock_vat_reduced'];
        $row['vat_deduction'] = in_array($vatDeduction, ['full', 'none', 'proportional', 'reduced'], true) ? $vatDeduction : 'full';
        $row['vat_deduction_percent'] = isset($row['vat_deduction_percent']) ? (float) $row['vat_deduction_percent'] : 100.0;
        foreach ([
            'total_without_vat', 'total_vat', 'total_with_vat', 'rounding',
            'advance_paid_amount', 'amount_to_pay',
            'exchange_rate', 'payment_exchange_rate',
            'paid_amount_payment_ccy', 'paid_amount_invoice_ccy', 'exchange_diff_base',
        ] as $f) {
            if (array_key_exists($f, $row) && $row[$f] !== null) $row[$f] = (float) $row[$f];
        }
        foreach (['paid_amount', 'remaining_amount'] as $f) {
            if (array_key_exists($f, $row) && $row[$f] !== null) $row[$f] = round((float) $row[$f], 2);
        }
        foreach (['paid_shortfall', 'overpaid'] as $f) {
            if (array_key_exists($f, $row)) {
                $row[$f] = (bool) $row[$f];
            }
        }
        // Decode JSON snapshots (DB column je longtext, ne JSON type)
        foreach (['vendor_snapshot', 'own_snapshot'] as $f) {
            if (isset($row[$f]) && is_string($row[$f]) && $row[$f] !== '') {
                $decoded = json_decode($row[$f], true);
                if (is_array($decoded)) $row[$f] = $decoded;
            }
        }
        // Ruční rekapitulace DPH dle dokladu (§ 73). NULL/prázdné → null (žádný override).
        if (array_key_exists('vat_overrides', $row)) {
            $raw = $row['vat_overrides'];
            $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
            $row['vat_overrides'] = (is_array($decoded) && $decoded !== []) ? $decoded : null;
        }
        if (array_key_exists('extraction_review', $row)) {
            $raw = $row['extraction_review'];
            $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
            $row['extraction_review'] = is_array($decoded) ? $decoded : null;
        }
        return $row;
    }

    private function castItem(array $row): array
    {
        $row['stock_direct_consumption'] = (bool) ($row['stock_direct_consumption'] ?? false);
        foreach (['id', 'purchase_invoice_id', 'vat_rate_id', 'order_index', 'stock_item_id'] as $f) {
            if (isset($row[$f])) $row[$f] = (int) $row[$f];
        }
        $row['duration_minutes'] = $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null;
        foreach (['advance_purchase_invoice_id', 'purchase_order_line_id'] as $f) {
            if (array_key_exists($f, $row)) {
                $row[$f] = $row[$f] !== null ? (int) $row[$f] : null;
            }
        }
        foreach ([
            'quantity', 'unit_price_without_vat', 'vat_rate_snapshot',
            'total_without_vat', 'total_vat', 'total_with_vat',
        ] as $f) {
            if (isset($row[$f])) $row[$f] = (float) $row[$f];
        }
        $row['is_fixed_asset'] = isset($row['is_fixed_asset']) ? (bool) $row['is_fixed_asset'] : false;
        // Karta drobného majetku vzniklá z téhle položky (LEFT JOIN v itemsFor()) —
        // sbal do vnořeného objektu a syrové sa_* sloupce ze čtecího řádku odstraň.
        $row['small_asset'] = $row['small_asset_id'] !== null ? [
            'id'     => (int) $row['small_asset_id'],
            'name'   => (string) $row['small_asset_name'],
            'status' => (string) $row['small_asset_status'],
        ] : null;
        unset($row['small_asset_id'], $row['small_asset_name'], $row['small_asset_status']);
        return $row;
    }
}
