<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClosingRepository;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockWarehouseAnalytics;
use PDO;

final class StockAccountingReconciliation
{
    public function __construct(
        private readonly Connection $db,
        private readonly StockClosingValuation $valuation,
        private readonly StockWarehouseAnalytics $analytics,
        private readonly PostingService $posting,
    ) {}

    public function report(int $supplierId, array $period, string $date, bool $currentRead = false, ?callable $export = null): array
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $this->readReport($supplierId, $period, $date, $currentRead, $export);
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            $report = $this->readReport($supplierId, $period, $date, $currentRead, $export);
            $pdo->commit();
            return $report;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public function acquisitionPrecheck(int $supplierId, array $period, bool $currentRead = false): array
    {
        $date = (string) $period['ends_on'];
        if ($this->valuation->importRunning($supplierId)) {
            return ['import_running' => true, 'pending' => [], 'review_required' => false];
        }
        $repo = new ClosingRepository($this->db);
        $periodId = (int) $period['id'];
        $balances = $repo->bsBalances($supplierId, $periodId, $date, $currentRead, $repo->takenOverClosingEntryIds($supplierId, $periodId));
        $codes = [];
        foreach (['goods', 'material'] as $kind) {
            [, $counter] = $this->valuation->ruleAccounts($supplierId, 'stock.a.receipt.' . $kind);
            $codes[] = substr($counter, 0, 3);
        }
        [, $fingerprint] = $this->openItems($supplierId, (string) $period['starts_on'], $date, $codes, null);
        return ['import_running' => false, 'pending' => $this->acquisitionBalances($balances, $codes), 'review_required' => $fingerprint !== null,
            'tax_pending' => $this->taxPending($supplierId, (string) $period['starts_on'], $date)];
    }

    /**
     * Úbytky bez daňového posouzení. V DPPO se přičtou celé a po zahájení uzávěrky už je posoudit
     * nejde, proto na ně upozorníme předem (stejná podmínka jako `stock_tax_pending` v kontrole přiznání).
     */
    private function taxPending(int $supplierId, string $from, string $to): int
    {
        if (!StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'tax')) {
            return 0;
        }
        $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM stock_documents d
            LEFT JOIN stock_tax_assessments a ON a.supplier_id=d.supplier_id AND a.active_document_id=d.id AND a.accounting_revision=d.accounting_revision
            WHERE d.supplier_id=? AND d.status='posted' AND d.doc_date BETWEEN ? AND ? AND d.doc_type='issue'
                AND d.journal_entry_id IS NOT NULL AND a.id IS NULL
                AND (d.origin='inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))");
        $stmt->execute([$supplierId, $from, $to]);
        return (int) $stmt->fetchColumn();
    }

    private function acquisitionBalances(array $balances, array $codes): array
    {
        $codes = array_map('strval', $codes);
        $pending = [];
        foreach ($balances as $line) {
            $code = (string) $line['account_code'];
            if (in_array(substr($code, 0, 3), $codes, true)) {
                $pending[$code] = ($pending[$code] ?? 0) + (int) round($line['bal'] * 100);
            }
        }
        return array_map(static fn (int $value): float => $value / 100, array_filter($pending));
    }

    private function readReport(int $supplierId, array $period, string $date, bool $currentRead, ?callable $export): array
    {
        if ($this->valuation->importRunning($supplierId)) {
            throw new ClosingException('stock_import_running', 'Počkejte na dokončení importu zásob.', 409);
        }
        $from = (string) $period['starts_on'];
        $totals = $this->valuation->totals($supplierId, $from, $date);
        $repo = new ClosingRepository($this->db);
        $periodId = (int) $period['id'];
        $balances = $repo->bsBalances($supplierId, $periodId, $date, $currentRead, $repo->takenOverClosingEntryIds($supplierId, $periodId));
        $stock = [];
        $stockDefaults = [];
        $acquisition = [];
        $rows = [];
        foreach ($totals['closing'] as $kind => $amount) {
            [$asset, $counter] = $this->valuation->ruleAccounts($supplierId, 'stock.a.receipt.' . $kind);
            $stock[substr($asset, 0, 3)] = $kind;
            $stockDefaults[$kind] = $asset;
            if ($kind !== 'product') {
                $acquisition[substr($counter, 0, 3)] = $kind;
            }
            $rows[$kind] = ['account' => substr($asset, 0, 3), 'stock' => $amount, 'accounts' => []];
        }
        if (count($stock) !== 3 || count($acquisition) !== 2 || array_intersect_key($stock, $acquisition)) {
            throw new ClosingException('stock_account_collision', 'Každý druh zásob musí mít svou syntetiku, oddělenou od účtů pořízení.');
        }
        foreach ($balances as $line) {
            $code = (string) $line['account_code'];
            $prefix = substr($code, 0, 3);
            $cents = (int) round($line['bal'] * 100);
            if (isset($stock[$prefix])) {
                $kind = $stock[$prefix];
                $rows[$kind]['accounts'][$code] = ($rows[$kind]['accounts'][$code] ?? 0) + $cents;
            }
        }
        $pending = $this->acquisitionBalances($balances, array_keys($acquisition));
        $ok = $pending === [];
        foreach ($rows as &$row) {
            $book = array_sum($row['accounts']);
            $difference = (int) round($row['stock'] * 100) - $book;
            $row['book'] = $book / 100;
            $row['difference'] = $difference / 100;
            $row['accounts'] = array_map(static fn (int $value): float => $value / 100, array_filter($row['accounts']));
            $ok = $ok && $difference === 0 && $book >= 0;
        }
        unset($row);
        $map = $this->analytics->map($supplierId, $date, $currentRead);
        $analyticsEnabled = $map !== [];
        $analytics = $analyticsEnabled ? $this->analyticRows($supplierId, $date, $stockDefaults, $rows, $map, $currentRead) : [];
        foreach ($analytics as $analytic) {
            $ok = $ok && $analytic['difference'] === 0.0 && $analytic['book'] >= 0
                && ($analytic['current_difference'] ?? 0.0) === 0.0;
        }
        $missing = $this->missingEntries($supplierId, $from, $date, $export);
        [$items, $fingerprint] = $this->openItems($supplierId, $from, $date, array_keys($acquisition), $export);
        $allowances = (new StockAllowanceReconciliation($this->db))->report($supplierId, $from, $date, $balances, $totals['closing'], $export);
        return [
            'allowances' => $allowances, 'method' => 'A', 'as_of' => $date, 'totals' => $totals, 'rows' => $rows,
            'analytics_enabled' => $analyticsEnabled, 'analytics' => $analytics,
            'pending' => $pending,
            'missing' => $missing, 'items' => array_slice($items, 0, 100), 'has_more' => count($items) > 100,
            'ok' => $ok && !$missing && $allowances['blocking'] === 0, 'review_fingerprint' => $fingerprint,
        ];
    }

    private function analyticRows(int $supplierId, string $date, array $stockDefaults, array $rows, array $maps, bool $currentRead): array
    {
        $redirects = $this->posting->singleAnalyticRedirects($supplierId, $date, $currentRead);
        $resolve = static function (array $positions) use ($stockDefaults, $maps, $redirects): array {
            $byAccount = [];
            foreach ($positions as $warehouse => $amounts) {
                foreach ($amounts as $kind => $amount) {
                    if (isset($stockDefaults[$kind])) {
                        $code = $maps[$warehouse][$kind] ?? ($redirects[$stockDefaults[$kind]] ?? $stockDefaults[$kind]);
                        $byAccount[$kind][$code] = ($byAccount[$kind][$code] ?? 0) + $amount;
                    }
                }
            }
            return $byAccount;
        };
        $expected = $resolve($this->analytics->balances($supplierId, $date));
        $materialized = $this->analytics->currentBalances($supplierId, $date);
        $current = $materialized === null ? null : $resolve($materialized);
        foreach ($maps as $accounts) {
            foreach (array_filter($accounts) as $kind => $code) {
                $expected[$kind][$code] ??= 0;
            }
        }
        $result = [];
        foreach ($rows as $kind => $row) {
            $book = $row['accounts'];
            $counts = $expected[$kind] ?? [];
            $codes = array_keys($counts + $book + ($current[$kind] ?? []));
            sort($codes);
            foreach ($codes as $code) {
                $stock = $counts[$code] ?? 0;
                $actual = (int) round(($book[$code] ?? 0) * 100);
                $currentStock = $current === null ? null : ($current[$kind][$code] ?? 0);
                $result[] = ['kind' => $kind, 'account' => (string) $code,
                    'stock' => $stock / 100.0, 'book' => $actual / 100.0, 'difference' => ($stock - $actual) / 100.0,
                    'current_stock' => $currentStock === null ? null : $currentStock / 100.0,
                    'current_difference' => $currentStock === null ? null : ($currentStock - $stock) / 100.0];
            }
        }
        return $result;
    }

    public function checked(int $supplierId, array $period): array
    {
        $result = $this->report($supplierId, $period, (string) $period['ends_on'], $this->db->pdo()->inTransaction());
        if (!$result['ok']) {
            $issues = [];
            foreach ($result['rows'] as $row) {
                if ($row['difference'] != 0 || $row['book'] < 0) {
                    $issues[] = $row['account'] . ' rozdíl ' . number_format($row['difference'], 2, ',', ' ') . ' Kč';
                }
            }
            foreach ($result['analytics'] as $row) {
                if ($row['difference'] != 0 || $row['book'] < 0) {
                    $issues[] = $row['account'] . ' rozdíl ' . number_format($row['difference'], 2, ',', ' ') . ' Kč';
                }
                if (($row['current_difference'] ?? 0.0) !== 0.0) {
                    $issues[] = $row['account'] . ' rozdíl skladového stavu '
                        . number_format($row['current_difference'], 2, ',', ' ') . ' Kč';
                }
            }
            foreach ($result['pending'] as $code => $value) {
                $issues[] = $code . ' zůstatek ' . number_format($value, 2, ',', ' ') . ' Kč';
            }
            if ($result['missing']) {
                $issues[] = 'chybí účetní zápis u ' . $result['missing'][0]['doc_number'];
            }
            $allowances = $result['allowances'];
            if ($allowances['blocking'] > 0) {
                $issue = $allowances['first_issue'];
                $issues[] = $issue !== null
                    ? 'opravná položka ' . $issue['account_code'] . ' ' . $issue['warehouse'] . ' / ' . $issue['sku'] . ': '
                        . number_format((float) $issue['correction'], 2, ',', ' ') . ' Kč'
                    : 'zůstatky 19x neodpovídají evidenci opravných položek';
            }
            throw new ClosingException('stock_reconciliation_failed', 'Zásoby nelze uzavřít. ' . implode(', ', $issues)
                . '. Podrobnosti najdete ve Skladu v sestavě Kontrola způsobu A.', 409);
        }
        return $result;
    }

    public function releaseLines(int $supplierId, array $period): array
    {
        $lines = [];
        foreach ($this->checked($supplierId, $period)['rows'] as $kind => $row) {
            [$expense] = $this->valuation->ruleAccounts($supplierId, 'stock.opening.' . $kind);
            foreach ($row['accounts'] as $code => $amount) {
                $lines[] = ['account_code' => $expense, 'side' => $amount > 0 ? 'debit' : 'credit', 'amount' => abs($amount)];
                $lines[] = ['account_code' => (string) $code, 'side' => $amount > 0 ? 'credit' : 'debit', 'amount' => abs($amount)];
            }
        }
        return $lines;
    }

    private function missingEntries(int $supplierId, string $from, string $date, ?callable $export): array
    {
        $limit = $export === null ? 'LIMIT 100' : '';
        $stmt = $this->db->pdo()->prepare("SELECT d.id, d.doc_number, d.doc_date
            FROM stock_documents d
            LEFT JOIN journal_entries e ON e.supplier_id = d.supplier_id AND e.id = d.journal_entry_id
            WHERE d.supplier_id = ? AND d.doc_date BETWEEN ? AND ? AND d.status IN ('posted','reversed')
              AND d.history_import_job_id IS NULL
              AND (d.doc_type <> 'transfer' OR EXISTS (
                SELECT 1 FROM stock_document_lines l WHERE l.supplier_id = d.supplier_id AND l.document_id = d.id AND l.value_total <> 0
                  AND JSON_VALUE(l.accounting_posting_plan, '$.debit') <> JSON_VALUE(l.accounting_posting_plan, '$.credit')
              ))
              AND COALESCE(d.accounting_purpose, '') <> 'opening'
              AND ((d.accounting_revision = 0 AND e.posted_at IS NULL AND EXISTS (
                SELECT 1 FROM stock_document_lines l WHERE l.supplier_id = d.supplier_id AND l.document_id = d.id AND l.value_total <> 0
              )) OR (d.journal_entry_id IS NOT NULL AND (e.posted_at IS NULL OR e.reversed_by IS NOT NULL))
              OR d.accounting_revision <> (SELECT COUNT(*) FROM stock_accounting_adjustments j
                JOIN journal_entries a ON a.supplier_id = j.supplier_id AND a.id = j.journal_entry_id
                WHERE j.supplier_id = d.supplier_id AND j.document_id = d.id AND a.posted_at IS NOT NULL AND a.reversed_by IS NULL))
            UNION
            SELECT d.id, d.doc_number, c.entry_date
            FROM stock_dated_cost_adjustments c
            JOIN stock_documents d ON d.supplier_id = c.supplier_id AND d.id = c.document_id
            LEFT JOIN journal_entries e ON e.supplier_id = c.supplier_id AND e.id = c.journal_entry_id
            WHERE c.supplier_id = ? AND c.entry_date BETWEEN ? AND ? AND c.journal_required = 1
              AND (e.posted_at IS NULL OR e.reversed_by IS NOT NULL)
            UNION
            SELECT d.id, d.doc_number, m.entry_date
            FROM stock_return_matches m
            JOIN stock_documents d ON d.supplier_id = m.supplier_id AND d.id = m.stock_document_id
            LEFT JOIN journal_entries e ON e.supplier_id = m.supplier_id AND e.id = m.journal_entry_id
            LEFT JOIN journal_entries r ON r.supplier_id = m.supplier_id AND r.id = m.reversal_entry_id
            WHERE m.supplier_id = ? AND (m.entry_date BETWEEN ? AND ? OR m.reversed_on BETWEEN ? AND ?)
              AND (m.stock_amount <> m.credit_amount OR m.stock_account <> m.credit_account)
              AND (e.posted_at IS NULL OR NOT (e.reversed_by <=> m.reversal_entry_id)
                OR (m.reversed_on IS NOT NULL AND m.reversed_on <= ? AND r.posted_at IS NULL))
            ORDER BY doc_date, id {$limit}");
        $stmt->execute([$supplierId, $from, $date, $supplierId, $from, $date, $supplierId, $from, $date, $from, $date, $date]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($export !== null) $export('missing', $row);
            if (count($rows) < 100) $rows[] = $row;
        }
        return $rows;
    }

    private function openItems(int $supplierId, string $from, string $date, array $codes, ?callable $export): array
    {
        $stmt = $this->db->pdo()->prepare("WITH movements AS (
            SELECT a.account_code AS code, e.entry_date, e.document_no,
                CASE WHEN e.source_type = 'purchase_invoice' THEN e.source_id
                     WHEN d.accounting_purpose = 'supplier_return' THEN NULL
                     ELSE COALESCE(i.purchase_invoice_id, d.purchase_invoice_id, di.purchase_invoice_id, dc.price_credit_invoice_id) END AS invoice_id,
                COALESCE(o.id, d.id, sl.document_id) AS document_id, COALESCE(e.reversed_by, e.id) AS entry_id,
                CASE WHEN l.side = 'debit' THEN l.signed_amount ELSE -l.signed_amount END AS amount
            FROM journal_entries e
            JOIN journal_entry_lines l ON l.supplier_id = e.supplier_id AND l.entry_id = e.id
            JOIN chart_of_accounts a ON a.supplier_id = e.supplier_id AND a.id = l.account_id
            LEFT JOIN stock_acquisition_events posted ON posted.supplier_id = e.supplier_id AND posted.journal_entry_id = e.id
            LEFT JOIN stock_acquisition_events reversed ON reversed.supplier_id = e.supplier_id AND reversed.reversal_entry_id = e.id
            LEFT JOIN stock_acquisition_cases c ON c.supplier_id = e.supplier_id AND c.id = COALESCE(posted.case_id, reversed.case_id)
            LEFT JOIN purchase_invoice_items i ON i.id = c.purchase_invoice_item_id
            LEFT JOIN stock_document_lines sl ON sl.supplier_id = e.supplier_id AND sl.id = c.stock_document_line_id
            LEFT JOIN stock_accounting_adjustments j ON j.supplier_id = e.supplier_id AND j.journal_entry_id = e.id
            LEFT JOIN stock_dated_cost_adjustments dc ON dc.supplier_id = e.supplier_id AND dc.journal_entry_id = e.id
            LEFT JOIN stock_purchase_matches dm ON dm.supplier_id = dc.supplier_id AND dm.id = dc.match_id
            LEFT JOIN purchase_invoice_items di ON di.id = dm.purchase_invoice_item_id
            LEFT JOIN stock_documents d ON d.supplier_id = e.supplier_id AND d.id =
                CASE WHEN e.source_type = 'stock' THEN e.source_id ELSE j.document_id END
            LEFT JOIN stock_documents o ON o.supplier_id = d.supplier_id AND o.reversal_document_id = d.id
            WHERE e.supplier_id = ? AND e.entry_date BETWEEN ? AND ? AND e.posted_at IS NOT NULL
              AND LEFT(a.account_code, 3) IN (?, ?) AND e.source_type NOT IN ('closing', 'stock_return_match')
        ), matched AS (
            SELECT a.code, d.doc_date AS entry_date, d.doc_number AS document_no, i.purchase_invoice_id AS invoice_id,
                   d.id AS document_id, m.receipt_amount AS amount
            FROM stock_purchase_matches m
            JOIN stock_document_lines l ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
            JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
            JOIN stock_items c ON c.supplier_id = l.supplier_id AND c.id = l.stock_item_id
            JOIN purchase_invoice_items i ON i.id = m.purchase_invoice_item_id
            JOIN purchase_invoices p ON p.supplier_id = m.supplier_id AND p.id = i.purchase_invoice_id
            JOIN (SELECT DISTINCT document_id, code FROM movements WHERE document_id IS NOT NULL) a
                ON a.document_id = d.id AND LEFT(a.code, 3) = IF(c.item_type = 'material', ?, ?)
            WHERE m.supplier_id = ? AND m.match_date <= ? AND (m.reversed_at IS NULL OR COALESCE(m.reversed_on, DATE(m.reversed_at)) > ?)
        ), returns_matched AS (
            SELECT m.*, d.doc_number
            FROM stock_return_matches m
            JOIN stock_documents d ON d.supplier_id = m.supplier_id AND d.id = m.stock_document_id
            WHERE m.supplier_id = ? AND m.entry_date <= ? AND (m.reversed_on IS NULL OR m.reversed_on > ?)
        ), parts AS (
            SELECT code, entry_date, document_no, invoice_id, document_id, entry_id, amount FROM movements
            UNION ALL SELECT code, entry_date, document_no, NULL, document_id, NULL, amount FROM matched
            UNION ALL SELECT code, entry_date, document_no, invoice_id, document_id, NULL, -amount FROM matched
            UNION ALL SELECT stock_account, stock_date, doc_number, NULL, stock_document_id, NULL, -stock_amount
                FROM returns_matched WHERE stock_date >= ?
            UNION ALL SELECT credit_account, credit_date, doc_number, purchase_invoice_id, NULL, NULL, credit_amount
                FROM returns_matched WHERE credit_date >= ?
        )
        SELECT code, MIN(entry_date) AS entry_date, MIN(document_no) AS document_no, CAST(invoice_id AS UNSIGNED) AS purchase_invoice_id,
               CAST(MIN(document_id) AS UNSIGNED) AS document_id, SUM(amount) AS balance FROM parts
        GROUP BY code, invoice_id, IF(invoice_id IS NULL, document_id, NULL),
            IF(invoice_id IS NULL AND document_id IS NULL, entry_id, NULL)
        HAVING balance <> 0
        UNION ALL
        SELECT r.account_code, e.entry_date,
            CONCAT(COALESCE(e.document_no, ''), ' · MJ #', r.purchase_invoice_item_id, ' · ', r.base_quantity, ' / ',
                ROUND(i.quantity * COALESCE(u.numerator, 1) / COALESCE(u.denominator, 1), 3), ' ', c.unit),
            i.purchase_invoice_id, NULL, 0
        FROM stock_acquisition_invoice_rows r
        JOIN journal_entries e ON e.supplier_id = r.supplier_id AND e.id = r.journal_entry_id
        JOIN purchase_invoice_items i ON i.id = r.purchase_invoice_item_id AND i.purchase_invoice_id = e.source_id
        JOIN stock_items c ON c.supplier_id = r.supplier_id AND c.id = r.stock_item_id
        LEFT JOIN stock_item_units u ON u.supplier_id = r.supplier_id AND u.stock_item_id = c.id
            AND u.unit_code = i.unit AND u.is_sales_unit = 1
        WHERE r.supplier_id = ? AND e.entry_date BETWEEN ? AND ? AND e.source_type = 'purchase_invoice'
            AND e.posted_at IS NOT NULL AND e.reversed_by IS NULL AND r.base_quantity > 0 AND r.unit_numerator IS NULL
            AND (r.base_quantity <> ROUND(i.quantity * COALESCE(u.numerator, 1) / COALESCE(u.denominator, 1), 3)
                OR (i.unit <> '' AND i.unit <> c.unit AND u.unit_code IS NULL))
        ORDER BY entry_date, document_no, code, purchase_invoice_id, document_id, balance");
        $stmt->execute([$supplierId, $from, $date, ...$codes, ...$codes, $supplierId, $date, $date,
            $supplierId, $date, $date, $from, $from, $supplierId, $from, $date]);
        $items = [];
        $hash = hash_init('sha256');
        while ($item = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach (['purchase_invoice_id', 'document_id'] as $key) {
                if ($item[$key] !== null) {
                    $item[$key] = (int) $item[$key];
                }
            }
            if ($export !== null) $export('unmatched', $item);
            hash_update($hash, json_encode($item, JSON_THROW_ON_ERROR));
            if (count($items) < 101) {
                $items[] = $item;
            }
        }
        return [$items, $items === [] ? null : hash_final($hash)];
    }
}
