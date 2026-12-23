<?php

declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class ProcurementMatchRepository
{
    public function __construct(private readonly Connection $db) {}

    public function invoice(int $supplierId, int $invoiceId, bool $lock): array
    {
        return $this->rows(
            'SELECT p.id, p.vendor_id, p.vendor_invoice_number, p.currency_id, p.exchange_rate, p.document_kind,
                    p.issue_date, p.status, p.approval_status, p.total_without_vat, p.total_with_vat, p.rounding,
                    p.project_id, p.parent_purchase_invoice_id, p.advance_purchase_invoice_id, p.advance_paid_amount,
                    p.procurement_order_reference, p.procurement_contract_reference,
                    (SELECT c.code FROM currencies c WHERE c.id = p.currency_id AND c.supplier_id = p.supplier_id) AS currency
               FROM purchase_invoices p
              WHERE p.supplier_id = ? AND p.id = ?',
            [$supplierId, $invoiceId], $lock,
        )[0] ?? throw new ProcurementException('not_found', 'Přijatý doklad nebyl nalezen.', 404);
    }

    public function items(int $invoiceId, bool $lock): array
    {
        $rows = $this->rows(
            'SELECT id, item_kind, description, seller_item_code, item_ean, stock_item_id, quantity, unit,
                    total_without_vat, total_with_vat, vat_rate_snapshot, advance_purchase_invoice_id, purchase_order_line_id
               FROM purchase_invoice_items WHERE purchase_invoice_id = ? ORDER BY order_index, id',
            [$invoiceId], $lock,
        );
        $out = [];
        foreach ($rows as $index => $item) {
            if ($item['item_kind'] === 'text') continue;
            $out[(int) $item['id']] = $item + ['position' => $index + 1];
        }
        return $out;
    }

    public function allocations(int $supplierId, int $invoiceId, bool $lock): array
    {
        return $this->rows(
            'SELECT id, document_id, document_revision, line_id, purchase_invoice_item_id, quantity, net_amount, gross_amount,
                    confirmed_by, confirmed_at, consumed_at, item_fingerprint
               FROM procurement_allocations WHERE supplier_id = ? AND purchase_invoice_id = ? ORDER BY purchase_invoice_item_id, line_id',
            [$supplierId, $invoiceId], $lock,
        );
    }

    public function hasAllocations(int $supplierId, int $invoiceId): bool
    {
        return $this->rows('SELECT id FROM procurement_allocations WHERE supplier_id = ? AND purchase_invoice_id = ? LIMIT 1',
            [$supplierId, $invoiceId], true) !== [];
    }

    public function exactDuplicate(int $supplierId, array $invoice): bool
    {
        return $this->rows(
            "SELECT id FROM purchase_invoices WHERE supplier_id = ? AND vendor_id = ? AND vendor_invoice_number = ?
                AND issue_date = ? AND id <> ? AND status <> 'cancelled' LIMIT 1",
            [$supplierId, $invoice['vendor_id'], $invoice['vendor_invoice_number'], $invoice['issue_date'], $invoice['id']],
        ) !== [];
    }

    public function sources(int $supplierId, array $lineIds, bool $lock): array
    {
        if ($lineIds === []) return [];
        $marks = self::marks($lineIds);
        return array_column($this->rows(
            "SELECT l.*, d.status, d.revision, d.kind, d.number, d.title, d.currency_id, d.vendor_id,
                    d.document_date, d.valid_until, d.contract_type, d.parent_id, d.purchase_order_id,
                    d.approved_at, d.exchange_rate, c.code AS currency,
                    (SELECT po.order_number FROM purchase_orders po WHERE po.supplier_id = d.supplier_id AND po.id = d.purchase_order_id) AS stock_order_number,
                    (SELECT r.id FROM procurement_approval_runs r WHERE r.supplier_id = d.supplier_id AND r.document_id = d.id
                        AND r.revision = d.revision AND r.status = 'approved' ORDER BY r.round DESC LIMIT 1) AS approval_run_id
               FROM procurement_lines l JOIN procurement_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
               JOIN currencies c ON c.id = d.currency_id AND c.supplier_id = d.supplier_id
              WHERE l.supplier_id = ? AND l.id IN ($marks) ORDER BY d.id, l.id",
            [$supplierId, ...$lineIds], $lock,
        ), null, 'id');
    }

    public function candidateIds(int $supplierId, array $invoice, array $settings, string $search): array
    {
        $contracts = $settings['contracts_enabled'] ? "d.kind IN ('order', 'contract')" : "d.kind = 'order'";
        $prefix = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $filter = $search === '' ? '' : " AND (d.number LIKE ? ESCAPE '!' OR d.title LIKE ? ESCAPE '!' OR po.order_number LIKE ? ESCAPE '!')";
        $result = $this->rows(
            "SELECT l.id FROM procurement_documents d
               JOIN procurement_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
               LEFT JOIN purchase_orders po ON po.supplier_id = d.supplier_id AND po.id = d.purchase_order_id
              WHERE d.supplier_id = ? AND d.vendor_id = ? AND d.status = 'approved' AND l.closed_at IS NULL AND $contracts $filter
              ORDER BY d.document_date DESC, d.id DESC, l.line_no LIMIT 200",
            $search === '' ? [$supplierId, $invoice['vendor_id']] : [$supplierId, $invoice['vendor_id'], $prefix, $prefix, $prefix],
        );
        if ($settings['ai_enabled'] && ($invoice['procurement_order_reference'] !== null || $invoice['procurement_contract_reference'] !== null)) {
            $references = $this->rows(
                "SELECT l.id FROM procurement_documents d
                   JOIN procurement_lines l ON l.supplier_id = d.supplier_id AND l.document_id = d.id
                   LEFT JOIN purchase_orders po ON po.supplier_id = d.supplier_id AND po.id = d.purchase_order_id
                  WHERE d.supplier_id = ? AND d.vendor_id = ? AND d.status = 'approved' AND l.closed_at IS NULL AND $contracts
                    AND ((d.kind = 'order' AND (d.number = ? OR po.order_number = ?)) OR (d.kind = 'contract' AND d.number = ?))
                  ORDER BY d.id, l.line_no LIMIT 201",
                [$supplierId, $invoice['vendor_id'], $invoice['procurement_order_reference'], $invoice['procurement_order_reference'], $invoice['procurement_contract_reference']],
            );
            $result = [...$references, ...$result];
        }
        return array_values(array_unique(array_map('intval', array_column($result, 'id'))));
    }

    public function previous(int $supplierId, int $invoiceId, array $sources, bool $lock): array
    {
        if ($sources === []) return [];
        $lineIds = array_keys($sources);
        $marks = self::marks($lineIds);
        $previous = $this->rows(
            "SELECT line_id, net_amount, gross_amount, quantity FROM procurement_allocations
              WHERE supplier_id = ? AND line_id IN ($marks) AND consumed_at IS NOT NULL AND purchase_invoice_id <> ?",
            [$supplierId, ...$lineIds, $invoiceId], $lock,
        );
        $legacy = array_column(array_filter($sources, static fn (array $source): bool => $source['purchase_order_line_id'] !== null), 'id', 'purchase_order_line_id');
        if ($legacy !== []) {
            $legacyMarks = self::marks($legacy);
            foreach ($this->rows(
                "SELECT i.purchase_order_line_id, i.total_without_vat AS net_amount, i.total_with_vat AS gross_amount, i.quantity
                   FROM purchase_invoice_items i
                   JOIN purchase_invoices p ON p.id = i.purchase_invoice_id AND p.supplier_id = ?
                   LEFT JOIN procurement_allocations a ON a.supplier_id = p.supplier_id AND a.purchase_invoice_item_id = i.id AND a.consumed_at IS NOT NULL
                  WHERE i.purchase_order_line_id IN ($legacyMarks) AND p.id <> ? AND p.status IN ('received','booked','paid')
                    AND p.document_kind IN ('invoice','receipt') AND i.quantity > 0 AND i.total_without_vat > 0 AND a.id IS NULL",
                [$supplierId, ...array_keys($legacy), $invoiceId],
            ) as $row) {
                $previous[] = $row + ['line_id' => $legacy[(int) $row['purchase_order_line_id']]];
            }
        }
        $totals = [];
        foreach ($previous as $row) {
            $id = (int) $row['line_id'];
            $totals[$id] ??= ['net' => 0, 'gross' => 0, 'qty' => 0];
            $totals[$id]['net'] += ProcurementMatching::units($row['net_amount'], 2);
            $totals[$id]['gross'] += ProcurementMatching::units($row['gross_amount'], 2);
            $totals[$id]['qty'] += ProcurementMatching::units($row['quantity'], 4);
        }
        return $totals;
    }

    public function stock(int $supplierId, array $sources, bool $lock): array
    {
        $ids = array_values(array_unique(array_filter(array_column($sources, 'purchase_order_line_id'))));
        if ($ids === []) return [];
        $marks = self::marks($ids);
        $out = array_column($this->rows(
            "SELECT l.id, l.order_id, l.unit, l.stock_item_id, l.qty_ordered, l.qty_confirmed, l.qty_cancelled, l.unit_price,
                    o.state, o.vendor_id, o.currency_id
               FROM purchase_order_lines l JOIN purchase_orders o ON o.id = l.order_id AND o.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.id IN ($marks) ORDER BY o.id, l.id",
            [$supplierId, ...$ids], $lock,
        ), null, 'id');
        foreach ($this->rows(
            "SELECT l.purchase_order_line_id, CASE WHEN d.doc_type = 'receipt' THEN l.qty ELSE -l.qty END AS qty
               FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.purchase_order_line_id IN ($marks) AND d.status IN ('posted','reversed')",
            [$supplierId, ...$ids], $lock,
        ) as $receipt) {
            $id = (int) $receipt['purchase_order_line_id'];
            if (isset($out[$id])) $out[$id]['received'] = ($out[$id]['received'] ?? 0) + ProcurementMatching::units($receipt['qty'], 4);
        }
        return $out;
    }

    public function replace(int $supplierId, int $invoiceId, array $allocations): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('DELETE FROM procurement_allocations WHERE supplier_id = ? AND purchase_invoice_id = ? AND consumed_at IS NULL')->execute([$supplierId, $invoiceId]);
        foreach (array_chunk($allocations, 100) as $batch) {
            $values = implode(',', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
            $params = [];
            foreach ($batch as $part) {
                array_push($params, $supplierId, $part['document_id'], $part['line_id'], $part['document_revision'],
                    $invoiceId, $part['purchase_invoice_item_id'], $part['net_amount'], $part['gross_amount'],
                    $part['quantity'], $part['confirmed_by'], $part['confirmed_at'], $part['item_fingerprint']);
            }
            $pdo->prepare("INSERT INTO procurement_allocations
                (supplier_id, document_id, line_id, document_revision, purchase_invoice_id, purchase_invoice_item_id,
                 net_amount, gross_amount, quantity, confirmed_by, confirmed_at, item_fingerprint) VALUES $values")->execute($params);
        }
    }

    public function markConsumed(int $supplierId, int $invoiceId, array $ids): void
    {
        if ($ids === []) return;
        $marks = self::marks($ids);
        $this->db->pdo()->prepare(
            "UPDATE procurement_allocations SET consumed_at = CURRENT_TIMESTAMP()
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND consumed_at IS NULL AND id IN ($marks)",
        )->execute([$supplierId, $invoiceId, ...$ids]);
    }

    public function setReferences(int $supplierId, int $invoiceId, ?string $order, ?string $contract): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoices SET procurement_order_reference = ?, procurement_contract_reference = ? WHERE supplier_id = ? AND id = ?',
        )->execute([$order, $contract, $supplierId, $invoiceId]);
    }

    private function rows(string $sql, array $params, bool $lock = false): array
    {
        $query = $this->db->pdo()->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
