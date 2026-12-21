<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\Tax;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Stock\StockValuation;
use PDO;

final class StockTaxVatOrigins
{
    public function __construct(private readonly Connection $db) {}

    public function linked(int $supplierId, array $issue): array
    {
        $stmt = $this->db->pdo()->prepare("WITH scope AS (
            SELECT ? AS sid, ? AS doc, CAST(? AS DATE) AS cutoff
        ), issue_lines AS (
            SELECT l.id,l.stock_item_id,l.qty,d.warehouse_id
              FROM scope s JOIN stock_document_lines l ON l.supplier_id=s.sid AND l.document_id=s.doc
              JOIN stock_documents d ON d.supplier_id=l.supplier_id AND d.id=l.document_id
        ), fifo AS (
            SELECT f.stock_document_line_id, f.source_line_id, f.quantity_t / 1000 AS qty
              FROM scope s JOIN issue_lines l
              JOIN stock_fifo_book_allocations f ON f.supplier_id=s.sid AND f.stock_document_line_id=l.id
        ), single_receipts AS (
            SELECT l.id AS issue_line_id, MIN(r.id) AS source_line_id, l.qty
              FROM scope s JOIN issue_lines l
              JOIN stock_document_lines r ON r.supplier_id=s.sid AND r.stock_item_id=l.stock_item_id AND r.doc_date<=s.cutoff
              JOIN stock_documents d ON d.supplier_id=r.supplier_id AND d.id=r.document_id AND (d.warehouse_id=l.warehouse_id OR d.warehouse_to_id=l.warehouse_id)
             WHERE d.status='posted' AND d.doc_type IN ('receipt','transfer')
                AND NOT EXISTS (SELECT 1 FROM fifo f WHERE f.stock_document_line_id=l.id)
             GROUP BY l.id,l.qty HAVING COUNT(*)=1 AND MAX(d.doc_type='receipt')=1
        ), links AS (
            SELECT source_line_id,qty FROM fifo
            UNION ALL
            SELECT source_line_id,qty FROM single_receipts
        )
        SELECT COALESCE(r.purchase_invoice_item_id, m.purchase_invoice_item_id) AS source_id,
               r.stock_item_id, SUM(a.qty) AS qty
          FROM scope s JOIN links a
          JOIN stock_document_lines r ON r.supplier_id=s.sid AND r.id=a.source_line_id
          LEFT JOIN stock_purchase_matches m ON m.supplier_id=r.supplier_id AND m.stock_document_line_id=r.id
                AND m.match_date<=s.cutoff AND (m.reversed_on IS NULL OR m.reversed_on>s.cutoff) AND m.quantity=r.qty
         WHERE COALESCE(r.purchase_invoice_item_id, m.purchase_invoice_item_id) IS NOT NULL
         GROUP BY source_id,r.stock_item_id");
        $stmt->execute([$supplierId, $issue['id'], $issue['doc_date']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function invoiceRows(int $supplierId, array $sourceIds): array
    {
        $marks = implode(',', array_fill(0, count($sourceIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT pi.id, pi.purchase_invoice_id, pi.stock_item_id, pi.quantity,pi.unit,i.unit AS base_unit,p.issue_date,p.tax_date,
                IF(c.code IS NULL OR c.code='CZK',pi.total_without_vat,ROUND(pi.total_without_vat * p.exchange_rate,2)) AS net_czk,
                p.vat_deduction AS deduction_mode,
                (SELECT r.base_quantity FROM stock_acquisition_invoice_rows r
                  WHERE r.supplier_id=p.supplier_id AND r.purchase_invoice_item_id=pi.id ORDER BY r.journal_entry_id DESC LIMIT 1) AS base_quantity,
                (SELECT SUM(l.qty) FROM stock_document_lines l
                   JOIN stock_documents d ON d.supplier_id=l.supplier_id AND d.id=l.document_id AND d.status='posted'
                  WHERE l.supplier_id=p.supplier_id AND l.purchase_invoice_item_id=pi.id
                    AND d.doc_type='receipt' AND l.source_qty=pi.quantity) AS receipt_qty,
                COALESCE(SUM(IF(a.id IS NULL, 0, u.invoice_qty)), 0) AS used_qty,
                COALESCE(SUM(IF(a.id IS NULL, 0, u.stock_qty)), 0) AS used_stock_qty,
                COALESCE(SUM(IF(a.id IS NULL, 0, u.claimed_vat)), 0) AS used_vat
            FROM purchase_invoice_items pi JOIN purchase_invoices p ON p.id=pi.purchase_invoice_id
            JOIN stock_items i ON i.supplier_id=p.supplier_id AND i.id=pi.stock_item_id
            LEFT JOIN currencies c ON c.id=p.currency_id
            LEFT JOIN stock_tax_vat_sources u ON u.supplier_id=p.supplier_id AND u.purchase_invoice_item_id=pi.id
            LEFT JOIN stock_tax_assessments a ON a.supplier_id=u.supplier_id AND a.id=u.assessment_id AND a.cancelled_at IS NULL
            WHERE p.supplier_id=? AND pi.id IN ($marks) AND p.status NOT IN ('draft','cancelled') AND p.document_kind NOT IN ('advance','proforma','credit_note')
            GROUP BY pi.id,pi.purchase_invoice_id,pi.stock_item_id,pi.quantity,pi.unit,i.unit,p.supplier_id,p.issue_date,p.tax_date,p.vat_deduction,c.code,pi.total_without_vat,p.exchange_rate");
        $stmt->execute([$supplierId, ...$sourceIds]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    public function baseQuantity(array $row): int
    {
        $quantity = $row['base_quantity'] ?? $row['receipt_qty'];
        if ($quantity !== null) return StockValuation::qtyToT((string) $quantity);
        if (trim((string) $row['unit']) === '' || mb_strtolower(trim((string) $row['unit'])) === mb_strtolower((string) $row['base_unit'])) {
            return StockValuation::qtyToT((string) $row['quantity']);
        }
        return 0;
    }

    public function itemIds(int $supplierId, array $purchaseIds): array
    {
        if ($purchaseIds === []) return [];
        $marks = implode(',', array_fill(0, count($purchaseIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT i.id,i.stock_item_id
            FROM purchase_invoices p JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id
            WHERE p.supplier_id=? AND p.id IN ($marks)");
        $stmt->execute([$supplierId, ...$purchaseIds]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function creditInvoices(int $supplierId, array $purchaseIds): array
    {
        $marks = implode(',', array_fill(0, count($purchaseIds), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT p.id,p.parent_purchase_invoice_id,pi.id AS item_id,pi.stock_item_id
            FROM purchase_invoices p JOIN purchase_invoice_items pi ON pi.purchase_invoice_id=p.id
            WHERE p.supplier_id=? AND p.parent_purchase_invoice_id IN ($marks) AND p.document_kind='credit_note'
                AND p.status NOT IN ('draft','cancelled')");
        $stmt->execute([$supplierId, ...$purchaseIds]);
        $credits = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'item_id');
        foreach ($credits as &$credit) {
            $credit['shares'] = [(int) $credit['parent_purchase_invoice_id'] => 1];
        }
        unset($credit);
        $stmt = $this->db->pdo()->prepare("WITH affected AS (
            SELECT DISTINCT supplier_id, credit_id, credit_item_id FROM stock_price_credits
            WHERE supplier_id = ? AND purchase_id IN ($marks) AND reversed_on IS NULL
        )
        SELECT p.id, pi.id AS item_id, pi.stock_item_id, c.purchase_id, SUM(c.amount) AS amount
          FROM affected a
          JOIN purchase_invoices p ON p.supplier_id = a.supplier_id AND p.id = a.credit_id
          JOIN purchase_invoice_items pi ON pi.purchase_invoice_id = p.id AND pi.id = a.credit_item_id
          JOIN stock_price_credits c ON c.supplier_id = p.supplier_id AND c.credit_id = p.id
               AND c.credit_item_id = pi.id AND c.reversed_on IS NULL
         WHERE p.parent_purchase_invoice_id IS NULL AND p.document_kind = 'credit_note' AND p.status NOT IN ('draft','cancelled')
         GROUP BY p.id, pi.id, pi.stock_item_id, c.purchase_id ORDER BY pi.id, c.purchase_id");
        $stmt->execute([$supplierId, ...$purchaseIds]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int) $row['item_id'];
            $credits[$id] ??= ['id' => $row['id'], 'stock_item_id' => $row['stock_item_id'], 'shares' => []];
            $credits[$id]['shares'][(int) $row['purchase_id']] = StockValuation::valueToC($row['amount']);
        }
        return $credits;
    }
}
