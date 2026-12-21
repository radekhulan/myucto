<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use PDO;

final class StockCutoffReport
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
    ) {}

    public const PAGE_SIZE = 200;

    public function report(
        int $supplierId,
        string $date,
        int $exceptionsPage = 1,
        int $costsPage = 1,
        ?string $expectedFingerprint = null,
        ?callable $export = null,
    ): array {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
        }
        try {
            if (!StockAccountingMethod::isA($pdo, $supplierId, $date)) {
                throw new StockException('stock_cutoff_unavailable', 'Sestava je dostupná ve způsobu A.', 409);
            }
            $period = $this->periods->findForDate($supplierId, $date);
            if ($period === null) {
                throw new StockException('period_not_found', 'Pro zvolené datum není založené účetní období.', 422);
            }
            $from = $period['starts_on'];
            $report = [
                'as_of' => $date, 'starts_on' => $from, 'page_size' => self::PAGE_SIZE,
                'exceptions_page' => $exceptionsPage, 'costs_page' => $costsPage,
                'exceptions' => [], 'costs' => [], 'exceptions_count' => 0, 'costs_count' => 0,
            ];
            $hash = hash_init('sha256');
            hash_update($hash, json_encode([$supplierId, $from, $date], JSON_THROW_ON_ERROR) . "\n");
            $costTotal = 0;
            $buffered = $pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
            $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
            try {
                foreach (['exceptions' => $exceptionsPage, 'costs' => $costsPage] as $section => $page) {
                    $countKey = $section . '_count';
                    $offset = ($page - 1) * self::PAGE_SIZE;
                    $rows = $section === 'costs' ? $this->costs($supplierId, $from, $date) : $this->exceptions($supplierId, $from, $date);
                    foreach ($rows as $row) {
                        $position = $report[$countKey]++;
                        hash_update($hash, json_encode([$section, $row], JSON_THROW_ON_ERROR) . "\n");
                        if ($export !== null) {
                            $export($section, $row);
                        } elseif ($position >= $offset && $position < $offset + self::PAGE_SIZE) {
                            $report[$section][] = $row;
                        }
                        if ($section === 'costs' && $row['amount'] !== null) {
                            $costTotal += ($row['side'] === 'debit' ? 1 : -1) * StockValuation::valueToC($row['amount']);
                        }
                    }
                }
            } finally {
                unset($rows);
                $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, $buffered);
            }
            $report['cost_total'] = StockValuation::cToDecimal($costTotal);
            $report['fingerprint'] = hash_final($hash);
            $report['has_more'] = $report['exceptions_count'] > $exceptionsPage * self::PAGE_SIZE
                || $report['costs_count'] > $costsPage * self::PAGE_SIZE;
            if ($expectedFingerprint !== null && !hash_equals($report['fingerprint'], $expectedFingerprint)) {
                throw new StockException('stock_cutoff_changed', 'Podklady sestavy se změnily. Načtěte sestavu znovu.', 409);
            }
            if ($own) $pdo->commit();
            return $report;
        } catch (\Throwable $error) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function exceptions(int $supplierId, string $from, string $date): \Generator
    {
        $baseQuantity = StockUnitConverter::sqlToBase('ABS(li.quantity)', 'u');
        $manualCapacity = StockCutoffEvidence::manualPairCapacity();
        $livePair = StockCutoffEvidence::liveJournalPair('l', 's.ends');
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? AS sid, CAST(? AS DATE) AS starts, CAST(? AS DATE) AS ends),
            revenues AS (
                SELECT e.source_id invoice_id, MIN(e.entry_date) revenue_date
                FROM scope s JOIN journal_entries e ON e.supplier_id = s.sid AND e.source_type = 'invoice'
                LEFT JOIN journal_entries r ON r.supplier_id = s.sid AND r.id = e.reversed_by AND r.entry_date <= s.ends
                WHERE e.posted_at IS NOT NULL AND e.entry_date <= s.ends AND r.id IS NULL
                  AND EXISTS (SELECT 1 FROM journal_entry_lines l JOIN chart_of_accounts a
                    ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                    WHERE l.supplier_id = s.sid AND l.entry_id = e.id AND a.account_code LIKE '6%' AND {$livePair})
                GROUP BY e.source_id
            ), orders AS (
                SELECT f.stock_document_id, COUNT(DISTINCT f.order_id) order_count, MIN(i.invoice_id) invoice_id
                FROM scope s JOIN sales_order_fulfillment_links f ON f.supplier_id = s.sid
                LEFT JOIN sales_order_invoice_links i ON i.supplier_id = s.sid AND i.order_id = f.order_id
                WHERE f.stock_document_id IS NOT NULL GROUP BY f.stock_document_id
            ), invoice_quantities AS (
                SELECT i.id invoice_id, i.varsymbol invoice_number, i.effective_tax_date invoice_date,
                    rev.revenue_date, li.id invoice_line_id, li.stock_item_id, c.code currency,
                    CASE WHEN li.unit = card.unit OR li.unit = '' OR u.id IS NOT NULL THEN {$baseQuantity} END quantity,
                    ABS(li.total_without_vat) net
                FROM scope s JOIN invoices i ON i.supplier_id = s.sid
                JOIN invoice_items li ON li.invoice_id = i.id AND li.item_kind = 'standard' AND li.quantity > 0
                JOIN stock_items card ON card.supplier_id = s.sid AND card.id = li.stock_item_id AND card.is_stocked = 1 AND card.item_type <> 'service'
                JOIN currencies c ON c.supplier_id = s.sid AND c.id = i.currency_id
                LEFT JOIN stock_item_units u ON u.supplier_id = s.sid AND u.stock_item_id = card.id AND u.is_sales_unit = 1 AND u.unit_code = li.unit AND li.unit <> card.unit
                LEFT JOIN revenues rev ON rev.invoice_id = i.id
                WHERE i.invoice_type = 'invoice' AND (rev.invoice_id IS NOT NULL
                    OR (i.status IN ('issued','sent','reminded','paid') AND i.effective_tax_date <= s.ends))
            ), credits AS (
                SELECT li.parent_item_id invoice_line_id, SUM(CASE WHEN li.unit = card.unit OR li.unit = '' OR u.id IS NOT NULL THEN {$baseQuantity} END) quantity
                FROM scope s JOIN invoices credit ON credit.supplier_id = s.sid
                JOIN revenues rev ON rev.invoice_id = credit.id
                JOIN invoice_items li ON li.invoice_id = credit.id AND li.item_kind = 'standard' AND li.quantity <> 0
                JOIN invoice_items parent ON parent.id = li.parent_item_id AND parent.invoice_id = credit.parent_invoice_id
                    AND parent.stock_item_id = li.stock_item_id
                JOIN stock_items card ON card.supplier_id = s.sid AND card.id = li.stock_item_id
                LEFT JOIN stock_item_units u ON u.supplier_id = s.sid AND u.stock_item_id = card.id AND u.is_sales_unit = 1 AND u.unit_code = li.unit AND li.unit <> card.unit
                WHERE credit.invoice_type = 'credit_note' AND EXISTS (
                    SELECT 1 FROM stock_document_lines rl JOIN stock_documents rd ON rd.supplier_id = s.sid AND rd.id = rl.document_id
                    WHERE rl.supplier_id = s.sid AND rl.invoice_item_id = li.id AND rd.doc_type = 'receipt'
                )
                GROUP BY li.parent_item_id
            ), stock_quantities AS (
                SELECT d.id document_id, d.doc_number, d.doc_date, l.id stock_line_id, l.line_no stock_line_no, l.stock_item_id,
                    GREATEST(0, l.qty - COALESCE((
                        SELECT SUM(rl.qty)
                        FROM stock_document_lines rl JOIN stock_documents rd ON rd.supplier_id = s.sid AND rd.id = rl.document_id
                        LEFT JOIN stock_documents rr ON rr.supplier_id = s.sid AND rr.id = rd.reversal_document_id AND rr.doc_date <= s.ends
                        WHERE rl.supplier_id = s.sid AND rl.fifo_return_issue_line_id = l.id AND rd.doc_type = 'receipt'
                            AND rd.status IN ('posted','reversed') AND rd.doc_date <= s.ends AND rr.id IS NULL
                    ), 0)) quantity,
                    l.invoice_item_id explicit_line_id, d.invoice_id direct_invoice_id,
                    f.invoice_id order_invoice_id, f.order_count IS NOT NULL order_link, COALESCE(f.order_count, 0) order_count
                FROM scope s JOIN stock_documents d ON d.supplier_id = s.sid
                JOIN stock_document_lines l ON l.supplier_id = s.sid AND l.document_id = d.id
                LEFT JOIN stock_documents r ON r.supplier_id = s.sid AND r.id = d.reversal_document_id AND r.doc_date <= s.ends
                LEFT JOIN orders f ON f.stock_document_id = d.id
                WHERE d.doc_type = 'issue' AND d.doc_date <= s.ends AND d.status IN ('posted','reversed')
                  AND d.history_import_job_id IS NULL AND r.id IS NULL
                  AND NOT EXISTS (SELECT 1 FROM stock_documents o WHERE o.supplier_id = s.sid AND o.reversal_document_id = d.id)
                  AND (COALESCE(l.accounting_purpose, d.accounting_purpose) = 'sale'
                    OR (l.accounting_purpose IS NULL AND (d.origin = 'invoice' OR f.stock_document_id IS NOT NULL)))
            ), claims AS (
                SELECT e.* FROM scope s JOIN stock_cutoff_evidence e ON e.supplier_id = s.sid AND e.decision_on <= s.ends
                WHERE e.removed_on IS NULL OR e.removed_on > s.ends
            ), manual_claims AS (
                SELECT journal_entry_id, SUM(amount) amount FROM claims WHERE journal_entry_id IS NOT NULL GROUP BY journal_entry_id
            ), manual_pairs AS (
                SELECT t.journal_entry_id, {$manualCapacity} capacity
                FROM scope s JOIN manual_claims t
                JOIN journal_entries j ON j.supplier_id = s.sid AND j.id = t.journal_entry_id AND j.source_type = 'manual'
                    AND j.entry_date <= s.ends AND j.posted_at IS NOT NULL
                LEFT JOIN journal_entries r ON r.supplier_id = s.sid AND r.id = j.reversed_by AND r.entry_date <= s.ends
                JOIN journal_entry_lines l ON l.supplier_id = s.sid AND l.entry_id = j.id
                JOIN chart_of_accounts a ON a.supplier_id = s.sid AND a.id = l.account_id
                WHERE r.id IS NULL AND {$livePair}
                GROUP BY t.journal_entry_id, l.pair_no
            ), manual_evidence AS (
                SELECT t.journal_entry_id FROM manual_claims t JOIN manual_pairs p ON p.journal_entry_id = t.journal_entry_id
                GROUP BY t.journal_entry_id, t.amount HAVING t.amount <= SUM(p.capacity)
            ), claim_limits AS (
                SELECT e.id, e.stock_document_line_id, e.invoice_item_id, stock.quantity delivered,
                    IF(e.invoice_item_id IS NULL, e.quantity, LEAST(e.quantity, GREATEST(0, b.quantity - COALESCE(cr.quantity, 0)
                        - SUM(e.quantity) OVER (PARTITION BY e.invoice_item_id ORDER BY e.id ROWS UNBOUNDED PRECEDING) + e.quantity))) quantity
                FROM claims e JOIN stock_quantities stock ON stock.stock_line_id = e.stock_document_line_id
                LEFT JOIN invoice_quantities b ON b.invoice_line_id = e.invoice_item_id AND b.revenue_date IS NOT NULL
                    AND b.quantity IS NOT NULL AND b.stock_item_id = stock.stock_item_id
                LEFT JOIN credits cr ON cr.invoice_line_id = e.invoice_item_id
                LEFT JOIN manual_evidence m ON m.journal_entry_id = e.journal_entry_id
                WHERE b.invoice_line_id IS NOT NULL OR m.journal_entry_id IS NOT NULL
            ), eligible_claims AS (
                SELECT e.*, SUM(e.quantity) OVER (PARTITION BY e.stock_document_line_id ORDER BY e.id ROWS UNBOUNDED PRECEDING) used
                FROM claim_limits e
            ), evidence_coverage AS (
                SELECT p.stock_document_line_id, p.invoice_item_id, LEAST(p.quantity, GREATEST(0, p.delivered - p.used + p.quantity)) quantity
                FROM eligible_claims p
            ), invoice_coverage AS (
                SELECT invoice_item_id, SUM(quantity) quantity FROM evidence_coverage WHERE invoice_item_id IS NOT NULL GROUP BY invoice_item_id
            ), delivery_coverage AS (
                SELECT stock_document_line_id, SUM(quantity) quantity FROM evidence_coverage GROUP BY stock_document_line_id
            ), billed_lines AS (
                SELECT q.invoice_id, q.invoice_number, q.invoice_date, q.revenue_date, q.invoice_line_id, q.stock_item_id, q.currency,
                    GREATEST(0, q.quantity - COALESCE(c.quantity, 0)) quantity,
                    q.net * GREATEST(0, q.quantity - COALESCE(c.quantity, 0)) / NULLIF(q.quantity, 0) net
                FROM invoice_quantities q LEFT JOIN invoice_coverage c ON c.invoice_item_id = q.invoice_line_id
            ), stock_lines AS (
                SELECT x.document_id, x.doc_number, x.doc_date, x.stock_line_id, x.stock_line_no, x.stock_item_id,
                    x.quantity - COALESCE(c.quantity, 0) quantity, x.explicit_line_id, x.direct_invoice_id, x.order_invoice_id,
                    x.order_link, x.order_count
                FROM stock_quantities x LEFT JOIN delivery_coverage c ON c.stock_document_line_id = x.stock_line_id
            ), linked AS (
                SELECT x.*, COALESCE(i.id, x.direct_invoice_id, x.order_invoice_id) invoice_id,
                    IF(i.id IS NOT NULL, x.explicit_line_id, NULL) invoice_line_id,
                    x.order_count > 1 OR COALESCE(x.direct_invoice_id <> x.order_invoice_id, FALSE)
                        OR COALESCE(i.id <> x.direct_invoice_id, FALSE) OR COALESCE(i.id <> x.order_invoice_id, FALSE)
                        OR (x.explicit_line_id IS NOT NULL AND i.id IS NULL) ambiguous_link
                FROM scope s JOIN stock_lines x
                LEFT JOIN invoice_items li ON li.id = x.explicit_line_id AND li.stock_item_id = x.stock_item_id
                LEFT JOIN invoices i ON i.supplier_id = s.sid AND i.id = li.invoice_id AND i.invoice_type = 'invoice'
            ), defined AS (
                SELECT l.*, b.quantity billed_quantity, b.net, b.currency, COALESCE(cr.quantity, 0) credit_quantity
                FROM linked l
                LEFT JOIN billed_lines b ON b.invoice_line_id = l.invoice_line_id
                LEFT JOIN credits cr ON cr.invoice_line_id = b.invoice_line_id
                WHERE NOT l.ambiguous_link AND l.invoice_line_id IS NOT NULL
            ), explicit_use AS (
                SELECT invoice_line_id, SUM(quantity) quantity FROM defined GROUP BY invoice_line_id
            ), spare_lines AS (
                SELECT b.invoice_id, b.stock_item_id, b.invoice_line_id, b.invoice_number, b.invoice_date,
                    b.revenue_date, b.currency, b.net / NULLIF(b.quantity, 0) unit_net,
                    GREATEST(0, b.quantity - COALESCE(cr.quantity, 0) - COALESCE(x.quantity, 0)) quantity
                FROM billed_lines b LEFT JOIN explicit_use x ON x.invoice_line_id = b.invoice_line_id
                LEFT JOIN credits cr ON cr.invoice_line_id = b.invoice_line_id
            ), spare AS (
                SELECT invoice_id, stock_item_id, MIN(currency) currency,
                    CASE WHEN COUNT(*) = COUNT(quantity) THEN SUM(quantity) END quantity,
                    CASE WHEN COUNT(*) = COUNT(unit_net) AND MIN(unit_net) = MAX(unit_net) THEN MIN(unit_net) END unit_net
                FROM spare_lines GROUP BY invoice_id, stock_item_id
            ), spare_by_line AS (
                SELECT l.*, SUM(COALESCE(l.quantity, 0)) OVER (PARTITION BY l.invoice_id, l.stock_item_id
                    ORDER BY l.invoice_line_id ROWS UNBOUNDED PRECEDING) cumulative
                FROM spare_lines l
            ), movements AS (
                SELECT l.stock_line_id, l.document_id, l.doc_number, l.doc_date, l.stock_line_no, l.stock_item_id, l.quantity,
                    IF(l.ambiguous_link, NULL, l.invoice_id) invoice_id, l.invoice_line_id, l.order_link, l.ambiguous_link,
                    IF(l.invoice_line_id IS NULL, COALESCE(sp.quantity, 0), GREATEST(0, COALESCE(b.quantity, 0) - COALESCE(cr.quantity, 0))) available,
                    SUM(l.quantity) OVER (PARTITION BY IF(l.ambiguous_link OR l.invoice_id IS NULL, l.stock_line_id, 0),
                        l.invoice_id, l.stock_item_id, l.invoice_line_id ORDER BY l.doc_date, l.stock_line_id ROWS UNBOUNDED PRECEDING) cumulative,
                    IF(l.invoice_line_id IS NULL, sp.unit_net, original.net / NULLIF(original.quantity, 0)) unit_net,
                    COALESCE(b.currency, sp.currency) currency
                FROM linked l
                LEFT JOIN billed_lines b ON b.invoice_line_id = l.invoice_line_id
                LEFT JOIN invoice_quantities original ON original.invoice_line_id = l.invoice_line_id
                LEFT JOIN credits cr ON cr.invoice_line_id = b.invoice_line_id
                LEFT JOIN spare sp ON sp.invoice_id = l.invoice_id AND sp.stock_item_id = l.stock_item_id
            ), implicit_use AS (
                SELECT invoice_id, stock_item_id, SUM(quantity) quantity
                FROM linked WHERE NOT ambiguous_link AND invoice_line_id IS NULL GROUP BY invoice_id, stock_item_id
            ), findings AS (
                SELECT CASE WHEN x.ambiguous_link THEN 'ambiguous_link'
                    WHEN x.invoice_id IS NULL AND x.order_link = 0 THEN 'missing_link' ELSE 'delivered_without_revenue' END kind,
                    IF(rev.invoice_id IS NULL, 'stock_and_journal', 'current_invoice') evidence,
                    x.document_id, x.doc_number, x.doc_date, x.invoice_id, i.varsymbol invoice_number, i.effective_tax_date invoice_date,
                    x.stock_item_id, x.stock_line_id, x.stock_line_no, x.invoice_line_id, x.currency, rev.revenue_date,
                    IF(rev.invoice_id IS NULL OR x.ambiguous_link, x.quantity,
                        LEAST(x.quantity, GREATEST(0, x.cumulative - x.available))) quantity, x.unit_net
                FROM scope s JOIN movements x ON x.doc_date >= s.starts
                LEFT JOIN revenues rev ON rev.invoice_id = x.invoice_id
                LEFT JOIN invoices i ON i.supplier_id = s.sid AND i.id = x.invoice_id
                WHERE x.quantity > 0 AND (rev.invoice_id IS NULL OR x.ambiguous_link OR x.cumulative > x.available)
                UNION ALL
                SELECT IF(b.quantity IS NULL, 'unit_unverified', 'invoiced_without_issue'), 'current_invoice',
                    NULL, NULL, NULL, b.invoice_id, b.invoice_number, b.invoice_date, b.stock_item_id, NULL, NULL,
                    b.invoice_line_id, b.currency, b.revenue_date, LEAST(b.quantity, GREATEST(0, b.cumulative - COALESCE(x.quantity, 0))), NULL
                FROM scope s JOIN spare_by_line b ON COALESCE(b.revenue_date, b.invoice_date) BETWEEN s.starts AND s.ends
                LEFT JOIN implicit_use x ON x.invoice_id = b.invoice_id AND x.stock_item_id = b.stock_item_id
                WHERE b.quantity IS NULL OR (b.quantity > 0 AND b.cumulative > COALESCE(x.quantity, 0))
            )
            SELECT f.*, i.sku, i.name, i.unit, ROUND(f.quantity * f.unit_net, 2) value_to_review
            FROM scope s JOIN findings f JOIN stock_items i ON i.supplier_id = s.sid AND i.id = f.stock_item_id
            ORDER BY COALESCE(f.doc_date, f.invoice_date), f.kind, f.stock_line_id, f.invoice_id, f.stock_item_id, f.invoice_line_id");
        $stmt->execute([$supplierId, $from, $date]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach (['document_id', 'invoice_id', 'stock_line_id', 'stock_line_no', 'invoice_line_id'] as $key) {
                $row[$key] = isset($row[$key]) ? (int) $row[$key] : null;
            }
            yield $row;
        }
    }

    private function costs(int $supplierId, string $from, string $date): \Generator
    {
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? sid, CAST(? AS DATE) starts, CAST(? AS DATE) ends),
            affected AS (
                SELECT d.id, d.doc_number, d.doc_date, d.doc_type, d.invoice_id, d.journal_entry_id,
                    o.id AS reverses_document_id, COALESCE(o.accounting_purpose, d.accounting_purpose) accounting_purpose
                FROM scope s JOIN stock_documents d ON d.supplier_id = s.sid AND d.doc_date BETWEEN s.starts AND s.ends
                LEFT JOIN stock_documents o ON o.supplier_id = s.sid AND o.reversal_document_id = d.id
                WHERE d.status IN ('posted','reversed') AND d.history_import_job_id IS NULL
                  AND (COALESCE(o.accounting_purpose, d.accounting_purpose) IN ('sale','customer_return')
                    OR EXISTS (SELECT 1 FROM stock_document_lines l WHERE l.supplier_id = s.sid AND l.document_id = COALESCE(o.id, d.id)
                       AND l.accounting_purpose IN ('sale','customer_return')))
            ), entries AS (
                SELECT id document_id, journal_entry_id FROM affected WHERE journal_entry_id IS NOT NULL
                UNION ALL
                SELECT d.id, a.journal_entry_id FROM scope s JOIN affected d
                JOIN stock_accounting_adjustments a ON a.supplier_id = s.sid AND a.document_id = d.id
                WHERE a.journal_entry_id IS NOT NULL
            ), dated_refs AS (
                SELECT c.id adjustment_id, c.document_id, j.id journal_entry_id, j.entry_date,
                    COALESCE(previous.journal_entry_id, IF(m.reversed_on = c.entry_date, (
                        SELECT old.journal_entry_id FROM stock_dated_cost_adjustments old
                        WHERE old.supplier_id = s.sid AND old.match_id = c.match_id AND old.id < c.id ORDER BY old.id LIMIT 1
                    ), NULL)) reverses_entry_id, 0 journal_reversal
                FROM scope s JOIN stock_dated_cost_adjustments c ON c.supplier_id = s.sid AND c.entry_date BETWEEN s.starts AND s.ends
                JOIN journal_entries j ON j.supplier_id = s.sid AND j.id = c.journal_entry_id AND j.posted_at IS NOT NULL
                LEFT JOIN stock_dated_cost_adjustments previous ON previous.supplier_id = s.sid AND previous.id = c.reverse_adjustment_id
                LEFT JOIN stock_purchase_matches m ON m.supplier_id = s.sid AND m.id = c.match_id
                UNION ALL
                SELECT c.id, c.document_id, rev.id, rev.entry_date, orig.id, 1
                FROM scope s JOIN journal_entries rev ON rev.supplier_id = s.sid AND rev.entry_date BETWEEN s.starts AND s.ends AND rev.posted_at IS NOT NULL
                JOIN journal_entries orig ON orig.supplier_id = s.sid AND orig.reversed_by = rev.id AND orig.source_type = 'stock_adjustment'
                JOIN stock_dated_cost_adjustments c ON c.supplier_id = s.sid AND c.journal_entry_id = orig.id
            ), dated_expenses AS (
                SELECT r.*, l.id journal_line_id, l.line_text, a.account_code, l.side, l.signed_amount amount,
                    ROW_NUMBER() OVER (PARTITION BY r.journal_entry_id, a.account_code, l.side, l.signed_amount,
                        COALESCE(l.line_text LIKE 'stock.dated.%:debit', FALSE) ORDER BY l.line_no, l.id) number_in_pair
                FROM scope s JOIN dated_refs r
                JOIN journal_entry_lines l FORCE INDEX (idx_jel_supplier_entry) ON l.supplier_id = s.sid AND l.entry_id = r.journal_entry_id
                JOIN chart_of_accounts a ON a.supplier_id = s.sid AND a.id = l.account_id AND a.account_code LIKE '5%'
            ), dated_breakdown AS (
                SELECT p.*,
                    ROW_NUMBER() OVER (PARTITION BY p.adjustment_id, p.account_code, p.amount ORDER BY p.id) number_in_pair
                FROM scope s JOIN (SELECT DISTINCT adjustment_id FROM dated_refs) r
                JOIN stock_dated_cost_breakdown p ON p.supplier_id = s.sid AND p.adjustment_id = r.adjustment_id AND p.kind = 'expense'
                    AND p.amount <> 0 AND p.account_code <> p.counter_account_code
            ), legacy_adjustments AS (
                SELECT DISTINCT r.adjustment_id
                FROM scope s JOIN dated_refs r WHERE NOT EXISTS (
                    SELECT 1 FROM stock_dated_cost_breakdown p WHERE p.supplier_id = s.sid AND p.adjustment_id = r.adjustment_id
                )
            ), legacy_sources AS (
                SELECT dc.adjustment_id, dl.document_id, MIN(dl.doc_date) doc_date, MIN(d.doc_number) doc_number
                FROM scope s JOIN legacy_adjustments dc
                JOIN stock_dated_cost_parts p ON p.supplier_id = s.sid AND p.adjustment_id = dc.adjustment_id
                JOIN stock_document_lines source ON source.supplier_id = s.sid AND source.id = p.source_line_id
                JOIN stock_document_lines dl ON dl.supplier_id = s.sid AND dl.stock_item_id = p.stock_item_id
                    AND dl.doc_date BETWEEN source.doc_date AND p.entry_date
                JOIN stock_documents d ON d.supplier_id = s.sid AND d.id = dl.document_id
                    AND d.doc_type = 'issue' AND d.status IN ('posted','reversed') AND d.history_import_job_id IS NULL
                LEFT JOIN stock_documents rev ON rev.supplier_id = s.sid AND rev.id = d.reversal_document_id AND rev.doc_date <= p.entry_date
                WHERE rev.id IS NULL AND COALESCE(dl.accounting_purpose, d.accounting_purpose) IN ('sale','consumption')
                  AND NOT EXISTS (SELECT 1 FROM stock_documents orig WHERE orig.supplier_id = s.sid AND orig.reversal_document_id = d.id)
                GROUP BY dc.adjustment_id, dl.document_id
            ), source_documents AS (
                SELECT adjustment_id, COUNT(*) source_count,
                    JSON_ARRAYAGG(JSON_OBJECT('id', document_id, 'date', doc_date, 'number', doc_number)
                        ORDER BY doc_date, document_id LIMIT 10) related_documents
                FROM legacy_sources GROUP BY adjustment_id
            ), costs AS (
                SELECT d.id document_id, d.doc_number, d.doc_date, d.doc_type, d.invoice_id, d.reverses_document_id,
                    COALESCE(e.entry_date, d.doc_date) entry_date, e.id journal_entry_id, a.account_code, l.side,
                    l.signed_amount amount, l.line_text, l.id journal_line_id,
                    IF(d.reverses_document_id IS NOT NULL, 'reversal', 'movement') cost_kind,
                    NULL related_documents, 0 source_count, NULL original_line_id, NULL reverses_entry_id
                FROM scope s JOIN affected d
                LEFT JOIN entries ref ON ref.document_id = d.id
                LEFT JOIN journal_entries e ON e.supplier_id = s.sid AND e.id = ref.journal_entry_id
                    AND e.posted_at IS NOT NULL AND e.entry_date BETWEEN s.starts AND s.ends
                LEFT JOIN journal_entry_lines l ON l.supplier_id = s.sid AND l.entry_id = e.id
                LEFT JOIN chart_of_accounts a ON a.supplier_id = s.sid AND a.id = l.account_id
                WHERE (e.id IS NULL AND (ref.journal_entry_id = d.journal_entry_id OR ref.journal_entry_id IS NULL))
                    OR (a.account_code LIKE '5%' AND (l.line_text IS NULL OR l.line_text NOT LIKE 'stock.line.%'
                        OR EXISTS (SELECT 1 FROM stock_document_lines ml
                        WHERE ml.supplier_id = s.sid AND ml.document_id = COALESCE(d.reverses_document_id, d.id)
                        AND ml.line_no = CAST(SUBSTRING_INDEX(SUBSTRING(l.line_text, 12), ':', 1) AS UNSIGNED)
                        AND COALESCE(ml.accounting_purpose, d.accounting_purpose) IN ('sale','customer_return'))))
                UNION ALL
                SELECT d.id, d.doc_number, d.doc_date, d.doc_type, d.invoice_id, NULL,
                    e.entry_date, e.journal_entry_id, e.account_code, e.side, e.amount, e.line_text, e.journal_line_id,
                    IF(e.reverses_entry_id IS NULL, 'dated_adjustment', 'dated_reversal'),
                    IF(target.id IS NOT NULL, JSON_ARRAY(JSON_OBJECT('id', target.id, 'date', target.doc_date, 'number', target.doc_number)), src.related_documents),
                    IF(target.id IS NOT NULL, 1, COALESCE(src.source_count, 0)), p.target_line_id, e.reverses_entry_id
                FROM scope s JOIN dated_expenses e
                JOIN stock_documents d ON d.supplier_id = s.sid AND d.id = e.document_id
                LEFT JOIN dated_breakdown p ON p.adjustment_id = e.adjustment_id AND p.account_code = e.account_code
                    AND ABS(p.amount) = e.amount AND (p.amount > 0) = (e.side = IF(e.journal_reversal, 'credit', 'debit'))
                    AND (e.journal_reversal OR e.line_text LIKE 'stock.dated.%:debit') AND p.number_in_pair = e.number_in_pair
                LEFT JOIN stock_documents target ON target.supplier_id = s.sid AND target.id = p.target_document_id
                LEFT JOIN source_documents src ON src.adjustment_id = e.adjustment_id
            )
            SELECT c.*, (SELECT JSON_ARRAYAGG(JSON_OBJECT('type', t.name, 'value', v.name) ORDER BY dim.dimension_type_id)
                    FROM journal_entry_line_dimensions dim JOIN dimension_types t ON t.id = dim.dimension_type_id
                    JOIN dimension_values v ON v.id = dim.dimension_value_id AND v.type_id = dim.dimension_type_id
                    WHERE dim.supplier_id = s.sid AND dim.line_id = c.journal_line_id) dimensions
            FROM scope s JOIN costs c
            ORDER BY c.entry_date, c.document_id, c.journal_entry_id, c.journal_line_id");
        $stmt->execute([$supplierId, $from, $date]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach (['document_id', 'invoice_id', 'reverses_document_id', 'journal_entry_id', 'journal_line_id', 'original_line_id', 'reverses_entry_id'] as $key) {
                $row[$key] = isset($row[$key]) ? (int) $row[$key] : null;
            }
            $row['source_count'] = (int) $row['source_count'];
            $row['dimensions'] = json_decode($row['dimensions'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $row['related_documents'] = array_map(static function (array $source): array {
                $source['id'] = (int) $source['id'];
                return $source;
            }, json_decode($row['related_documents'] ?? '[]', true, flags: JSON_THROW_ON_ERROR));
            yield $row;
        }
    }
}
