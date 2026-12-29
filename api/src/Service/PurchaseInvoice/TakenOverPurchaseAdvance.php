<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\AdvancePaidAccount;
use MyInvoice\Service\Accounting\DocumentPostingGroup;
use MyInvoice\Service\Accounting\JournalLineAmount;
use MyInvoice\Service\Accounting\PurchasePayableAccount;
use MyInvoice\Service\Accounting\TakenOverRecord;
use PDO;

final class TakenOverPurchaseAdvance
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Čerpání zálohy, kterou propojená faktura už odečetla ve zdrojovém účetnictví.
     * Živý převzatý předpis musí obsahovat kredit zálohy na 314 a závazek
     * rovný celé částce dokladu. Tím se rozliší doplatek od plné ceny i od vazby
     * z převodu, která jen doprovází fakturu. U valut vyžadujeme částky z deníku
     * ve měně zálohy. Zápisy ani vazby převodu tímto čtením nepřepisujeme.
     */
    public function deductedAmount(int $supplierId, int $advanceId, int $finalId): float
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.total_with_vat AS advance_total, f.total_with_vat AS final_total, c.code AS currency
               FROM purchase_invoices f
               JOIN purchase_invoices a ON a.supplier_id = f.supplier_id AND a.id = f.advance_purchase_invoice_id
               JOIN currencies c ON c.id = a.currency_id
              WHERE f.supplier_id = ? AND f.id = ? AND a.id = ? AND f.document_kind = 'invoice'
                AND f.status IN ('booked', 'paid', 'received') AND a.document_kind = 'advance'
                AND f.currency_id = a.currency_id AND f.vendor_id = a.vendor_id AND f.total_with_vat > 0
                AND NOT " . PurchaseAdvanceDeduction::finalHasDeductionSql('f')
        );
        $stmt->execute([$supplierId, $finalId, $advanceId]);
        $pair = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($pair === false) {
            return 0.0;
        }

        $entries = (new DocumentPostingGroup($this->db))->active($supplierId, 'purchase_invoice', $finalId);
        if ($entries === [] || array_any($entries, static fn (array $entry): bool =>
            $entry['posting_doc_id'] !== null && (int) $entry['posting_doc_id'] !== $finalId)) {
            return 0.0;
        }

        $in = implode(',', array_fill(0, count($entries), '?'));
        $entryIds = array_column($entries, 'id');
        $stmt = $this->db->pdo()->prepare(
            "SELECT e.id AS entry_id, a.account_code, l.side, l.signed_amount, l.signed_amount_foreign, l.currency_code
               FROM journal_entries e
          LEFT JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
          LEFT JOIN chart_of_accounts a ON a.supplier_id = l.supplier_id AND a.id = l.account_id AND a.account_code LIKE '3%'
              WHERE e.supplier_id = ? AND e.id IN ({$in}) AND " . TakenOverRecord::journalEntrySql('e')
        );
        $stmt->execute([$supplierId, ...$entryIds]);
        $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count(array_unique(array_column($lines, 'entry_id'))) !== count($entryIds)
            || (new PurchaseAdvanceDeduction($this->db))->requiresDeductionLine($supplierId, $advanceId)) {
            return 0.0;
        }
        $codes = array_values(array_filter(array_unique(array_column($lines, 'account_code'))));
        $payableCode = PurchasePayableAccount::payableFromCodes($codes);
        if ($payableCode === null) {
            return 0.0;
        }
        $currency = $pair['currency'];
        $deducted = $payable = 0;
        $advanceAccounts = [];
        foreach ($lines as $line) {
            $code = $line['account_code'] ?? '';
            $onAdvance = str_starts_with($code, AdvancePaidAccount::DEFAULT_ACCOUNT);
            if (!$onAdvance && $code !== $payableCode) {
                continue;
            }
            if ($currency !== 'CZK' && ($line['currency_code'] !== $currency || $line['signed_amount_foreign'] === null)) {
                return 0.0;
            }
            $amount = JournalLineAmount::cents($currency === 'CZK' ? $line['signed_amount'] : $line['signed_amount_foreign']);
            $credit = $line['side'] === 'credit' ? $amount : -$amount;
            if ($onAdvance) {
                $advanceAccounts[$code] = true;
                $deducted += $credit;
            } else {
                $payable += $credit;
            }
        }
        if (count($advanceAccounts) !== 1 || $deducted <= 0 || $deducted > JournalLineAmount::cents($pair['advance_total'])
            || $payable !== JournalLineAmount::cents($pair['final_total'])) {
            return 0.0;
        }
        return $deducted / 100;
    }
}
