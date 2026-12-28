<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use PDO;

final class StockAcquisitionReview
{
    public function __construct(private readonly Connection $db, private readonly StockFifoBookValuation $book) {}

    public function read(int $supplierId, string $date, string $kind, int $page, ?int $adjustmentId = null): array
    {
        $pdo = $this->db->pdo();
        if (!StockAccountingFeatures::enabled($pdo, $supplierId, 'settlements') || $page > 1000000) {
            throw new StockException('stock_match_ineligible', 'Zapněte vypořádání pořízení zásob.', 409);
        }
        if ($kind === 'tax' && !StockAccountingTaxSettings::hasAccess($pdo, $supplierId)) {
            throw new StockException('stock_tax_unavailable', 'Zapněte daňové posouzení zásob.', 403);
        }
        $methods = $pdo->prepare("SELECT 1 FROM stock_accounting_methods WHERE supplier_id = ? AND method = 'A' AND starts_on <= ? LIMIT 1");
        $methods->execute([$supplierId, $date]);
        if (!$methods->fetchColumn()) {
            throw new StockException('stock_match_ineligible', 'K tomuto datu není evidován způsob A.', 409);
        }
        $calendar = (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
        $from = $calendar->periodStart($calendar->fiscalYearOfDate($date));
        if ($page < 1 || ($adjustmentId !== null && $kind !== 'cost')) {
            throw new StockException('invalid_document', 'Zkontrolujte výběr dokladů.', 422);
        }
        if ($adjustmentId !== null) {
            return $this->compare($supplierId, $adjustmentId, $date);
        }
        $offset = ($page - 1) * 50;
        $method = "(SELECT m.method FROM stock_accounting_methods m WHERE m.supplier_id = d.supplier_id
            AND m.starts_on <= d.doc_date ORDER BY m.starts_on DESC LIMIT 1) = 'A'";
        $unknownUnit = StockUnitConverter::sqlUnknownUnit('unit', 'card_unit', 'packaging_code');
        $taxEnabled = StockAccountingTaxSettings::appliesSql('d.supplier_id', 'd.doc_date');
        $sql = match ($kind) {
            'cost' => "SELECT a.id, a.entry_date AS on_date, a.document_id, d.doc_number, a.journal_entry_id,
                        a.amount, a.price_credit_invoice_id AS invoice_id,
                        EXISTS (SELECT 1 FROM stock_dated_cost_breakdown b WHERE b.supplier_id = a.supplier_id
                            AND b.adjustment_id = a.id) AS traced
                FROM stock_dated_cost_adjustments a JOIN stock_documents d ON d.supplier_id = a.supplier_id AND d.id = a.document_id
                WHERE a.supplier_id = ? AND a.entry_date BETWEEN ? AND ? AND {$method} ORDER BY a.entry_date DESC, a.id DESC",
            'units' => "SELECT r.id, j.entry_date AS on_date, i.purchase_invoice_id AS invoice_id, j.document_no AS doc_number,
                    r.journal_entry_id, r.base_amount AS amount, r.base_quantity, c.name, i.unit, c.unit AS card_unit, u.unit_code AS packaging_code,
                    ROUND(i.quantity * COALESCE(u.numerator, 1) / COALESCE(u.denominator, 1), 3) AS current_quantity,
                    COALESCE((SELECT SUM(l.qty) FROM stock_document_lines l
                        JOIN stock_documents d ON d.supplier_id = l.supplier_id AND d.id = l.document_id
                        WHERE l.purchase_invoice_item_id = i.id AND l.supplier_id = r.supplier_id
                            AND d.doc_type = 'receipt' AND d.status = 'posted'),0)
                    + COALESCE((SELECT SUM(m.quantity) FROM stock_purchase_matches m
                        WHERE m.supplier_id = r.supplier_id AND m.purchase_invoice_item_id = i.id AND m.reversed_at IS NULL),0)
                    AS received_quantity
                FROM journal_entries j STRAIGHT_JOIN stock_acquisition_invoice_rows r ON r.supplier_id = j.supplier_id AND r.journal_entry_id = j.id
                JOIN purchase_invoice_items i ON i.id = r.purchase_invoice_item_id AND i.purchase_invoice_id = j.source_id
                JOIN stock_items c ON c.supplier_id = r.supplier_id AND c.id = r.stock_item_id
                LEFT JOIN stock_item_units u ON u.supplier_id = r.supplier_id AND u.stock_item_id = c.id AND u.unit_code = i.unit AND u.is_sales_unit = 1
                WHERE j.supplier_id = ? AND j.entry_date BETWEEN ? AND ? AND j.source_type = 'purchase_invoice'
                    AND j.reversed_by IS NULL AND j.posted_at IS NOT NULL AND r.base_quantity > 0
                HAVING base_quantity <> current_quantity OR received_quantity > base_quantity
                    OR {$unknownUnit}
                ORDER BY j.entry_date DESC, r.id DESC",
            'tax' => "SELECT d.id, d.doc_date AS on_date, d.id AS document_id, d.doc_number, d.journal_entry_id,
                    d.accounting_purpose, a.id AS assessment_id, a.vat_amount, a.nondeductible,
                    (SELECT SUM(l.value_total) FROM stock_document_lines l WHERE l.supplier_id = d.supplier_id AND l.document_id = d.id) AS amount
                FROM stock_documents d LEFT JOIN stock_tax_assessments a ON a.supplier_id = d.supplier_id AND a.active_document_id = d.id
                WHERE d.supplier_id = ? AND d.doc_date BETWEEN ? AND ? AND d.status = 'posted' AND d.doc_type = 'issue'
                    AND d.journal_entry_id IS NOT NULL AND (d.origin = 'inventory' OR d.accounting_purpose IN ('shortage','damage','disposal','donation','normal_loss'))
                    AND ({$taxEnabled} OR a.id IS NOT NULL) ORDER BY d.doc_date DESC, d.id DESC",
            default => throw new StockException('invalid_document', 'Vyberte podporovanou část kontroly.', 422),
        };
        $stmt = $pdo->prepare($sql . " LIMIT 51 OFFSET {$offset}");
        $stmt->execute([$supplierId, $from, $date]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => array_slice($rows, 0, 50), 'has_more' => count($rows) > 50];
    }

    private function compare(int $supplierId, int $id, string $date): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare("SELECT a.id, a.entry_date, a.amount, a.journal_entry_id, d.doc_date, d.id AS document_id,
                a.reverse_adjustment_id, m.reversed_on, COUNT(DISTINCT p.source_line_id) AS source_count,
                MIN(p.source_line_id) AS source_id
            FROM stock_dated_cost_adjustments a
            JOIN stock_documents d ON d.supplier_id = a.supplier_id AND d.id = a.document_id
            LEFT JOIN stock_dated_cost_parts p ON p.supplier_id = a.supplier_id AND p.adjustment_id = a.id
            LEFT JOIN stock_purchase_matches m ON m.supplier_id = a.supplier_id AND m.id = a.match_id
            WHERE a.supplier_id = ? AND a.id = ? AND a.entry_date <= ?
            GROUP BY a.id, a.entry_date, a.amount, a.journal_entry_id, d.doc_date, d.id, a.reverse_adjustment_id, m.reversed_on");
        $stmt->execute([$supplierId, $id, $date]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !StockAccountingMethod::isA($pdo, $supplierId, $row['entry_date'])) {
            throw new StockException('not_found', 'Oprava ocenění nenalezena.', 404);
        }
        $query = $pdo->prepare('SELECT b.source_line_id, b.target_document_id, b.target_line_id, b.warehouse_id, b.stock_item_id, b.kind,
            b.purpose, b.quantity, b.amount, b.account_code, b.counter_account_code, b.entry_date,
            d.doc_number AS target_doc_number, i.sku, i.name AS item_name, w.name AS warehouse_name
            FROM stock_dated_cost_breakdown b
            LEFT JOIN stock_items i ON i.supplier_id = b.supplier_id AND i.id = b.stock_item_id
            LEFT JOIN warehouses w ON w.supplier_id = b.supplier_id AND w.id = b.warehouse_id
            LEFT JOIN stock_documents d ON d.supplier_id = b.supplier_id AND d.id = b.target_document_id
            WHERE b.supplier_id = ? AND b.adjustment_id = ? ORDER BY b.id');
        $query->execute([$supplierId, $id]);
        $breakdown = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($breakdown) {
            return ['state' => 'traced', 'parts' => $breakdown];
        }
        if ((int) $row['source_count'] !== 1 || $row['reverse_adjustment_id'] || $row['reversed_on'] !== null) {
            return ['state' => 'manual'];
        }
        $query = $pdo->prepare('SELECT l.id, l.stock_item_id, l.qty, l.document_id FROM stock_document_lines l
            WHERE l.supplier_id = ? AND l.document_id = ? AND l.id = ?');
        $query->execute([$supplierId, $row['document_id'], $row['source_id']]);
        $line = $query->fetch(PDO::FETCH_ASSOC);
        if (!$line) {
            return ['state' => 'manual'];
        }
        $fifo = StockValuationMethod::forSupplier($pdo, $supplierId, $date)['fifo_from'];
        try {
            $lineage = $this->book->datedCostLineage($supplierId, [$line['id'] => $line], $row['doc_date'], $date, $fifo);
            $shares = $lineage['parts'][$line['id']] ?? [];
            $parts = StockDatedCostAdjustment::allocate($shares, $line, StockValuation::valueToC($row['amount']));
            $current = $this->book->reverseDatedDistribution($supplierId, $row['entry_date'], $date,
                array_values(array_unique([(int) $line['stock_item_id'], ...$lineage['items']])), $fifo, $id);
        } catch (StockException) {
            return ['state' => 'manual'];
        }
        $expected = 0;
        $targets = [];
        foreach ($parts as $part) {
            if ($part['kind'] !== 'expense') {
                $expected += $part['amount_c'];
            }
            $targets[] = ['kind' => $part['kind'], 'purpose' => $part['purpose'], 'document_id' => $part['target_document_id'],
                'amount' => StockValuation::cToDecimal($part['amount_c'])];
        }
        $actual = -array_sum($current['stock']);
        return ['state' => 'estimate', 'actual' => StockValuation::cToDecimal($actual), 'expected' => StockValuation::cToDecimal($expected),
            'difference' => StockValuation::cToDecimal($expected - $actual), 'targets' => $targets];
    }
}
