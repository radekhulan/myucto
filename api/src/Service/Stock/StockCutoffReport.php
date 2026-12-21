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

    public function report(int $supplierId, string $date): array
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $this->readReport($supplierId, $date);
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            $report = $this->readReport($supplierId, $date);
            $pdo->commit();
            return $report;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private function readReport(int $supplierId, string $date): array
    {
        if (!StockAccountingMethod::isA($this->db->pdo(), $supplierId, $date)) {
            throw new StockException('stock_cutoff_unavailable', 'Sestava je dostupná ve způsobu A.', 409);
        }
        $period = $this->periods->findForDate($supplierId, $date);
        if ($period === null) {
            throw new StockException('period_not_found', 'Pro zvolené datum není založené účetní období.', 422);
        }
        $from = $period['starts_on'];
        $exceptions = $this->exceptions($supplierId, $from, $date);
        $costs = $this->costs($supplierId, $from, $date);
        return ['as_of' => $date, 'starts_on' => $from, 'exceptions' => array_slice($exceptions, 0, 200),
            'costs' => array_slice($costs, 0, 200), 'has_more' => count($exceptions) > 200 || count($costs) > 200];
    }

    private function exceptions(int $supplierId, string $from, string $date): array
    {
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? AS sid, CAST(? AS DATE) AS starts, CAST(? AS DATE) AS ends),
            revenues AS (
                SELECT e.source_id invoice_id, MIN(e.entry_date) revenue_date
                FROM scope s JOIN journal_entries e ON e.supplier_id = s.sid AND e.source_type = 'invoice'
                LEFT JOIN journal_entries r ON r.supplier_id = s.sid AND r.id = e.reversed_by AND r.entry_date <= s.ends
                WHERE e.posted_at IS NOT NULL AND e.entry_date <= s.ends AND r.id IS NULL
                  AND EXISTS (SELECT 1 FROM journal_entry_lines l JOIN chart_of_accounts a
                    ON a.supplier_id = l.supplier_id AND a.id = l.account_id
                    WHERE l.supplier_id = s.sid AND l.entry_id = e.id AND a.account_code LIKE '6%')
                GROUP BY e.source_id
            ), order_links AS (
                SELECT f.stock_document_id, COUNT(DISTINCT f.order_id) order_count,
                    COUNT(DISTINCT i.invoice_id) invoice_count, MIN(i.invoice_id) invoice_id
                FROM scope s JOIN sales_order_fulfillment_links f ON f.supplier_id = s.sid
                LEFT JOIN sales_order_invoice_links i ON i.supplier_id = s.sid AND i.order_id = f.order_id
                WHERE f.stock_document_id IS NOT NULL GROUP BY f.stock_document_id
            ), shipment_rows AS (
                SELECT d.id document_id, d.doc_number, d.doc_date, l.stock_item_id, SUM(l.qty) quantity,
                    COALESCE(d.invoice_id, f.invoice_id) inferred_invoice_id, f.stock_document_id IS NOT NULL order_link,
                    COALESCE(f.order_count > 1 OR f.invoice_count > 1, FALSE)
                    OR COALESCE(d.invoice_id <> f.invoice_id, FALSE) ambiguous_link
                FROM scope s JOIN stock_documents d ON d.supplier_id = s.sid
                JOIN stock_document_lines l ON l.supplier_id = s.sid AND l.document_id = d.id
                LEFT JOIN stock_documents r ON r.supplier_id = s.sid AND r.id = d.reversal_document_id AND r.doc_date <= s.ends
                LEFT JOIN order_links f ON f.stock_document_id = d.id
                WHERE d.doc_type = 'issue' AND d.doc_date <= s.ends AND d.status IN ('posted','reversed')
                  AND d.history_import_job_id IS NULL AND r.id IS NULL
                  AND NOT EXISTS (SELECT 1 FROM stock_documents o WHERE o.supplier_id = s.sid AND o.reversal_document_id = d.id)
                  AND (COALESCE(l.accounting_purpose, d.accounting_purpose) = 'sale'
                    OR (l.accounting_purpose IS NULL AND (d.origin = 'invoice' OR f.stock_document_id IS NOT NULL)))
                GROUP BY d.id, d.doc_number, d.doc_date, d.invoice_id, l.stock_item_id,
                    f.stock_document_id, f.order_count, f.invoice_count, f.invoice_id
            ), shipments AS (
                SELECT x.*, IF(x.ambiguous_link, NULL, x.inferred_invoice_id) invoice_id FROM shipment_rows x
            ), supplied AS (
                SELECT invoice_id, stock_item_id, SUM(quantity) quantity FROM shipments
                WHERE invoice_id IS NOT NULL GROUP BY invoice_id, stock_item_id
            ), billed AS (
                SELECT i.id invoice_id, i.varsymbol invoice_number, i.effective_tax_date invoice_date, li.stock_item_id,
                    IF(SUM(li.unit <> card.unit AND u.numerator IS NULL) = 0,
                        SUM(ROUND(CAST(li.quantity AS DECIMAL(32,12)) * COALESCE(u.numerator, 1) / COALESCE(NULLIF(u.denominator, 0), 1), 3)), NULL) quantity
                FROM scope s JOIN invoices i ON i.supplier_id = s.sid
                JOIN invoice_items li ON li.invoice_id = i.id AND li.item_kind = 'standard' AND li.quantity > 0
                JOIN stock_items card ON card.supplier_id = s.sid AND card.id = li.stock_item_id AND card.is_stocked = 1 AND card.item_type <> 'service'
                LEFT JOIN stock_item_units u ON u.supplier_id = s.sid AND u.stock_item_id = card.id AND u.is_sales_unit = 1 AND u.unit_code = li.unit AND li.unit <> card.unit
                LEFT JOIN revenues rev ON rev.invoice_id = i.id
                WHERE i.invoice_type = 'invoice' AND (rev.invoice_id IS NOT NULL OR i.status IN ('issued','sent','reminded','paid'))
                  AND COALESCE(rev.revenue_date, i.effective_tax_date) BETWEEN s.starts AND s.ends
                GROUP BY i.id, i.varsymbol, i.effective_tax_date, li.stock_item_id
            ), findings AS (
                SELECT CASE WHEN x.ambiguous_link THEN 'ambiguous_link'
                    WHEN x.invoice_id IS NULL AND x.order_link = 0 THEN 'missing_link' ELSE 'delivered_without_revenue' END kind,
                    'stock_and_journal' evidence, x.document_id, x.doc_number, x.doc_date, x.invoice_id, i.varsymbol invoice_number,
                    i.effective_tax_date invoice_date, x.stock_item_id, x.quantity
                FROM scope s JOIN shipments x ON x.doc_date >= s.starts
                LEFT JOIN revenues rev ON rev.invoice_id = x.invoice_id
                LEFT JOIN invoices i ON i.supplier_id = s.sid AND i.id = x.invoice_id
                WHERE rev.invoice_id IS NULL
                UNION ALL
                SELECT IF(b.quantity IS NULL, 'missing_link', 'invoiced_without_issue'), 'current_invoice',
                    NULL, NULL, NULL, b.invoice_id, b.invoice_number,
                    b.invoice_date, b.stock_item_id, b.quantity - COALESCE(x.quantity, 0)
                FROM billed b LEFT JOIN supplied x ON x.invoice_id = b.invoice_id AND x.stock_item_id = b.stock_item_id
                WHERE b.quantity IS NULL OR x.quantity IS NULL OR b.quantity > x.quantity
                UNION ALL
                SELECT 'missing_link', 'current_invoice', x.document_id, x.doc_number, x.doc_date, x.invoice_id, i.varsymbol,
                    i.effective_tax_date, x.stock_item_id, x.quantity
                FROM scope s JOIN shipments x ON x.doc_date >= s.starts
                JOIN revenues rev ON rev.invoice_id = x.invoice_id
                JOIN invoices i ON i.supplier_id = s.sid AND i.id = x.invoice_id
                WHERE NOT EXISTS (SELECT 1 FROM invoice_items li WHERE li.invoice_id = i.id AND li.stock_item_id = x.stock_item_id)
            )
            SELECT f.*, i.sku, i.name, i.unit FROM findings f
            JOIN scope s JOIN stock_items i ON i.supplier_id = s.sid AND i.id = f.stock_item_id
            ORDER BY COALESCE(f.doc_date, f.invoice_date), f.kind, f.document_id, f.invoice_id, f.stock_item_id LIMIT 201");
        $stmt->execute([$supplierId, $from, $date]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['document_id'] = isset($row['document_id']) ? (int) $row['document_id'] : null;
            $row['invoice_id'] = isset($row['invoice_id']) ? (int) $row['invoice_id'] : null;
        }
        return $rows;
    }

    private function costs(int $supplierId, string $from, string $date): array
    {
        $stmt = $this->db->pdo()->prepare("WITH scope AS (SELECT ? sid, CAST(? AS DATE) starts, CAST(? AS DATE) ends), affected AS (
                SELECT d.id, d.doc_number, d.doc_date, d.doc_type, d.invoice_id, d.journal_entry_id,
                    o.id AS reverses_document_id, d.accounting_purpose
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
            )
            SELECT d.id document_id, d.doc_number, d.doc_date, d.doc_type, d.invoice_id, d.reverses_document_id,
                e.id journal_entry_id, a.account_code, l.side, l.signed_amount amount, l.line_text,
                (SELECT JSON_ARRAYAGG(JSON_OBJECT('type', t.name, 'value', v.name) ORDER BY dim.dimension_type_id)
                    FROM journal_entry_line_dimensions dim JOIN dimension_types t ON t.id = dim.dimension_type_id
                    JOIN dimension_values v ON v.id = dim.dimension_value_id AND v.type_id = dim.dimension_type_id
                    WHERE dim.supplier_id = s.sid AND dim.line_id = l.id) dimensions
            FROM scope s JOIN affected d
            LEFT JOIN entries ref ON ref.document_id = d.id
            LEFT JOIN journal_entries e ON e.supplier_id = s.sid AND e.id = ref.journal_entry_id
                AND e.posted_at IS NOT NULL AND e.entry_date BETWEEN s.starts AND s.ends
            LEFT JOIN journal_entry_lines l ON l.supplier_id = s.sid AND l.entry_id = e.id
            LEFT JOIN chart_of_accounts a ON a.supplier_id = s.sid AND a.id = l.account_id
            WHERE e.id IS NULL OR (a.account_code LIKE '5%' AND (l.line_text NOT LIKE 'stock.line.%'
                OR EXISTS (SELECT 1 FROM stock_document_lines ml
                    WHERE ml.supplier_id = s.sid AND ml.document_id = COALESCE(d.reverses_document_id, d.id)
                    AND ml.line_no = CAST(SUBSTRING_INDEX(SUBSTRING(l.line_text, 12), ':', 1) AS UNSIGNED)
                    AND COALESCE(ml.accounting_purpose, d.accounting_purpose) IN ('sale','customer_return'))))
            ORDER BY d.doc_date, d.id, e.id, l.line_no LIMIT 201");
        $stmt->execute([$supplierId, $from, $date]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['dimensions'] = json_decode($row['dimensions'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }
}
