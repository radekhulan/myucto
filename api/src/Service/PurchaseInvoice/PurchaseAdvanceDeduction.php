<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AdvanceDrawAllocation;
use MyInvoice\Service\Accounting\Activation\OpeningBalanceDocuments;
use MyInvoice\Service\Accounting\TakenOverRecord;
use MyInvoice\Service\Vat\VatStatusService;
use PDO;

/**
 * Jediný zdroj pravdy o odpočtu poskytnuté zálohy na přijaté konečné faktuře.
 *
 * Dodavatel, který k záloze vystavil daňový doklad k přijaté platbě (DDKP, § 28 ZDPH),
 * vyúčtuje zálohu konečnou fakturou se záporným řádkem: základ a daň DDKP. Řádek je
 * odpočtem zálohy jen tehdy, když ho výslovně označuje `purchase_invoice_items.
 * advance_purchase_invoice_id` (migrace 2307), tedy záloha, kterou faktura vyúčtovává
 * (`purchase_invoices.advance_purchase_invoice_id`: zálohová faktura nebo samostatný DDKP).
 * Samotné záporné znaménko nestačí, záporný řádek bývá i vratka nebo sleva.
 *
 * Vydaná strana má obdobu v {@see \MyInvoice\Support\Sql\AdvanceDrawSql}. Přijatá faktura
 * může vyúčtovat víc záloh ({@see PurchaseAdvanceLinks}): jednu hlavičkou, víc řádky
 * čerpání se zdrojem `document`. Řádek smí odečítat jen zálohu, kterou faktura takto
 * vyúčtovává; řádek cizí zálohy zaúčtování odmítne.
 *
 * Zálohu s DDKP může odečítat i víc konečných faktur postupně (měsíční vyúčtování
 * z jedné zálohy): každá nese odpočtové řádky jen za svou část ({@see drawdown()}),
 * všechny dohromady nejvýš základ a daň DDKP ({@see assertDrawsWithinTaxDocuments()}).
 *
 * Čtou ho zaúčtování ({@see \MyInvoice\Service\Accounting\PostingService}), částka uhrazené
 * zálohy v hlavičce ({@see LinkedAdvanceAmount}), nabídka řádků odpočtu pro editor
 * a kontrola dvojího odpočtu DPH (Měsíční kontrola, varování při uložení dokladu).
 */
final class PurchaseAdvanceDeduction
{
    /**
     * Tolerance součtu odpočtů všech konečných faktur proti DDKP (haléřové rozdíly přepočtu
     * řádků), stejná jako při zaúčtování (PostingService::ADVANCE_DEDUCTION_TOLERANCE_CZK).
     */
    public const DRAW_TOLERANCE = 1.0;

    public function __construct(private readonly Connection $db) {}

    /** Podmínka odpočtového řádku zálohy nad aliasem řádku přijaté faktury. */
    public static function deductionLineSql(string $item): string
    {
        self::assertAlias($item);
        return "{$item}.advance_purchase_invoice_id IS NOT NULL AND {$item}.total_with_vat < 0";
    }

    /**
     * Nese konečná faktura `$final` odpočtový řádek zálohy z hlavičky? Jen pro vazbu jedinou
     * zálohou (uhrazená záloha v hlavičce, {@see LinkedAdvanceAmount}); faktura s víc zálohami
     * hlavičku nemá a její odpočty přepočítává {@see PurchaseAdvanceLinks::sync()}.
     */
    public static function finalHasDeductionSql(string $final): string
    {
        self::assertAlias($final);
        return "EXISTS (SELECT 1 FROM purchase_invoice_items adv_pii
                         WHERE adv_pii.purchase_invoice_id = {$final}.id
                           AND adv_pii.advance_purchase_invoice_id = {$final}.advance_purchase_invoice_id
                           AND adv_pii.total_with_vat < 0)";
    }

    /**
     * Živé DDKP zálohy `$advance` (alias zálohy): DDKP navázaný na zálohovou fakturu, nebo
     * záloha sama, je-li samostatným DDKP. „Živý" = ne koncept, ne storno, stejně jako
     * na vydané straně.
     */
    public static function advanceHasTaxDocumentSql(string $advance): string
    {
        self::assertAlias($advance);
        return "({$advance}.document_kind = 'tax_document' AND {$advance}.parent_purchase_invoice_id IS NULL
                     AND {$advance}.status NOT IN ('draft', 'cancelled')
                 OR EXISTS (SELECT 1 FROM purchase_invoices adv_td
                             WHERE adv_td.supplier_id = {$advance}.supplier_id
                               AND adv_td.parent_purchase_invoice_id = {$advance}.id
                               AND adv_td.document_kind = 'tax_document'
                               AND adv_td.status NOT IN ('draft', 'cancelled')))";
    }

    /**
     * Záloha z počátečních stavů (alias zálohy): zálohová faktura bez živého DDKP v systému,
     * jejíž DDKP i úhrada proběhly v předchozím programu. DPH z ní je uplatněná a na 314
     * leží jen základ, konečná faktura ji proto musí odečíst řádkem s DPH stejně jako zálohu
     * s DDKP. Dvě podoby:
     *   - doklad zastoupený v počátečních stavech vazbou na otevírací zápis
     *     ({@see OpeningBalanceDocuments}),
     *   - záloha převzatá jen s počátečním stavem účtu 314 bez vazby na doklad
     *     ({@see advanceBeforeAccountingStartSql()}), typicky převod z POHODY.
     */
    public static function advanceFromOpeningSql(string $advance): string
    {
        self::assertAlias($advance);
        return "({$advance}.document_kind = 'advance' AND NOT " . self::advanceHasTaxDocumentSql($advance) . '
                 AND NOT ' . OpeningBalanceDocuments::xlsxImportedSql('purchase_invoice', $advance) . '
                 AND (' . OpeningBalanceDocuments::inOpeningSql('purchase_invoice', $advance) . '
                      OR ' . self::advanceBeforeAccountingStartSql($advance) . '))';
    }

    /**
     * Uhrazená záloha s DUZP před začátkem účetnictví v MyÚčtu (`supplier.accounting_starts_on`),
     * kterou MyÚčto neeviduje jako uhrazenou (žádné párování s bankou ani pokladní doklad):
     * zaplatila se i vyúčtovala daňovým dokladem v předchozím programu a do MyÚčta přišla
     * jen jako doklad, její zůstatek na 314 nese počáteční stav účtu. Převod ji tak zapisuje
     * běžně: zálohový list s řádky v sazbě DPH, bez DDKP (ten zůstal v předchozím programu)
     * a s čerpáním převzatých konečných faktur po dvojicích, které odečítají jen základ (314)
     * a daň vracejí řádkem s DPH (343). Odečíst ji bez DPH by daň zálohy uplatnilo podruhé.
     *
     * DPH ze zálohy se uplatnila jen tehdy, když dodavatel i firma byli k jejímu DUZP plátci
     * DPH; jinak DDKP nevznikl a záloha se odečítá v hlavičce jako dosud. Výjimku (DPH
     * z převzaté zálohy se neuplatnila) řeší uživatel ručním zúčtováním, upozorní ho editor.
     */
    public static function advanceBeforeAccountingStartSql(string $advance): string
    {
        self::assertAlias($advance);
        $date = "COALESCE({$advance}.tax_date, {$advance}.issue_date)";
        $payer = VatStatusService::payerAtExpr(
            "{$advance}.supplier_id",
            $date,
            "(SELECT bas_sp.is_vat_payer FROM supplier bas_sp WHERE bas_sp.id = {$advance}.supplier_id)",
        );
        return "({$advance}.status = 'paid'
                 AND {$date} < (SELECT bas_s.accounting_starts_on FROM supplier bas_s WHERE bas_s.id = {$advance}.supplier_id)
                 AND COALESCE({$advance}.vendor_is_vat_payer,
                              (SELECT bas_c.is_vat_payer FROM clients bas_c WHERE bas_c.id = {$advance}.vendor_id), 1) = 1
                 AND {$payer} = 1
                 AND NOT EXISTS (SELECT 1 FROM payment_matches bas_pm
                                  WHERE bas_pm.supplier_id = {$advance}.supplier_id AND bas_pm.purchase_invoice_id = {$advance}.id)
                 AND NOT EXISTS (SELECT 1 FROM cash_documents bas_cd
                                  WHERE bas_cd.supplier_id = {$advance}.supplier_id AND bas_cd.purchase_invoice_id = {$advance}.id))";
    }

    /** Zálohu `$advance` musí konečná faktura odečíst odpočtovým řádkem (DDKP nebo počáteční stavy). */
    public static function advanceRequiresDeductionLineSql(string $advance): string
    {
        return '(' . self::advanceHasTaxDocumentSql($advance) . ' OR ' . self::advanceFromOpeningSql($advance) . ')';
    }

    /**
     * Musí konečná faktura `$final` odečíst zálohu `$advance` odpočtovým řádkem? Jako
     * {@see advanceRequiresDeductionLineSql()}, jen neplátce k DUZP konečné faktury daň
     * z DDKP neuplatnil (DDKP se mu neúčtuje), takže zálohu odečte v plné výši bez řádku.
     * Zaúčtovaný DDKP z doby registrace daň uplatnil a odpočet dál vyžaduje
     * (shodně s PostingService::nonPayerIgnoresTaxDocuments).
     *
     * Konečnou fakturu převzatou z předchozího programu ({@see TakenOverRecord}) u zálohy
     * uhrazené před začátkem účetnictví ({@see advanceBeforeAccountingStartSql()}) kontrola
     * nehlásí: odečetla ji v předchozím programu řádky, které převod neoznačuje vazbou
     * na zálohu, a daň z ní je v deníku převzatá tak, jak ji zaúčtoval zdroj.
     */
    public static function finalRequiresDeductionLineSql(string $final, string $advance): string
    {
        self::assertAlias($final);
        self::assertAlias($advance);
        $payer = VatStatusService::payerAtExpr(
            "{$final}.supplier_id",
            "COALESCE({$final}.tax_date, {$final}.issue_date)",
            "(SELECT req_s.is_vat_payer FROM supplier req_s WHERE req_s.id = {$final}.supplier_id)",
        );
        $opening = "({$advance}.document_kind = 'advance' AND NOT " . self::advanceHasTaxDocumentSql($advance) . '
                     AND NOT ' . OpeningBalanceDocuments::xlsxImportedSql('purchase_invoice', $advance) . '
                     AND (' . OpeningBalanceDocuments::inOpeningSql('purchase_invoice', $advance) . '
                          OR (' . self::advanceBeforeAccountingStartSql($advance) . '
                              AND NOT ' . TakenOverRecord::documentSql('purchase_invoice', $final) . ')))';
        return '(' . $opening . '
                 OR (' . self::advanceHasTaxDocumentSql($advance) . "
                     AND ({$payer} = 1
                          OR EXISTS (SELECT 1 FROM purchase_invoices req_td
                                      WHERE req_td.supplier_id = {$advance}.supplier_id
                                        AND req_td.document_kind = 'tax_document'
                                        AND req_td.status NOT IN ('draft', 'cancelled')
                                        AND req_td.booked_at IS NOT NULL
                                        AND (req_td.parent_purchase_invoice_id = {$advance}.id
                                             OR (req_td.id = {$advance}.id AND req_td.parent_purchase_invoice_id IS NULL))))))";
    }

    /** Je záloha zálohou z počátečních stavů ({@see advanceFromOpeningSql()})? */
    public function isOpeningAdvance(int $supplierId, int $advanceId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices a WHERE a.id = ? AND a.supplier_id = ? AND ' . self::advanceFromOpeningSql('a')
        );
        $stmt->execute([$advanceId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Proč je záloha z počátečních stavů ({@see advanceFromOpeningSql()}): `opening_entry` =
     * vazba na otevírací zápis, `before_accounting_start` = uhrazená před začátkem účetnictví
     * v MyÚčtu ({@see advanceBeforeAccountingStartSql()}), null = není z počátečních stavů.
     */
    public function openingAdvanceReason(int $supplierId, int $advanceId): ?string
    {
        if (!$this->isOpeningAdvance($supplierId, $advanceId)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices a WHERE a.id = ? AND a.supplier_id = ? AND '
                . OpeningBalanceDocuments::inOpeningSql('purchase_invoice', 'a')
        );
        $stmt->execute([$advanceId, $supplierId]);
        return $stmt->fetchColumn() !== false ? 'opening_entry' : 'before_accounting_start';
    }

    /** Odečítá se záloha odpočtovým řádkem (má živý DDKP, nebo je z počátečních stavů)? */
    public function requiresDeductionLine(int $supplierId, int $advanceId): bool
    {
        return $this->requiringDeductionLine($supplierId, [$advanceId]) !== [];
    }

    /**
     * Které ze záloh se odečítají odpočtovým řádkem ({@see requiresDeductionLine()})?
     *
     * @param list<int> $advanceIds
     * @return list<int>
     */
    public function requiringDeductionLine(int $supplierId, array $advanceIds): array
    {
        if ($advanceIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($advanceIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id FROM purchase_invoices a WHERE a.id IN ({$in}) AND a.supplier_id = ?
                AND (" . self::advanceHasTaxDocumentSql('a') . ' OR ' . self::advanceFromOpeningSql('a') . ')'
        );
        $stmt->execute([...$advanceIds, $supplierId]);
        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Dvojice konečná faktura × záloha s živým DDKP nebo z počátečních stavů
     * ({@see advanceFromOpeningSql()}), kde faktura odpočet té zálohy nenese: daň zálohy
     * je uplatněná a konečná faktura ji v plné výši uplatní podruhé. Faktura
     * s víc zálohami ({@see PurchaseAdvanceLinks}) se posuzuje po zálohách, takže chybějící
     * odpočet jediné z nich se ukáže i vedle odpočtů ostatních.
     * Bere se všechno s DUZP (bez DUZP datem vystavení) do `$to` včetně starších období,
     * aby šly dohledat i dřívější doklady. Vazbu na zálohu nese jen menšina dokladů, dotaz
     * proto vychází z vazeb firmy (`idx_pi_supplier_advance`, `ix_pad_advance`), ne ze
     * všech dokladů firmy.
     *
     * Faktura bez nároku na odpočet (`vat_deduction = 'none'`) daň podruhé uplatnit nemůže.
     *
     * `amount` = daň DDKP, kterou by faktura uplatnila podruhé (v měně dokladů).
     *
     * @return list<array{id:int, vendor_invoice_number:?string, varsymbol:?string, tax_date:?string,
     *                    advance_id:int, total_vat:float, tax_document_vat:float, amount:float}>
     */
    public function finalsMissingDeduction(int $supplierId, ?string $to): array
    {
        $where = '';
        $params = [$supplierId, $supplierId, $supplierId];
        if ($to !== null) {
            $where .= ' AND (f.tax_date <= ? OR (f.tax_date IS NULL AND f.issue_date <= ?))';
            $params[] = $to;
            $params[] = $to;
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.id, f.vendor_invoice_number, f.varsymbol, COALESCE(f.tax_date, f.issue_date) AS tax_date,
                    a.id AS advance_id, f.total_vat,
                    (SELECT COALESCE(SUM(td.total_vat), 0) FROM purchase_invoices td
                      WHERE td.supplier_id = a.supplier_id AND td.document_kind = 'tax_document'
                        AND td.status NOT IN ('draft', 'cancelled')
                        AND (td.parent_purchase_invoice_id = a.id OR (td.id = a.id AND td.parent_purchase_invoice_id IS NULL))
                    ) AS tax_document_vat
               FROM (" . PurchaseAdvanceLinks::linksSql('?') . ") l
               JOIN purchase_invoices f ON f.id = l.final_id
               JOIN purchase_invoices a ON a.id = l.advance_id AND a.supplier_id = f.supplier_id
              WHERE f.supplier_id = ? AND f.document_kind = 'invoice' AND f.status NOT IN ('draft', 'cancelled'){$where}
                AND f.vat_deduction <> 'none'
                AND " . self::finalRequiresDeductionLineSql('f', 'a') . '
                AND NOT ' . self::finalDeductsAdvanceSql('f', 'a.id') . '
              ORDER BY f.tax_date, f.id, a.id'
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $taxDocumentVat = round((float) $r['tax_document_vat'], 2);
            // Záloha z počátečních stavů DDKP v systému nemá: daň, kterou faktura uplatní
            // podruhé, je daň navrženého odpočtového řádku.
            $opening = $this->isOpeningAdvance($supplierId, (int) $r['advance_id']);
            $amount = $opening ? round(-(float) ($this->openingAdvanceLine($supplierId, (int) $r['advance_id'])['vat'] ?? 0.0), 2) : $taxDocumentVat;
            $out[] = [
                'id'                    => (int) $r['id'],
                'vendor_invoice_number' => $r['vendor_invoice_number'] !== null ? (string) $r['vendor_invoice_number'] : null,
                'varsymbol'             => $r['varsymbol'] !== null ? (string) $r['varsymbol'] : null,
                'tax_date'              => $r['tax_date'] !== null ? (string) $r['tax_date'] : null,
                'advance_id'            => (int) $r['advance_id'],
                'total_vat'             => round((float) $r['total_vat'], 2),
                'tax_document_vat'      => $taxDocumentVat,
                'amount'                => $amount,
                'opening_balance'       => $opening,
            ];
        }
        return $out;
    }

    /**
     * Jednotlivý doklad podle téže podmínky jako {@see finalsMissingDeduction()}: konečná
     * faktura navázaná na zálohu s živým DDKP bez odpočtu zálohy (hrozí dvojí odpočet DPH).
     */
    public function finalMissingDeduction(int $supplierId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM (" . PurchaseAdvanceLinks::linksSql('?') . ") l
               JOIN purchase_invoices f ON f.id = l.final_id
               JOIN purchase_invoices a ON a.id = l.advance_id AND a.supplier_id = f.supplier_id
              WHERE l.final_id = ? AND f.supplier_id = ? AND f.document_kind = 'invoice'
                AND " . self::finalRequiresDeductionLineSql('f', 'a') . '
                AND NOT ' . self::finalDeductsAdvanceSql('f', 'a.id') . '
              LIMIT 1'
        );
        $stmt->execute([$supplierId, $supplierId, $finalId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Nese konečná faktura `$final` (alias) odpočtový řádek zálohy `$advanceExpr`? */
    public static function finalDeductsAdvanceSql(string $final, string $advanceExpr): string
    {
        self::assertAlias($final);
        return "EXISTS (SELECT 1 FROM purchase_invoice_items adv_pii
                         WHERE adv_pii.purchase_invoice_id = {$final}.id
                           AND adv_pii.advance_purchase_invoice_id = {$advanceExpr}
                           AND adv_pii.total_with_vat < 0)";
    }

    /** Nese konečná faktura odpočtový řádek zálohy, kterou vyúčtovává? */
    public function finalHasDeduction(int $supplierId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM purchase_invoices f WHERE f.id = ? AND f.supplier_id = ? AND ' . self::finalHasDeductionSql('f')
        );
        $stmt->execute([$finalId, $supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Odpočtové řádky přijaté faktury (všechny označené, i ty, jejichž záloha nesedí
     * s hlavičkou; to posoudí volající).
     *
     * @return list<array{id:int, advance_purchase_invoice_id:int, total_without_vat:float, total_vat:float, total_with_vat:float, vat_rate_snapshot:float}>
     */
    public function deductionRows(int $purchaseInvoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT pii.id, pii.advance_purchase_invoice_id, pii.total_without_vat, pii.total_vat, pii.total_with_vat, pii.vat_rate_snapshot
               FROM purchase_invoice_items pii
              WHERE pii.purchase_invoice_id = ? AND ' . self::deductionLineSql('pii') . '
              ORDER BY pii.order_index, pii.id'
        );
        $stmt->execute([$purchaseInvoiceId]);
        return array_map(static fn (array $r): array => [
            'id'                          => (int) $r['id'],
            'advance_purchase_invoice_id' => (int) $r['advance_purchase_invoice_id'],
            'total_without_vat'           => (float) $r['total_without_vat'],
            'total_vat'                   => (float) $r['total_vat'],
            'vat_rate_snapshot'           => (float) $r['vat_rate_snapshot'],
            'total_with_vat'              => (float) $r['total_with_vat'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Živé DDKP zálohy (samostatný DDKP je DDKP sám sobě).
     *
     * @return list<array<string,mixed>> řádky purchase_invoices (id, vendor_invoice_number, varsymbol, currency_id, …)
     */
    public function taxDocuments(int $supplierId, int $advanceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT td.id, td.vendor_invoice_number, td.varsymbol, td.currency_id, td.exchange_rate,
                    td.total_without_vat, td.total_vat, td.total_with_vat
               FROM purchase_invoices td
              WHERE td.supplier_id = ? AND td.document_kind = 'tax_document'
                AND td.status NOT IN ('draft', 'cancelled')
                AND (td.parent_purchase_invoice_id = ? OR (td.id = ? AND td.parent_purchase_invoice_id IS NULL))
              ORDER BY td.id"
        );
        $stmt->execute([$supplierId, $advanceId, $advanceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Řádky odpočtu zálohy podle jejích živých DDKP: za každý DDKP a sazbu DPH jeden
     * záporný řádek se základem a daní DDKP (v měně dokladu). Záloha z počátečních stavů
     * bez DDKP dostane jeden navržený řádek ({@see openingAdvanceLine()}). Editor je vloží
     * do konečné faktury, popis řádku skládá podle jazyka uživatele.
     *
     * @return list<array{tax_document_id:?int, tax_document_number:?string, vat_rate_id:int, vat_rate:float,
     *                    vat_classification_code:?string, base:float, vat:float, gross:float, opening_balance:bool}>
     */
    public function linesFromTaxDocuments(int $supplierId, int $advanceId): array
    {
        $docs = $this->taxDocuments($supplierId, $advanceId);
        if ($docs === []) {
            $opening = $this->isOpeningAdvance($supplierId, $advanceId) ? $this->openingAdvanceLine($supplierId, $advanceId) : null;
            return $opening !== null ? [$opening] : [];
        }
        $byId = [];
        foreach ($docs as $doc) {
            $byId[(int) $doc['id']] = $doc;
        }
        $ids = implode(',', array_keys($byId));
        $stmt = $this->db->pdo()->query(
            "SELECT pii.purchase_invoice_id, pii.vat_rate_id, MAX(pii.vat_rate_snapshot) AS vat_rate,
                    MIN(pii.vat_classification_code) AS vat_classification_code,
                    SUM(pii.total_without_vat) AS base, SUM(pii.total_vat) AS vat
               FROM purchase_invoice_items pii
              WHERE pii.purchase_invoice_id IN ({$ids})
              GROUP BY pii.purchase_invoice_id, pii.vat_rate_id
              ORDER BY pii.purchase_invoice_id, MAX(pii.vat_rate_snapshot) DESC"
        );
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $base = round((float) $r['base'], 2);
            $vat = round((float) $r['vat'], 2);
            if ((int) round(($base + $vat) * 100) === 0) {
                continue;
            }
            $doc = $byId[(int) $r['purchase_invoice_id']];
            $number = trim((string) ($doc['vendor_invoice_number'] ?? ''));
            if ($number === '') {
                $number = trim((string) ($doc['varsymbol'] ?? '')) ?: '#' . (int) $doc['id'];
            }
            $out[] = [
                'tax_document_id'         => (int) $doc['id'],
                'tax_document_number'     => $number,
                'vat_rate_id'             => (int) $r['vat_rate_id'],
                'vat_rate'                => (float) $r['vat_rate'],
                'vat_classification_code' => $r['vat_classification_code'] !== null ? (string) $r['vat_classification_code'] : null,
                'base'                    => -$base,
                'vat'                     => -$vat,
                'gross'                   => -round($base + $vat, 2),
                'opening_balance'         => false,
            ];
        }
        return $out;
    }

    /**
     * Navržený odpočtový řádek zálohy z počátečních stavů ({@see advanceFromOpeningSql()}):
     * hrubá částka = částka zálohy, sazba z řádků zálohy (nese-li nějakou), jinak základní
     * sazba DPH k datu zálohy. Daň se dopočte shora z hrubé částky, základ je zbytek.
     * Dodavatel ji na konečné faktuře odečítá s DPH stejně jako zálohy s DDKP.
     *
     * @return array{tax_document_id:null, tax_document_number:null, vat_rate_id:int, vat_rate:float,
     *               vat_classification_code:null, base:float, vat:float, gross:float, opening_balance:true}|null
     */
    public function openingAdvanceLine(int $supplierId, int $advanceId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.total_with_vat, COALESCE(a.tax_date, a.issue_date) AS doc_date,
                    (SELECT pii.vat_rate_id FROM purchase_invoice_items pii
                      WHERE pii.purchase_invoice_id = a.id AND pii.vat_rate_snapshot > 0
                      ORDER BY pii.vat_rate_snapshot DESC, pii.id LIMIT 1) AS item_rate_id,
                    (SELECT MAX(pii.vat_rate_snapshot) FROM purchase_invoice_items pii
                      WHERE pii.purchase_invoice_id = a.id AND pii.vat_rate_snapshot > 0) AS item_rate
               FROM purchase_invoices a
              WHERE a.id = ? AND a.supplier_id = ?"
        );
        $stmt->execute([$advanceId, $supplierId]);
        $advance = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($advance === false) {
            return null;
        }
        $rateId = $advance['item_rate_id'] !== null ? (int) $advance['item_rate_id'] : null;
        $rate = $advance['item_rate'] !== null ? (float) $advance['item_rate'] : null;
        if ($rateId === null || $rate === null) {
            // Základní sazba = nejvyšší tuzemská sazba platná k datu zálohy.
            $base = $this->db->pdo()->prepare(
                "SELECT id, rate_percent FROM vat_rates
                  WHERE country = 'CZ' AND is_reverse_charge = 0 AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
                  ORDER BY rate_percent DESC, id LIMIT 1"
            );
            $base->execute([$advance['doc_date'], $advance['doc_date']]);
            $row = $base->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            $rateId = (int) $row['id'];
            $rate = (float) $row['rate_percent'];
        }
        $gross = round((float) $advance['total_with_vat'], 2);
        $vat = round($gross * $rate / (100 + $rate), 2);
        return [
            'tax_document_id'         => null,
            'tax_document_number'     => null,
            'vat_rate_id'             => $rateId,
            'vat_rate'                => $rate,
            'vat_classification_code' => null,
            'base'                    => -round($gross - $vat, 2),
            'vat'                     => -$vat,
            'gross'                   => -$gross,
            'opening_balance'         => true,
        ];
    }

    /**
     * Odečtení zálohy konečnou fakturou `$finalId` (0 = doklad ještě není uložený) po částech:
     * kolik záloha dává k odečtení, kolik už odečítají ostatní konečné faktury, kolik zbývá
     * a řádky odpočtu pro částku `$amount` s DPH (null = celý zbytek). Editor je vloží do faktury.
     * Takhle se odečítá záloha s DDKP (k odečtení = DDKP) i záloha z počátečních stavů
     * ({@see advanceFromOpeningSql()}, k odečtení = navržený řádek {@see openingAdvanceLine()}).
     *
     * Rozdělení na sazby DPH je sdílené s vydanou stranou ({@see AdvanceDrawAllocation}):
     * čerpání, které zálohu vyčerpá, bere přesný zbytek základu i částky s DPH každé
     * sazby, takže odpočty všech faktur dají dohromady přesně DDKP. Zbytek se počítá
     * z uložených odpočtových řádků ostatních faktur a z čerpání převodu a saldokonta
     * ({@see drawnByOthers()}). Dokud zálohu nikdo neodečítá a faktura bere celou, řádky jsou
     * za každý DDKP a sazbu zvlášť ({@see linesFromTaxDocuments()}); při postupném čerpání se
     * DDKP téže sazby sčítají. Ostatní zálohy (odečítá je hlavička) vrací prázdné řádky.
     *
     * `$invoiceTotal` = částka faktury s DPH před odpočtem téhle zálohy (editor posílá
     * neuložený stav); bez ní se u uložené faktury vezme z dokladu. Částečné čerpání nad ni
     * se odmítne, ledaže faktura je vyúčtování s přeplatkem ({@see assertPartialWithinInvoice()};
     * `$overpayment` z editoru, jinak příznak uložené faktury).
     *
     * @return array{tax_document:bool, opening_balance:bool, total:float, drawn:float, remaining:float, amount:float,
     *               lines:list<array<string,mixed>>}
     * @throws PurchaseAdvanceLinkException 422 částka mimo zbytek zálohy nebo nad částku faktury
     */
    public function drawdown(
        int $supplierId,
        int $advanceId,
        int $finalId = 0,
        ?float $amount = null,
        ?float $invoiceTotal = null,
        ?bool $overpayment = null,
    ): array {
        $docs = $this->taxDocuments($supplierId, $advanceId);
        $opening = $docs === [] && $this->isOpeningAdvance($supplierId, $advanceId);
        $groups = $this->deductionGroups($supplierId, $advanceId, $docs);
        if ($groups === []) {
            return ['tax_document' => $docs !== [], 'opening_balance' => $opening, 'total' => 0.0, 'drawn' => 0.0,
                'remaining' => 0.0, 'amount' => 0.0, 'lines' => $this->linesFromTaxDocuments($supplierId, $advanceId)];
        }
        $drawn = $this->drawnByOthers($supplierId, $advanceId, $finalId, $groups);
        $total = 0.0;
        $drawnGross = 0.0;
        $rest = [];
        foreach ($groups as $rateId => $g) {
            $total += $g['gross'];
            $restBase = round($g['base'] - ($drawn[$rateId]['base'] ?? 0.0), 2);
            $restGross = round($g['gross'] - ($drawn[$rateId]['gross'] ?? 0.0), 2);
            if ($restGross > AdvanceDrawAllocation::TOLERANCE) {
                $rest[$rateId] = ['base' => $restBase, 'gross' => $restGross] + $g;
            }
        }
        foreach ($drawn as $d) {
            $drawnGross += $d['gross'];
        }
        $total = round($total, 2);
        $drawnGross = round($drawnGross, 2);
        $available = 0.0;
        foreach ($rest as $r) {
            $available += $r['gross'];
        }
        $available = round($available, 2);
        $out = ['tax_document' => $docs !== [], 'opening_balance' => $opening, 'total' => $total, 'drawn' => $drawnGross, 'remaining' => $available];
        if ($available <= AdvanceDrawAllocation::TOLERANCE) {
            if ($amount === null) {
                return $out + ['amount' => 0.0, 'lines' => []];
            }
            throw new PurchaseAdvanceLinkException(
                'advance_overdrawn',
                sprintf('Záloha %s je už celá odečtená jinými konečnými fakturami (%s z %s).',
                    $this->advanceLabel($supplierId, $advanceId), self::money($drawnGross), self::money($total)),
                422,
            );
        }
        $amount ??= $available;
        if ($amount <= 0.0) {
            throw new PurchaseAdvanceLinkException('invalid_amount', 'Odečítaná částka zálohy musí být kladná.', 422);
        }
        if ($amount > $available + AdvanceDrawAllocation::TOLERANCE) {
            throw new PurchaseAdvanceLinkException(
                'advance_overdrawn',
                sprintf($opening
                    ? 'Ze zálohy %s zbývá k odečtení jen %s s DPH (záloha %s, ostatní faktury odečítají %s).'
                    : 'Ze zálohy %s zbývá k odečtení jen %s s DPH (daňové doklady k platbě %s, ostatní faktury odečítají %s).',
                    $this->advanceLabel($supplierId, $advanceId), self::money($available), self::money($total), self::money($drawnGross)),
                422,
            );
        }
        if ($finalId > 0) {
            $invoiceTotal ??= $this->invoiceTotalBefore($supplierId, $finalId, $advanceId);
            $overpayment ??= $this->finalAllowsOverpayment($supplierId, $finalId);
        }
        if ($invoiceTotal !== null) {
            self::assertPartialWithinInvoice(
                $this->advanceLabel($supplierId, $advanceId), $amount, $invoiceTotal,
                $amount >= $available - AdvanceDrawAllocation::TOLERANCE, AdvanceDrawAllocation::TOLERANCE,
                $overpayment ?? false,
            );
        }
        if ($drawn === [] && $amount >= $available - AdvanceDrawAllocation::TOLERANCE) {
            return $out + ['amount' => $available, 'lines' => $this->linesFromTaxDocuments($supplierId, $advanceId)];
        }
        $lines = [];
        foreach (AdvanceDrawAllocation::split($rest, $amount) as $rateId => $part) {
            $g = $rest[$rateId];
            if ($g['code_conflict']) {
                throw new PurchaseAdvanceLinkException(
                    'advance_partial_unsupported',
                    'Daňové doklady k záloze mají v jedné sazbě různé klasifikace DPH. Částečný odpočet takové zálohy '
                        . 'není podporovaný, odečtěte ji celou nebo upravte odpočtové řádky ručně.',
                    422,
                );
            }
            $lines[] = [
                'tax_document_id'         => count($g['documents']) === 1 ? $g['documents'][0] : null,
                'tax_document_number'     => $opening ? null : implode(', ', $g['numbers']),
                'vat_rate_id'             => $rateId,
                'vat_rate'                => $g['rate'],
                'vat_classification_code' => $g['code'],
                'base'                    => -$part['base'],
                'vat'                     => -round($part['gross'] - $part['base'], 2),
                'gross'                   => -$part['gross'],
                'opening_balance'         => $opening,
            ];
        }
        $drawGross = 0.0;
        foreach ($lines as $line) {
            $drawGross -= $line['gross'];
        }
        return $out + ['amount' => round($drawGross, 2), 'lines' => $lines];
    }

    /**
     * Skupiny po sazbách DPH, které záloha dává k odečtení odpočtovými řádky: řádky živých
     * DDKP ({@see taxDocumentRateGroups()}), u zálohy z počátečních stavů jediná skupina
     * navrženého řádku ({@see openingAdvanceLine()}). Ostatní zálohy (odečítá je hlavička)
     * nemají žádnou.
     *
     * @param list<array<string,mixed>>|null $docs {@see taxDocuments()}, null = načíst
     * @return array<int, array{base:float, gross:float, rate:float, code:?string, code_conflict:bool,
     *                          documents:list<int>, numbers:list<string>}>
     */
    private function deductionGroups(int $supplierId, int $advanceId, ?array $docs = null): array
    {
        $docs ??= $this->taxDocuments($supplierId, $advanceId);
        if ($docs !== []) {
            return $this->taxDocumentRateGroups($docs);
        }
        $line = $this->isOpeningAdvance($supplierId, $advanceId) ? $this->openingAdvanceLine($supplierId, $advanceId) : null;
        if ($line === null || (int) round($line['gross'] * 100) === 0) {
            return [];
        }
        return [$line['vat_rate_id'] => [
            'base' => -$line['base'], 'gross' => -$line['gross'], 'rate' => $line['vat_rate'], 'code' => null,
            'code_conflict' => false, 'documents' => [], 'numbers' => [],
        ]];
    }

    /**
     * Kolik záloha dává k odečtení odpočtovými řádky s DPH v její měně: DDKP, u zálohy
     * z počátečních stavů celá záloha. 0 = zálohu odečítá hlavička.
     */
    public function deductionTotal(int $supplierId, int $advanceId): float
    {
        $sum = 0.0;
        foreach ($this->deductionGroups($supplierId, $advanceId) as $g) {
            $sum += $g['gross'];
        }
        return round($sum, 2);
    }

    /**
     * Odpočet zálohy na ostatních konečných fakturách (bez `$finalId`), po sazbách DPH v měně
     * zálohy jako kladná čísla. Dvě složky:
     *   - odpočtové řádky ({@see otherDrawRows()}): stornované faktury se nepočítají, koncepty
     *     ano, jejich řádky už zálohu odečítají a dvě faktury nesmí vzít tentýž zbytek (stejně
     *     jako na vydané straně, AdvancePartialDrawdown::drawnGroups),
     *   - čerpání z převodu a ze saldokonta ({@see PurchaseAdvanceDraw::ledgerDrawnByOthers()}):
     *     nese jen částku, o kterou faktura snížila zálohu na 314, tedy základ (daň zálohy
     *     čerpal DDKP). Na sazby se rozdělí v poměru zbývajícího základu skupin a daň se
     *     dopočte sazbou ({@see AdvanceDrawAllocation::split()}). Bez toho by záloha čerpaná
     *     převzatými fakturami ukazovala celý DDKP jako zbytek a šla by odečíst podruhé.
     *
     * @param array<int, array{base:float, gross:float, rate:float}>|null $groups {@see deductionGroups()}, null = načíst
     * @return array<int, array{base:float, vat:float, gross:float}>
     */
    public function drawnByOthers(int $supplierId, int $advanceId, int $finalId, ?array $groups = null): array
    {
        $out = [];
        foreach ($this->otherDrawRows($supplierId, $advanceId, $finalId) as $r) {
            $rateId = $r['vat_rate_id'];
            $out[$rateId] ??= ['base' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
            $out[$rateId]['base'] = round($out[$rateId]['base'] + $r['base'], 2);
            $out[$rateId]['vat'] = round($out[$rateId]['vat'] + $r['vat'], 2);
            $out[$rateId]['gross'] = round($out[$rateId]['gross'] + $r['gross'], 2);
        }
        foreach ($this->ledgerAllocation($supplierId, $advanceId, $finalId, $out, $groups)['groups'] as $rateId => $part) {
            $out[$rateId] ??= ['base' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
            $out[$rateId]['base'] = round($out[$rateId]['base'] + $part['base'], 2);
            $out[$rateId]['vat'] = round($out[$rateId]['vat'] + $part['gross'] - $part['base'], 2);
            $out[$rateId]['gross'] = round($out[$rateId]['gross'] + $part['gross'], 2);
        }
        return $out;
    }

    /** Σ odpočtu zálohy s DPH na ostatních konečných fakturách ({@see drawnByOthers()}), v měně zálohy. */
    public function drawnGrossByOthers(int $supplierId, int $advanceId, int $finalId): float
    {
        $sum = 0.0;
        foreach ($this->drawnByOthers($supplierId, $advanceId, $finalId) as $d) {
            $sum += $d['gross'];
        }
        return round($sum, 2);
    }

    /**
     * Odpočet zálohy ostatními konečnými fakturami ({@see drawnByOthers()}) v Kč: odpočtové
     * řádky každé faktury jejím kurzem stejně jako její zaúčtování, čerpání převodu
     * a saldokonta korunami, o které snížilo účet zálohy (daň jeho podílem).
     *
     * @return array{base:float, vat:float}
     */
    public function drawnByOthersCzk(int $supplierId, int $advanceId, int $finalId): array
    {
        $base = 0.0;
        $vat = 0.0;
        $lines = [];
        foreach ($this->otherDrawRows($supplierId, $advanceId, $finalId) as $r) {
            $base += round($r['base'] * $r['rate'], 2);
            $vat += round($r['vat'] * $r['rate'], 2);
            $lines[$r['vat_rate_id']] ??= ['base' => 0.0, 'vat' => 0.0, 'gross' => 0.0];
            $lines[$r['vat_rate_id']]['base'] += $r['base'];
            $lines[$r['vat_rate_id']]['gross'] += $r['gross'];
        }
        $ledger = $this->ledgerAllocation($supplierId, $advanceId, $finalId, $lines);
        if ($ledger['groups'] !== []) {
            $rate = $ledger['foreign'] > 0.0 ? $ledger['czk'] / $ledger['foreign'] : 1.0;
            $base += $ledger['czk'];
            foreach ($ledger['groups'] as $part) {
                $vat += round(($part['gross'] - $part['base']) * $rate, 2);
            }
        }
        return ['base' => round($base, 2), 'vat' => round($vat, 2)];
    }

    /**
     * Čerpání zálohy převodem a saldokontem rozdělené na sazby DPH (`groups`, kladná čísla
     * v měně zálohy) a jeho výše na 314 v měně zálohy (`foreign`) a v Kč (`czk`).
     *
     * @param array<int, array{base:float, gross:float}> $linesDrawn odpočtové řádky ostatních faktur po sazbách
     * @param array<int, array{base:float, gross:float, rate:float}>|null $groups {@see deductionGroups()}, null = načíst
     * @return array{groups:array<int, array{base:float, gross:float}>, foreign:float, czk:float}
     */
    private function ledgerAllocation(int $supplierId, int $advanceId, int $finalId, array $linesDrawn, ?array $groups = null): array
    {
        $ledger = (new PurchaseAdvanceDraw($this->db))->ledgerDrawnByOthers($supplierId, $advanceId, $finalId);
        if ($ledger['foreign'] <= AdvanceDrawAllocation::TOLERANCE) {
            return ['groups' => [], 'foreign' => 0.0, 'czk' => 0.0];
        }
        $rest = [];
        foreach ($groups ?? $this->deductionGroups($supplierId, $advanceId) as $rateId => $g) {
            $restBase = round($g['base'] - ($linesDrawn[$rateId]['base'] ?? 0.0), 2);
            $restGross = round($g['gross'] - ($linesDrawn[$rateId]['gross'] ?? 0.0), 2);
            if ($restBase > AdvanceDrawAllocation::TOLERANCE && $restGross > AdvanceDrawAllocation::TOLERANCE) {
                $rest[$rateId] = ['base' => $restBase, 'gross' => $restGross, 'rate' => $g['rate']];
            }
        }
        return [
            'groups'  => AdvanceDrawAllocation::split($rest, $ledger['foreign'], AdvanceDrawAllocation::BASIS_NET),
            'foreign' => $ledger['foreign'],
            'czk'     => $ledger['czk'],
        ];
    }

    /** Σ živých DDKP zálohy s DPH v jejich měně. */
    public function taxDocumentGross(int $supplierId, int $advanceId): float
    {
        $sum = 0.0;
        foreach ($this->taxDocuments($supplierId, $advanceId) as $doc) {
            $sum += (float) $doc['total_with_vat'];
        }
        return round($sum, 2);
    }

    /**
     * Odpočty záloh s DDKP a záloh z počátečních stavů na faktuře `$finalId` spolu
     * s ostatními konečnými fakturami (i čerpáním převodu a saldokonta) nesmí převýšit, co
     * záloha dává k odečtení ({@see deductionTotal()}), s tolerancí {@see DRAW_TOLERANCE}.
     * Volá se při každém uložení řádků a vazby ({@see PurchaseAdvanceLinks::sync()}) a při
     * vrácení faktury ze storna (její odpočty se tím znovu oživí, proto se tu stav faktury
     * neposuzuje).
     *
     * @throws PurchaseAdvanceLinkException 422 s čísly pro uživatele
     */
    public function assertDrawsWithinTaxDocuments(int $supplierId, int $finalId): void
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pii.advance_purchase_invoice_id AS advance_id, -SUM(pii.total_with_vat) AS gross
               FROM purchase_invoice_items pii
               JOIN purchase_invoices f ON f.id = pii.purchase_invoice_id
              WHERE pii.purchase_invoice_id = ? AND f.supplier_id = ?
                AND " . self::deductionLineSql('pii') . '
              GROUP BY pii.advance_purchase_invoice_id'
        );
        $stmt->execute([$finalId, $supplierId]);
        $overpayment = $this->finalAllowsOverpayment($supplierId, $finalId);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $advanceId = (int) $row['advance_id'];
            $total = $this->deductionTotal($supplierId, $advanceId);
            if ($total <= 0.0) {
                continue;
            }
            $own = round((float) $row['gross'], 2);
            $others = $this->drawnGrossByOthers($supplierId, $advanceId, $finalId);
            self::assertPartialWithinInvoice(
                $this->advanceLabel($supplierId, $advanceId),
                $own,
                $this->invoiceTotalBefore($supplierId, $finalId, $advanceId),
                $own + $others >= $total - self::DRAW_TOLERANCE,
                self::DRAW_TOLERANCE,
                $overpayment,
            );
            if ($own + $others > $total + self::DRAW_TOLERANCE) {
                $opening = $this->taxDocuments($supplierId, $advanceId) === [];
                throw new PurchaseAdvanceLinkException(
                    'advance_overdeducted',
                    sprintf(
                        $opening
                            ? 'Odpočet zálohy %s (%s) převyšuje její zbytek: záloha %s, ostatní konečné faktury odečítají %s, '
                                . 'zbývá %s. Opravte odpočtové řádky.'
                            : 'Odpočet zálohy %s (%s) převyšuje zbytek jejích daňových dokladů k platbě: DDKP %s, ostatní konečné '
                                . 'faktury odečítají %s, zbývá %s. Opravte odpočtové řádky.',
                        $this->advanceLabel($supplierId, $advanceId),
                        self::money($own),
                        self::money($total),
                        self::money($others),
                        self::money(max(0.0, round($total - $others, 2))),
                    ),
                    422,
                );
            }
        }
    }

    /**
     * Částečné čerpání zálohy nesmí převýšit částku konečné faktury s DPH před odpočtem
     * téhle zálohy: faktura by jinak ze zálohy vzala víc, než sama fakturuje, a zbytek by
     * zůstal jako přeplatek uprostřed čerpání. Částka před odpočtem téhle zálohy už je
     * snížená o odpočty ostatních záloh, takže dohromady odpočty fakturu nepřevýší.
     *
     * Výjimky (vyúčtování s přeplatkem, dodavatel rozdíl vrací):
     *   - čerpání, které zálohu vyčerpá,
     *   - faktura výslovně označená jako vyúčtování s přeplatkem (`$overpayment`,
     *     `purchase_invoices.advance_overpayment`): vyúčtování energií odečítá části víc záloh
     *     podle odběrných míst a výsledek bývá záporný. Přeplatek pak zůstane jako záporná
     *     částka k úhradě a pohledávka za dodavatelem na 321.
     * Stejné pravidlo hlídá zaúčtování (PostingService::appendPartialDeductedAdvanceSettlementPurchase).
     *
     * @throws PurchaseAdvanceLinkException 422
     */
    public static function assertPartialWithinInvoice(
        string $advanceLabel,
        float $draw,
        float $invoiceTotal,
        bool $exhausts,
        float $tolerance,
        bool $overpayment = false,
    ): void {
        if ($exhausts || $overpayment || $draw <= $invoiceTotal + $tolerance) {
            return;
        }
        throw new PurchaseAdvanceLinkException(
            'advance_exceeds_invoice',
            sprintf(
                'Odpočet zálohy %s (%s s DPH) převyšuje částku faktury %s s DPH. Část zálohy lze odečíst nejvýš do částky '
                    . 'faktury; víc jen tehdy, když faktura odečítá celý zbytek zálohy, nebo když fakturu označíte jako '
                    . 'vyúčtování s přeplatkem (v editoru u záloh). Přeplatek pak dodavatel vrací.',
                $advanceLabel,
                self::money($draw),
                self::money(max(0.0, $invoiceTotal)),
            ),
            422,
        );
    }

    /** Je konečná faktura označená jako vyúčtování s přeplatkem (`advance_overpayment`)? */
    public function finalAllowsOverpayment(int $supplierId, int $finalId): bool
    {
        if ($finalId <= 0) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('SELECT advance_overpayment FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$finalId, $supplierId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** Částka konečné faktury s DPH před odpočtem zálohy `$advanceId` (v měně faktury). */
    private function invoiceTotalBefore(int $supplierId, int $finalId, int $advanceId): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT f.total_with_vat - COALESCE((SELECT SUM(pii.total_with_vat) FROM purchase_invoice_items pii
                                                   WHERE pii.purchase_invoice_id = f.id AND pii.advance_purchase_invoice_id = ?
                                                     AND ' . self::deductionLineSql('pii') . '), 0)
               FROM purchase_invoices f WHERE f.id = ? AND f.supplier_id = ?'
        );
        $stmt->execute([$advanceId, $finalId, $supplierId]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    /**
     * Odpočtové řádky zálohy na ostatních nestornovaných konečných fakturách firmy po
     * fakturách a sazbách (kladná čísla v měně zálohy, `rate` = kurz faktury do Kč).
     * Jde po indexu ix_pii_advance_purchase_invoice.
     *
     * @return list<array{final_id:int, vat_rate_id:int, base:float, vat:float, gross:float, rate:float}>
     */
    private function otherDrawRows(int $supplierId, int $advanceId, int $finalId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT f.id AS final_id, pii.vat_rate_id, cur.code AS currency_code, f.exchange_rate,
                    -SUM(pii.total_without_vat) AS base, -SUM(pii.total_vat) AS vat, -SUM(pii.total_with_vat) AS gross
               FROM purchase_invoice_items pii
               JOIN purchase_invoices f ON f.id = pii.purchase_invoice_id
               JOIN currencies cur ON cur.id = f.currency_id
              WHERE pii.advance_purchase_invoice_id = ? AND pii.purchase_invoice_id <> ?
                AND f.supplier_id = ? AND f.document_kind = 'invoice' AND f.status <> 'cancelled'
                AND " . self::deductionLineSql('pii') . '
              GROUP BY f.id, pii.vat_rate_id, cur.code, f.exchange_rate
              ORDER BY f.id, pii.vat_rate_id'
        );
        $stmt->execute([$advanceId, $finalId, $supplierId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $rate = strtoupper((string) $r['currency_code']) === 'CZK' || (float) $r['exchange_rate'] <= 0.0 ? 1.0 : (float) $r['exchange_rate'];
            $out[] = [
                'final_id'    => (int) $r['final_id'],
                'vat_rate_id' => (int) $r['vat_rate_id'],
                'base'        => round((float) $r['base'], 2),
                'vat'         => round((float) $r['vat'], 2),
                'gross'       => round((float) $r['gross'], 2),
                'rate'        => $rate,
            ];
        }
        return $out;
    }

    /**
     * Řádky živých DDKP po sazbách DPH (všechny DDKP zálohy dohromady): základ, částka
     * s DPH, sazba, klasifikace a čísla DDKP do popisu řádku. Dva různé kódy v jedné sazbě
     * nejde při částečném odpočtu rozdělit jednoznačně (`code_conflict`).
     *
     * @param list<array<string,mixed>> $docs {@see taxDocuments()}
     * @return array<int, array{base:float, gross:float, rate:float, code:?string, code_conflict:bool,
     *                          documents:list<int>, numbers:list<string>}>
     */
    private function taxDocumentRateGroups(array $docs): array
    {
        $byId = [];
        foreach ($docs as $doc) {
            $byId[(int) $doc['id']] = $doc;
        }
        $ids = implode(',', array_keys($byId));
        $stmt = $this->db->pdo()->query(
            "SELECT pii.purchase_invoice_id, pii.vat_rate_id, pii.vat_rate_snapshot, pii.vat_classification_code,
                    pii.total_without_vat, pii.total_with_vat
               FROM purchase_invoice_items pii
              WHERE pii.purchase_invoice_id IN ({$ids})
              ORDER BY pii.purchase_invoice_id, pii.id"
        );
        $groups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $rateId = (int) $r['vat_rate_id'];
            $docId = (int) $r['purchase_invoice_id'];
            $groups[$rateId] ??= ['base' => 0.0, 'gross' => 0.0, 'rate' => (float) $r['vat_rate_snapshot'], 'code' => null,
                'code_conflict' => false, 'documents' => [], 'numbers' => []];
            $groups[$rateId]['base'] += (float) $r['total_without_vat'];
            $groups[$rateId]['gross'] += (float) $r['total_with_vat'];
            $groups[$rateId]['rate'] = max($groups[$rateId]['rate'], (float) $r['vat_rate_snapshot']);
            $code = $r['vat_classification_code'] !== null ? (string) $r['vat_classification_code'] : null;
            if ($code !== null) {
                if ($groups[$rateId]['code'] !== null && $groups[$rateId]['code'] !== $code) {
                    $groups[$rateId]['code_conflict'] = true;
                }
                $groups[$rateId]['code'] ??= $code;
            }
            if (!in_array($docId, $groups[$rateId]['documents'], true)) {
                $groups[$rateId]['documents'][] = $docId;
                $doc = $byId[$docId];
                $number = trim((string) ($doc['vendor_invoice_number'] ?? ''));
                if ($number === '') {
                    $number = trim((string) ($doc['varsymbol'] ?? '')) ?: '#' . $docId;
                }
                $groups[$rateId]['numbers'][] = $number;
            }
        }
        foreach ($groups as $rateId => $g) {
            $groups[$rateId]['base'] = round($g['base'], 2);
            $groups[$rateId]['gross'] = round($g['gross'], 2);
            if ((int) round($groups[$rateId]['gross'] * 100) === 0) {
                unset($groups[$rateId]);
            }
        }
        return $groups;
    }

    private function advanceLabel(int $supplierId, int $advanceId): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(NULLIF(vendor_invoice_number, ''), NULLIF(varsymbol, ''), CONCAT('#', id))
               FROM purchase_invoices WHERE id = ? AND supplier_id = ?"
        );
        $stmt->execute([$advanceId, $supplierId]);
        $label = $stmt->fetchColumn();
        return $label !== false ? (string) $label : '#' . $advanceId;
    }

    private static function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }

    /**
     * Konečná faktura s odpočtovým řádkem zálohy zálohu v hlavičce (`advance_paid_amount`)
     * neodečítá: odpočet už snížil celkovou částku a `amount_to_pay` by zálohu odečetl
     * podruhé. Vynuluje ji, vrací true, když se něco změnilo.
     */
    public function clearHeaderAdvanceWhenDeducted(int $supplierId, int $finalId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE purchase_invoices f SET f.advance_paid_amount = 0
              WHERE f.id = ? AND f.supplier_id = ? AND f.advance_paid_amount <> 0 AND ' . self::finalHasDeductionSql('f')
        );
        $stmt->execute([$finalId, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    private static function assertAlias(string $alias): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $alias) !== 1) {
            throw new \InvalidArgumentException('Neplatný alias.');
        }
    }
}
