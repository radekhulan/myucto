<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Stock\StockAccountingTaxSettings;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockAllowanceReconciliation
{
    public function __construct(private readonly Connection $db) {}

    public function report(int $supplierId, string $from, string $date, array $balances, array $grossTotals, ?callable $export = null): array
    {
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? sid, CAST(? AS DATE) starts, CAST(? AS DATE) ends),
            allowance_events AS (
                SELECT a.*, IF(a.kind = 'create', a.amount, -a.amount) signed_correction,
                    CASE i.item_type WHEN 'material' THEN '191' WHEN 'product' THEN '194' ELSE '196' END synthetic
                FROM scope s JOIN stock_tax_allowance_events a ON a.supplier_id = s.sid AND a.entry_date <= s.ends
                JOIN stock_items i ON i.supplier_id = s.sid AND i.id = a.stock_item_id
            ), accounts AS (
                SELECT a.id, MIN(c.account_code) account_code,
                    SUM(IF(l.side = 'credit', l.signed_amount, -l.signed_amount)) posted
                FROM scope s JOIN allowance_events a
                JOIN journal_entries e ON e.supplier_id = s.sid AND e.id = a.journal_entry_id AND e.posted_at IS NOT NULL AND e.entry_date = a.entry_date
                JOIN journal_entry_lines l ON l.supplier_id = s.sid AND l.entry_id = e.id
                JOIN chart_of_accounts c ON c.supplier_id = s.sid AND c.id = l.account_id AND c.account_code LIKE CONCAT(a.synthetic, '%')
                GROUP BY a.id
            ), account_positions AS (
                SELECT a.warehouse_id, a.stock_item_id, COALESCE(ac.account_code, a.synthetic) account_code,
                    SUM(a.signed_correction) correction, MAX(a.entry_date) last_date, MAX(a.approved_at) approved_at,
                    MAX(a.id) last_event_id, MAX(a.signed_correction <> COALESCE(ac.posted, 0)) missing,
                    MAX(CASE WHEN reversal.id IS NOT NULL THEN reversal.id END) reversed_release
                FROM scope s JOIN allowance_events a
                LEFT JOIN accounts ac ON ac.id = a.id
                LEFT JOIN stock_documents issue ON issue.supplier_id = s.sid AND issue.id = a.stock_document_id
                LEFT JOIN stock_documents reversal ON reversal.supplier_id = s.sid AND reversal.id = issue.reversal_document_id
                    AND reversal.doc_date BETWEEN s.starts AND s.ends AND reversal.status IN ('posted','reversed')
                GROUP BY a.warehouse_id, a.stock_item_id, COALESCE(ac.account_code, a.synthetic)
            ), reported AS (
                SELECT warehouse_id, stock_item_id, GROUP_CONCAT(account_code ORDER BY account_code SEPARATOR '/') account_code,
                    JSON_OBJECTAGG(account_code, correction) account_amounts,
                    SUM(correction) correction, MAX(last_date) last_date, MAX(approved_at) approved_at,
                    MAX(last_event_id) last_event_id, MAX(missing) missing, MAX(reversed_release) reversed_release
                FROM scope s JOIN account_positions
                GROUP BY warehouse_id, stock_item_id
                HAVING SUM(ABS(correction)) <> 0 OR MAX(missing) = 1 OR MAX(reversed_release) IS NOT NULL OR MAX(last_date) >= MAX(s.starts)
            ), movements AS (
                SELECT p.stock_item_id, p.warehouse_id, d.id, d.doc_date, d.booked_at, d.doc_type,
                    IF(d.doc_type = 'receipt', l.qty, -l.qty) qty,
                    IF(d.doc_type = 'receipt', l.value_total, -l.value_total) value
                FROM scope s JOIN reported p
                JOIN stock_document_lines l ON l.supplier_id = s.sid AND l.stock_item_id = p.stock_item_id AND l.doc_date <= s.ends
                JOIN stock_documents d ON d.supplier_id = s.sid AND d.id = l.document_id AND d.warehouse_id = p.warehouse_id
                    AND d.status IN ('posted','reversed') AND (d.doc_type <> 'transfer' OR d.warehouse_to_id <> d.warehouse_id)
                UNION ALL
                SELECT p.stock_item_id, p.warehouse_id, d.id, d.doc_date, d.booked_at, d.doc_type, l.qty, l.value_total
                FROM scope s JOIN reported p
                JOIN stock_document_lines l ON l.supplier_id = s.sid AND l.stock_item_id = p.stock_item_id AND l.doc_date <= s.ends
                JOIN stock_documents d ON d.supplier_id = s.sid AND d.id = l.document_id AND d.warehouse_to_id = p.warehouse_id
                    AND d.doc_type = 'transfer' AND d.warehouse_id <> d.warehouse_to_id AND d.status IN ('posted','reversed')
            ), dated AS (
                SELECT p.stock_item_id, p.warehouse_id, SUM(c.amount) value
                FROM scope s JOIN reported p JOIN stock_dated_cost_parts c ON c.supplier_id = s.sid
                    AND c.stock_item_id = p.stock_item_id AND c.warehouse_id = p.warehouse_id AND c.entry_date <= s.ends
                GROUP BY p.stock_item_id, p.warehouse_id
            )
            SELECT r.*, i.sku, i.name, i.unit, w.name warehouse, COALESCE(SUM(m.qty), 0) quantity,
                COALESCE(SUM(m.value), 0) + COALESCE(c.value, 0) gross,
                MAX(IF(m.doc_date > r.last_date OR (m.doc_date = r.last_date AND m.booked_at > r.approved_at), m.id, NULL)) changed_document_id
            FROM scope s JOIN reported r
            JOIN stock_items i ON i.supplier_id = s.sid AND i.id = r.stock_item_id
            JOIN warehouses w ON w.supplier_id = s.sid AND w.id = r.warehouse_id
            LEFT JOIN movements m ON m.stock_item_id = r.stock_item_id AND m.warehouse_id = r.warehouse_id
            LEFT JOIN dated c ON c.stock_item_id = r.stock_item_id AND c.warehouse_id = r.warehouse_id
            GROUP BY r.stock_item_id, r.warehouse_id
            ORDER BY r.stock_item_id, r.warehouse_id, r.account_code");
        $stmt->execute([$supplierId, $from, $date]);
        $rows = [];
        $registered = $book = [];
        $blocking = $review = $count = $untracked = 0;
        $firstIssue = null;
        $hash = hash_init('sha256');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $correction = StockValuation::valueToC($row['correction']);
            $gross = StockValuation::valueToC($row['gross']);
            $accountAmounts = json_decode($row['account_amounts'], true, flags: JSON_THROW_ON_ERROR);
            ksort($accountAmounts);
            foreach ($accountAmounts as $code => $amount) {
                $registered[$code] = ($registered[$code] ?? 0) + StockValuation::valueToC($amount);
            }
            $row['account_amounts'] = $accountAmounts;
            $row['status'] = match (true) {
                (bool) $row['missing'], $correction < 0 => 'journal_mismatch',
                $correction > 0 && (float) $row['quantity'] <= 0.0 => 'release',
                $correction > $gross && $correction > 0 => 'exceeds_value',
                $row['reversed_release'] !== null, $correction > 0 && $row['changed_document_id'] !== null => 'reassess',
                default => 'ok',
            };
            if ($correction === 0 && $row['status'] === 'ok') continue;
            $row['net'] = StockValuation::cToDecimal($gross - $correction);
            $row['suggested_release'] = $row['status'] === 'release' ? $row['correction'] : null;
            if ($row['status'] !== 'ok' && $row['status'] !== 'reassess') {
                $blocking++;
                $firstIssue ??= $row;
            }
            if ($row['status'] === 'reassess') $review++;
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
            if ($export !== null) $export('allowance', $row);
            if ($count++ < 100) $rows[] = $row;
        }
        $tracked = StockAccountingTaxSettings::enabledForDate($this->db->pdo(), $supplierId, $date);
        foreach ($balances as $line) {
            $code = (string) $line['account_code'];
            if (preg_match('/^19[146]/', $code) === 1) {
                $book[$code] = ($book[$code] ?? 0) - (int) round($line['bal'] * 100);
            }
        }
        $accounts = [];
        $codes = array_keys($book + $registered);
        sort($codes);
        foreach ($codes as $code) {
            $actual = $book[$code] ?? 0;
            $expected = $registered[$code] ?? 0;
            if ($actual === 0 && $expected === 0) continue;
            $accounts[$code] = ['book' => $actual / 100, 'register' => $expected / 100, 'difference' => ($actual - $expected) / 100];
            if ($actual === $expected || !$tracked) continue;
            if ($actual > $expected && $expected >= 0) {
                // Část zůstatku vedená mimo evidenci (převod, ruční zápis): k posouzení s poznámkou, ne blokace.
                // Evidence bez odpovídajícího zápisu v knize (opačný rozdíl) blokuje dál.
                $accounts[$code]['untracked'] = true;
                $review++;
                hash_update($hash, json_encode(['account' => (string) $code, 'book' => $actual], JSON_THROW_ON_ERROR) . "\n");
                $untracked++;
                continue;
            }
            $blocking++;
        }
        $gross = array_sum($grossTotals);
        $correction = array_sum($book) / 100;
        return [
            'gross' => $gross, 'correction' => $correction, 'net' => round($gross - $correction, 2),
            'accounts' => $accounts, 'rows' => $rows, 'count' => $count, 'blocking' => $blocking,
            'review_count' => $review, 'first_issue' => $firstIssue, 'fingerprint' => $count + $untracked === 0 ? null : hash_final($hash),
        ];
    }
}
