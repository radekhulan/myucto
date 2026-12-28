<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\IssuedCzkAmounts;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockReportService;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Support\Sql\IssuedSettledExpr;
use MyInvoice\Support\Sql\PurchaseSettledExpr;

/**
 * Podklady pro přechodový můstek §7b → §24 ZDP (příloha č. 3 zákona o daních z
 * příjmů) při přepnutí `accounting_mode` z `tax_evidence` na `double_entry`
 * (Epic DE, audit 2026-07 G7). READ-ONLY: dodá seznam neuhrazených vydaných
 * (pohledávky) a přijatých (závazky) faktur k danému datu a jejich součty v Kč
 * + orientační hodnotu skladu, pokud má firma modul Sklad zapnutý.
 *
 * Vlastní úpravu základu daně a její zanesení do přiznání dělá účetní ručně —
 * systém sestavu nezaúčtovává ani sám nijak neuplatňuje.
 *
 * Predikáty vycházejí z {@see \MyInvoice\Service\Crm\CrmAggregationService}
 * (agingReceivables/agingPayables), ale na rozdíl od nich rekonstruují stav
 * ÚHRADY K DATU `$asOf` (z `invoice_payments.paid_on` / `purchase_invoices.paid_at`),
 * ne aktuální `status`/`paid_total` — jinak by sestava spuštěná až po přechodu
 * vynechávala doklady uhrazené mezitím.
 */
final class TransitionReportService
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockReportService $stock,
        private readonly TaxConstantsRepository $constants,
    ) {}

    /**
     * @return array{
     *   as_of: string,
     *   receivables: list<array{id:int,doc_no:string,vendor_doc_no:string,partner:string,currency:string,amount:float,amount_czk:float,issue_date:string,due_date:string}>,
     *   payables: list<array{id:int,doc_no:string,vendor_doc_no:string,partner:string,currency:string,amount:float,amount_czk:float,issue_date:string,due_date:string}>,
     *   totals: array{receivables_czk:float, payables_czk:float, net_adjustment_czk:float},
     *   inventory: array{enabled:bool, value_czk:?float, note:string}
     * }
     */
    public function build(int $supplierId, string $asOf, string $direction = 'tax_to_accounting'): array
    {
        $receivables = $this->unpaidReceivables($supplierId, $asOf);
        $payables    = $this->unpaidPayables($supplierId, $asOf);
        $advancesPaid = $this->advancesPaid($supplierId, $asOf);
        $advancesReceived = $this->advancesReceived($supplierId, $asOf);
        $inventory = $this->inventory($supplierId, $asOf, $direction);

        $receivablesCzk = round((float) array_sum(array_column($receivables, 'amount_czk')), 2);
        $payablesCzk    = round((float) array_sum(array_column($payables, 'amount_czk')), 2);
        $advancesPaidCzk = round((float) array_sum(array_column($advancesPaid, 'amount_czk')), 2);
        $advancesReceivedCzk = round((float) array_sum(array_column($advancesReceived, 'amount_czk')), 2);
        $inventoryCzk = round((float) ($inventory['value_czk'] ?? 0), 2);
        $maxYears = (int) ($this->constants->forYear((int) substr($asOf, 0, 4))['transition_receivables_max_years'] ?? 9);

        $toAccounting = $direction === 'tax_to_accounting';
        $netAdjustment = $toAccounting
            ? $receivablesCzk + $inventoryCzk + $advancesPaidCzk - $payablesCzk - $advancesReceivedCzk
            : $payablesCzk + $advancesReceivedCzk - $receivablesCzk - $advancesPaidCzk - $inventoryCzk;

        $result = [
            'as_of'       => $asOf,
            'direction'   => $direction,
            'legal_basis' => $toAccounting ? 'Příloha č. 3 ZDP' : 'Příloha č. 2 ZDP',
            'receivables' => $receivables,
            'payables'    => $payables,
            'advances_paid' => $advancesPaid,
            'advances_received' => $advancesReceived,
            'totals'      => [
                'receivables_czk'    => $receivablesCzk,
                'payables_czk'       => $payablesCzk,
                'advances_paid_czk' => $advancesPaidCzk,
                'advances_received_czk' => $advancesReceivedCzk,
                'inventory_czk' => $inventoryCzk,
                'net_adjustment_czk' => round($netAdjustment, 2),
            ],
            'inventory' => $inventory,
            'valuables' => ['value_czk' => null, 'note' => 'Ceniny k datu přechodu doplňte ručně.'],
        ];

        if ($toAccounting) {
            $result['receivables_spread'] = [
                'max_years' => $maxYears,
                'annual_czk' => $maxYears > 0 ? round($receivablesCzk / $maxYears, 2) : $receivablesCzk,
                'note' => 'Pohledávky lze podle § 23 odst. 14 ZDP rozložit nejvýše do uvedeného počtu zdaňovacích období.',
            ];
        }

        return $result;
    }

    /**
     * Pohledávky NEUHRAZENÉ K DATU `$asOf` (ne k dnešku) — zůstatek dopočten
     * z `invoice_payments.paid_on <= $asOf`, ne z aktuálního `i.paid_total`/`i.status`,
     * aby sestava spuštěná měsíce po přechodu neztratila fakturu uhrazenou až PO
     * `$asOf` (viz review Fáze G — status-based filtr by ji dnes vynechal jako
     * "paid" a podhodnotil by úpravu základu daně).
     *
     * @return list<array{id:int,doc_no:string,vendor_doc_no:string,partner:string,currency:string,amount:float,amount_czk:float,issue_date:string,due_date:string}>
     */
    private function unpaidReceivables(int $supplierId, string $asOf): array
    {
        // paid_before: faktury s aspoň jedním řádkem invoice_payments (běžný
        // případ, vč. backfillu migrace 0108) počítají zaplaceno k $asOf ze
        // součtu plateb do toho data; faktury BEZ žádného řádku (legacy okrajový
        // případ) padnou na fallback dle status='paid'+paid_at, ať se nikdy
        // netiše nezapočtou jako neuhrazené, když ve skutečnosti zaplacené jsou.
        // Úhrada dobropisu se eviduje kladně, k záporné částce k úhradě se proto odečítá
        // se znaménkem dokladu; vrácené peníze úhradu snižují (IssuedSettledExpr).
        $paidBefore = self::receivedAsOfSql();
        $sql = "
            SELECT t.id, t.doc_no, t.partner, t.currency, t.exchange_rate, t.issue_date, t.due_date,
                   t.amount_to_pay, t.paid_before, t.import_amount_to_pay_czk,
                   (t.amount_to_pay - t.paid_before) AS amount
              FROM (
                SELECT i.id, COALESCE(i.varsymbol, '') AS doc_no, COALESCE(cl.company_name, '') AS partner,
                       COALESCE(cur.code, 'CZK') AS currency,
                       COALESCE(i.amount_to_pay, 0) AS amount_to_pay,
                       {$paidBefore} AS paid_before,
                       i.exchange_rate, i.import_amount_to_pay_czk,
                       i.issue_date, i.due_date, i.invoice_type
                  FROM invoices i
             LEFT JOIN currencies cur ON cur.id = i.currency_id
             LEFT JOIN clients cl    ON cl.id = i.client_id
                 WHERE i.supplier_id = ?
                   AND i.status IN ('issued', 'sent', 'reminded', 'paid')
                   AND i.invoice_type NOT IN ('proforma','rent_calendar','advance_calendar')
                   AND i.issue_date <= ?
              ) t
             WHERE (t.invoice_type NOT IN ('invoice', 'proforma', 'tax_document') AND ABS(t.amount_to_pay - t.paid_before) >= 0.005)
                OR t.amount_to_pay - t.paid_before > 0
          ORDER BY t.issue_date, t.id
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$asOf, $asOf, $asOf, $asOf, $supplierId, $asOf]);
        return $this->mapRows($stmt->fetchAll(\PDO::FETCH_ASSOC), $asOf);
    }

    /**
     * Závazky NEUHRAZENÉ K DATU `$asOf`: `status='paid'` se počítá jako neuhrazený zpětně
     * k `$asOf`, pokud k úhradě došlo AŽ PO `$asOf`. Částečné úhrady (banka, pokladna,
     * zápočty) se berou k témuž dni, v měně dokladu a se znaménkem ({@see PurchaseSettledExpr}):
     * vratka od dodavatele závazek zvyšuje a nevyplacený přijatý dobropis závazky snižuje,
     * stejně jako vydaný dobropis snižuje pohledávky.
     *
     * @return list<array{id:int,doc_no:string,vendor_doc_no:string,partner:string,currency:string,amount:float,amount_czk:float,issue_date:string,due_date:string}>
     */
    private function unpaidPayables(int $supplierId, string $asOf): array
    {
        $open = self::openPayableSql();
        $sql = "
            SELECT pi.id, COALESCE(NULLIF(pi.varsymbol, ''), pi.vendor_invoice_number, '') AS doc_no,
                   COALESCE(pi.vendor_invoice_number, '') AS vendor_doc_no, COALESCE(v.company_name, '') AS partner,
                   COALESCE(cur.code, 'CZK') AS currency,
                   {$open} AS amount,
                   pi.exchange_rate,
                   pi.issue_date, pi.due_date
              FROM purchase_invoices pi
         LEFT JOIN currencies cur ON cur.id = pi.currency_id
         LEFT JOIN clients v     ON v.id = pi.vendor_id
             WHERE pi.supplier_id = ?
               AND pi.status IN ('received', 'booked', 'paid')
               AND pi.document_kind NOT IN ('advance', 'tax_document')
               AND (pi.status != 'paid' OR pi.paid_at IS NULL OR pi.paid_at > ?)
               AND pi.issue_date <= ?
            HAVING amount <> 0
          ORDER BY pi.issue_date, pi.id
        ";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([...array_fill(0, substr_count($open, '?'), $asOf), $supplierId, $asOf, $asOf]);
        return $this->mapRows($stmt->fetchAll(\PDO::FETCH_ASSOC), $asOf);
    }

    /** Uhrazeno na vydaném dokladu (`i`) k rozhodnému dni se znaménkem dokladu. Všechny placeholdery jsou rozhodný den. */
    public static function receivedAsOfSql(): string
    {
        return "IF(EXISTS (SELECT 1 FROM invoice_payments ip WHERE ip.supplier_id = i.supplier_id AND ip.invoice_id = i.id),
                   IF(i.total_with_vat < 0, -1, 1) * " . IssuedSettledExpr::paid('i', true) . ",
                   IF(i.status = 'paid' AND i.paid_at IS NOT NULL AND i.paid_at <= ?, i.amount_to_pay, 0))";
    }

    /** Otevřená část přijatého dokladu (`pi`, měna `cur`) k rozhodnému dni. Všechny placeholdery jsou rozhodný den. */
    public static function openPayableSql(): string
    {
        $toPay = 'COALESCE(pi.amount_to_pay, pi.total_with_vat, 0)';
        return "IF({$toPay} < 0, -1, 1) * GREATEST(IF({$toPay} < 0, -1, 1) * ({$toPay}
                  - " . PurchaseSettledExpr::outsideSettledAsOf('pi') . ' - ' . self::purchasePaidAsOfSql()
            . ' - (' . PurchaseSettledExpr::offsetSettledAsOf('pi') . ')), 0)';
    }

    /** Úhrady přijatého dokladu (`pi`, měna `cur`) bankou a pokladnou k rozhodnému dni, vratka záporně. DVA placeholdery. */
    private static function purchasePaidAsOfSql(): string
    {
        return "(COALESCE((SELECT SUM(" . PurchaseSettledExpr::bankAmountSql('pm', 'bt', 'bs', 'pi', 'cur') . ")
                             FROM payment_matches pm
                             JOIN bank_transactions bt ON bt.id = pm.bank_transaction_id
                             JOIN bank_statements bs ON bs.id = bt.statement_id
                            WHERE pm.supplier_id = pi.supplier_id AND pm.purchase_invoice_id = pi.id AND bt.posted_at <= ?), 0)
               + COALESCE((SELECT SUM(" . PurchaseSettledExpr::cashAmountSql('cd', 'pi', 'cur') . ")
                             FROM cash_documents cd
                            WHERE cd.supplier_id = pi.supplier_id AND cd.purchase_invoice_id = pi.id AND cd.status = 'posted' AND cd.issue_date <= ?), 0))";
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array{id:int,doc_no:string,vendor_doc_no:string,partner:string,currency:string,amount:float,amount_czk:float,issue_date:string,due_date:string}>
     */
    private function mapRows(array $rows, string $asOf): array
    {
        return array_map(function (array $r) use ($asOf): array {
            $currency = (string) $r['currency'];
            $amount   = round((float) $r['amount'], 2);
            $fallback = $r['exchange_rate'] === null ? null : (float) $r['exchange_rate'];
            $amountCzk = ($r['import_amount_to_pay_czk'] ?? null) === null
                ? round($amount * ($currency === 'CZK' ? 1.0 : $this->rateAt($currency, $asOf, $fallback)), 2)
                : IssuedCzkAmounts::allocated($r, $amount, $fallback ?? 1.0, (float) ($r['paid_before'] ?? 0.0));
            return [
                'id'         => (int) $r['id'],
                'doc_no'     => (string) $r['doc_no'],
                // Číslo dodavatele u přijatých dokladů; `doc_no` je naše interní číslo.
                'vendor_doc_no' => (string) ($r['vendor_doc_no'] ?? ''),
                'partner'    => (string) $r['partner'],
                'currency'   => $currency,
                'amount'     => $amount,
                'amount_czk' => $amountCzk,
                'issue_date' => (string) $r['issue_date'],
                'due_date'   => (string) $r['due_date'],
            ];
        }, $rows);
    }

    private function rateAt(string $currency, string $asOf, ?float $fallback): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT rate FROM exchange_rates WHERE currency_code = ? AND rate_date <= ? ORDER BY rate_date DESC LIMIT 1'
        );
        $stmt->execute([$currency, $asOf]);
        $rate = $stmt->fetchColumn();
        $resolved = $rate === false ? $fallback : (float) $rate;
        if ($resolved === null || $resolved <= 0.0) {
            throw new \RuntimeException('Pro cizoměnovou položku přechodové sestavy chybí kurz.');
        }
        return $resolved;
    }

    private function advancesPaid(int $supplierId, string $asOf): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT pi.id, COALESCE(NULLIF(pi.varsymbol,''), pi.vendor_invoice_number,'') doc_no,
                    COALESCE(pi.vendor_invoice_number,'') vendor_doc_no, COALESCE(v.company_name,'') partner,
                    COALESCE(cur.code,'CZK') currency, pi.exchange_rate,
                    pi.issue_date, pi.due_date,
                    CASE WHEN EXISTS (SELECT 1 FROM payment_matches hpm JOIN bank_transactions hbt ON hbt.id = hpm.bank_transaction_id
                                       WHERE hpm.supplier_id = pi.supplier_id AND hpm.purchase_invoice_id = pi.id AND hbt.posted_at <= ?)
                           OR EXISTS (SELECT 1 FROM cash_documents hcd
                                       WHERE hcd.supplier_id = pi.supplier_id AND hcd.purchase_invoice_id = pi.id AND hcd.status = 'posted' AND hcd.issue_date <= ?)
                         THEN " . self::purchasePaidAsOfSql() . "
                         WHEN pi.paid_at IS NOT NULL AND pi.paid_at <= ?
                         THEN COALESCE(pi.amount_to_pay, pi.total_with_vat, 0)
                         ELSE 0 END amount
               FROM purchase_invoices pi
          LEFT JOIN clients v ON v.id=pi.vendor_id LEFT JOIN currencies cur ON cur.id=pi.currency_id
              WHERE pi.supplier_id=? AND pi.document_kind='advance' AND pi.is_fixed_asset=0
                AND pi.issue_date<=? AND NOT EXISTS (SELECT 1 FROM purchase_invoices f WHERE f.advance_purchase_invoice_id=pi.id)
                -- Záloha vyúčtovaná fakturou s víc zálohami (PurchaseAdvanceLinks) taky není otevřená.
                AND NOT EXISTS (SELECT 1 FROM purchase_advance_deductions lnk
                                 WHERE lnk.supplier_id=pi.supplier_id AND lnk.advance_invoice_id=pi.id
                                   AND lnk.source='" . \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks::SOURCE . "')
             HAVING amount > 0"
        );
        $stmt->execute([$asOf, $asOf, $asOf, $asOf, $asOf, $supplierId, $asOf]);
        return $this->mapRows($stmt->fetchAll(\PDO::FETCH_ASSOC), $asOf);
    }

    private function advancesReceived(int $supplierId, string $asOf): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.id, COALESCE(i.varsymbol,'') doc_no, COALESCE(cl.company_name,'') partner,
                    COALESCE(c.code,'CZK') currency, i.exchange_rate, i.amount_to_pay, i.import_amount_to_pay_czk,
                    i.issue_date, i.due_date, " . IssuedSettledExpr::paid('i', true) . " amount
               FROM invoices i
          LEFT JOIN clients cl ON cl.id=i.client_id LEFT JOIN currencies c ON c.id=i.currency_id
              WHERE i.supplier_id=? AND i.invoice_type='proforma' AND i.issue_date<=?
                AND NOT EXISTS (SELECT 1 FROM invoices f WHERE f.parent_invoice_id=i.id AND f.invoice_type='invoice')
             HAVING amount > 0"
        );
        $stmt->execute([$asOf, $asOf, $asOf, $supplierId, $asOf]);
        return $this->mapRows($stmt->fetchAll(\PDO::FETCH_ASSOC), $asOf);
    }

    /**
     * @return array{enabled:bool, value_czk:?float, note:string}
     */
    private function inventory(int $supplierId, string $asOf, string $direction): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT stock_enabled FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $enabled = (bool) $stmt->fetchColumn();

        if (!$enabled) {
            return [
                'enabled'   => false,
                'value_czk' => null,
                'note'      => 'Modul Sklad není pro tuto firmu zapnutý — pokud evidujete zásoby ('
                    . ($direction === 'tax_to_accounting' ? 'příloha č. 3 ZDP' : 'příloha č. 2 ZDP')
                    . '), doplňte jejich hodnotu k datu přechodu ručně.',
            ];
        }

        try {
            $valuation = $this->stock->valuation($supplierId, $asOf, []);
        } catch (StockException $e) {
            return [
                'enabled'   => true,
                'value_czk' => null,
                'note'      => 'Ocenění zásob k datu přechodu se nepodařilo sestavit (' . $e->getMessage() . ') — doplňte hodnotu ručně.',
            ];
        }

        return [
            'enabled'   => true,
            'value_czk' => (float) ($valuation['totals']['value_total'] ?? 0.0),
            'note'      => 'Automatické ocenění skladu k datu přechodu metodou ocenění firmy (vážený průměr, případně účetní FIFO; '
                . ($direction === 'tax_to_accounting' ? 'příloha č. 3 ZDP' : 'příloha č. 2 ZDP')
                . ') — porovnejte s fyzickou inventurou.',
        ];
    }
}
