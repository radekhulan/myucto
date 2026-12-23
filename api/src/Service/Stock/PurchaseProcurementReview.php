<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseOrderRepository;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class PurchaseProcurementReview
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseOrderApproval $approval,
        private readonly PurchaseOrderRepository $orders,
        private readonly ActivityLogger $logger,
    ) {}

    public function preview(int $supplierId, int $invoiceId, ?int $orderId): array
    {
        $policy = $this->approval->policy($supplierId);
        if ($policy === null) return ['enabled' => false];
        $invoice = $this->invoice($supplierId, $invoiceId);
        $pdo = $this->db->pdo();
        $candidate = $pdo->prepare(
            "SELECT id, order_number, order_date FROM purchase_orders
              WHERE supplier_id = ? AND vendor_id = ? AND state NOT IN ('draft', 'cancelled') ORDER BY id DESC LIMIT 25"
        );
        $candidate->execute([$supplierId, $invoice['vendor_id']]);
        $orders = $candidate->fetchAll(PDO::FETCH_ASSOC);
        $items = $pdo->prepare(
            "SELECT i.id, i.description, i.stock_item_id, i.unit, i.quantity, i.total_without_vat, i.purchase_order_line_id,
                    i.procurement_service_confirmed, pol.order_id,
                    EXISTS (SELECT 1 FROM procurement_allocations a
                            WHERE a.supplier_id = pi.supplier_id AND a.purchase_invoice_id = pi.id
                              AND a.purchase_invoice_item_id = i.id) AS managed_allocation
               FROM purchase_invoices pi JOIN purchase_invoice_items i ON i.purchase_invoice_id = pi.id
               LEFT JOIN purchase_order_lines pol ON pol.supplier_id = pi.supplier_id AND pol.id = i.purchase_order_line_id
              WHERE pi.supplier_id = ? AND pi.id = ? AND i.item_kind <> 'text' ORDER BY i.order_index, i.id"
        );
        $items->execute([$supplierId, $invoiceId]);
        $items = $items->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_values(array_unique(array_filter(array_map('intval', [...array_column($items, 'order_id'), $orderId]))));
        $orderLines = $this->orderLines($supplierId, $invoice['vendor_id'], $ids);
        $received = $this->orders->receivedByOrder($supplierId, $ids);
        $linkedLineIds = array_values(array_intersect(array_keys($orderLines), array_column($items, 'purchase_order_line_id')));
        $billed = $this->alreadyBilled($supplierId, $invoiceId, $linkedLineIds);
        $current = [];
        foreach ($items as $item) {
            $id = (int) $item['purchase_order_line_id'];
            if (isset($orderLines[$id]) && $item['unit'] === $orderLines[$id]['unit']) {
                $current[$id] = ($current[$id] ?? 0) + (float) $item['quantity'];
            }
        }
        $comparisons = [];
        foreach ($items as $item) {
            $id = (int) $item['purchase_order_line_id'];
            $line = $orderLines[$id] ?? null;
            $comparisons[] = [
                'invoice_item_id' => (int) $item['id'], 'description' => $item['description'], 'unit' => $item['unit'],
                'quantity' => (float) $item['quantity'], 'stock_item_id' => $item['stock_item_id'],
                'managed_allocation' => (bool) $item['managed_allocation'],
                'order_line_id' => $line === null ? null : $id,
                'comparison' => $line === null ? null : self::compare($invoice, $item, $line, (float) ($received[$id] ?? 0), $billed[$id] ?? 0.0, $current[$id] ?? 0.0, $policy),
            ];
        }
        return [
            'enabled' => true, 'editable' => self::editable($invoice), 'orders' => $orders, 'lines' => $comparisons,
            'order_lines' => array_values(array_filter($orderLines, static fn (array $line): bool => (int) $line['order_id'] === $orderId)),
        ];
    }

    public function link(int $supplierId, int $invoiceId, int $itemId, ?int $lineId, bool $serviceConfirmed, int $userId): void
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            if ($this->approval->policy($supplierId, true) === null) {
                throw new StockException('procurement_review_disabled', 'Předběžná kontrola nákupu není zapnutá.', 409);
            }
            $invoice = $this->invoice($supplierId, $invoiceId, true);
            if (!self::editable($invoice)) {
                throw new StockException('procurement_invoice_locked', 'Přiřazení lze měnit u konceptu před odesláním ke schválení.', 409);
            }
            $itemQuery = $pdo->prepare("SELECT id, COALESCE(stock_item_id, 0) AS stock_item_id FROM purchase_invoice_items WHERE purchase_invoice_id = ? AND id = ? AND item_kind <> 'text' FOR UPDATE");
            $itemQuery->execute([$invoiceId, $itemId]);
            $item = $itemQuery->fetch(PDO::FETCH_ASSOC);
            if ($item === false) throw new StockException('not_found', 'Řádek faktury nebyl nalezen.', 404);
            $allocation = $pdo->prepare('SELECT id FROM procurement_allocations WHERE supplier_id = ? AND purchase_invoice_id = ? AND purchase_invoice_item_id = ? LIMIT 1 FOR UPDATE');
            $allocation->execute([$supplierId, $invoiceId, $itemId]);
            if ($allocation->fetchColumn() !== false) {
                throw new StockException('procurement_invoice_locked', 'Přiřazení tohoto řádku spravujte v čerpání schválených nákupů.', 409);
            }
            if ($lineId !== null) {
                $lineQuery = $pdo->prepare(
                    "SELECT COALESCE(l.stock_item_id, 0) AS stock_item_id FROM purchase_order_lines l
                      JOIN purchase_orders o ON o.id = l.order_id AND o.supplier_id = l.supplier_id
                     WHERE l.supplier_id = ? AND l.id = ? AND o.vendor_id = ? AND o.state NOT IN ('draft', 'cancelled') FOR UPDATE"
                );
                $lineQuery->execute([$supplierId, $lineId, $invoice['vendor_id']]);
                $lineStock = $lineQuery->fetchColumn();
                if ($lineStock === false || ((int) $item['stock_item_id'] > 0 && (int) $lineStock !== (int) $item['stock_item_id'])
                    || ($serviceConfirmed && (int) $lineStock !== 0)) {
                    throw new StockException('procurement_invalid_line', 'Řádek objednávky neodpovídá dodavateli nebo skladové kartě faktury.', 422);
                }
            }
            $stmt = $pdo->prepare('UPDATE purchase_invoice_items SET purchase_order_line_id = ?, procurement_service_confirmed = ? WHERE purchase_invoice_id = ? AND id = ?');
            $stmt->execute([$lineId, (int) ($lineId !== null && $serviceConfirmed), $invoiceId, $itemId]);
            $this->logger->log('purchase_invoice.procurement_link', $userId, 'purchase_invoice', $invoiceId, [
                'invoice_item_id' => $itemId, 'order_line_id' => $lineId, 'service_confirmed' => $lineId !== null && $serviceConfirmed,
            ], supplierId: $supplierId);
            if ($own) $pdo->commit();
        } finally {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private function invoice(int $supplierId, int $invoiceId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT p.vendor_id, p.status, p.approval_status, p.exchange_rate, p.document_kind, c.code AS currency
               FROM purchase_invoices p JOIN currencies c ON c.id = p.currency_id AND c.supplier_id = p.supplier_id
              WHERE p.supplier_id = ? AND p.id = ?' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new StockException('not_found', 'Přijatý doklad nebyl nalezen.', 404);
    }

    private static function editable(array $invoice): bool
    {
        return $invoice['status'] === 'draft' && in_array($invoice['approval_status'], ['none', 'rejected'], true);
    }

    private function orderLines(int $supplierId, int $vendorId, array $ids): array
    {
        if ($ids === []) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT l.id, l.order_id, l.description, l.unit, l.stock_item_id, l.unit_price, l.qty_ordered, l.qty_confirmed,
                    l.qty_cancelled, o.order_number, o.created_by AS buyer_user_id, u.name AS buyer_name, o.exchange_rate, c.code AS currency
               FROM purchase_orders o JOIN purchase_order_lines l ON l.order_id = o.id AND l.supplier_id = o.supplier_id
               JOIN currencies c ON c.id = o.currency_id AND c.supplier_id = o.supplier_id
               LEFT JOIN users u ON u.id = o.created_by
              WHERE o.supplier_id = ? AND o.vendor_id = ? AND o.id IN ($marks) AND o.state NOT IN ('draft', 'cancelled')
              ORDER BY l.line_no, l.id"
        );
        $stmt->execute([$supplierId, $vendorId, ...$ids]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    private function alreadyBilled(int $supplierId, int $invoiceId, array $lineIds): array
    {
        if ($lineIds === []) return [];
        $marks = implode(',', array_fill(0, count($lineIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "WITH earlier AS (
                SELECT p.id AS invoice_id, p.document_kind, i.id, i.quantity, l.id AS line_id
                  FROM purchase_order_lines l JOIN purchase_invoice_items i ON i.purchase_order_line_id = l.id AND i.unit = l.unit
                  JOIN purchase_invoices p ON p.id = i.purchase_invoice_id AND p.supplier_id = l.supplier_id
                 WHERE l.supplier_id = ? AND l.id IN ($marks) AND p.id <> ?
                   AND p.status IN ('received', 'booked', 'paid') AND p.document_kind IN ('invoice', 'receipt', 'credit_note')
            ), returned AS (
                SELECT e.id, SUM(m.quantity) AS quantity
                  FROM earlier e JOIN stock_return_matches m ON m.purchase_invoice_id = e.invoice_id AND m.purchase_invoice_item_id = e.id
                 WHERE m.supplier_id = ? AND e.document_kind = 'credit_note' AND m.reversed_on IS NULL GROUP BY e.id
            )
            SELECT e.line_id, SUM(CASE WHEN e.document_kind = 'credit_note' THEN -COALESCE(r.quantity, 0) ELSE e.quantity END) AS quantity
              FROM earlier e LEFT JOIN returned r ON r.id = e.id GROUP BY e.line_id"
        );
        $stmt->execute([$supplierId, ...$lineIds, $invoiceId, $supplierId]);
        return array_map('floatval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'quantity', 'line_id'));
    }

    private static function compare(array $invoice, array $item, array $line, float $received, float $billed, float $current, array $policy): array
    {
        $quantity = max(0, PurchaseOrderStateService::effectiveQtyT($line)) / 1000;
        $unitMatches = $item['unit'] === $line['unit'];
        $service = $line['stock_item_id'] === null;
        $issues = [];
        $allowed = 1 + $policy['procurement_qty_tolerance'] / 100;
        $cumulative = round($current + $billed, 3);
        if (!$unitMatches) $issues[] = 'different_unit';
        if ($invoice['document_kind'] !== 'credit_note' && $unitMatches) {
            if ($cumulative > round($quantity * $allowed, 3)) $issues[] = 'over_ordered';
            if (!$service && $cumulative > round($received * $allowed, 3)) $issues[] = 'over_received';
            if ($service && !$item['procurement_service_confirmed']) $issues[] = 'service_confirmation';
        }
        $sameCurrency = $invoice['currency'] === $line['currency'];
        $orderRate = $sameCurrency || $line['currency'] === 'CZK' ? 1.0 : (float) $line['exchange_rate'];
        $invoiceRate = $sameCurrency || $invoice['currency'] === 'CZK' ? 1.0 : (float) $invoice['exchange_rate'];
        $orderPrice = $orderRate > 0 ? (float) $line['unit_price'] * $orderRate : null;
        $itemQty = (float) $item['quantity'];
        $invoicePrice = $itemQty !== 0.0 && $invoiceRate > 0 ? abs((float) $item['total_without_vat'] / $itemQty) * $invoiceRate : null;
        if ($invoiceRate <= 0 || $orderRate <= 0) $issues[] = 'exchange_rate_missing';
        if ($unitMatches && $invoicePrice !== null && $orderPrice !== null && $invoicePrice > round($orderPrice * (1 + $policy['procurement_price_tolerance'] / 100), 6)) {
            $issues[] = 'over_price';
        }
        return [
            'order_id' => (int) $line['order_id'], 'order_number' => $line['order_number'],
            'buyer_user_id' => $line['buyer_user_id'], 'buyer_name' => $line['buyer_name'],
            'ordered' => $quantity, 'received' => $service ? null : $received,
            'previously_billed' => max(0, $billed), 'current_billed' => $unitMatches ? $current : null,
            'remaining' => $unitMatches ? max(0, ($service ? $quantity : min($quantity, $received)) - $billed) : null,
            'order_variance' => $unitMatches ? max(0, round($cumulative - $quantity, 3)) : null,
            'delivery_variance' => $unitMatches && !$service ? max(0, round($cumulative - $received, 3)) : null,
            'order_price' => $orderPrice, 'invoice_price' => $invoicePrice, 'currency' => $sameCurrency ? $invoice['currency'] : 'CZK',
            'service_confirmed' => $service ? (bool) $item['procurement_service_confirmed'] : null, 'issues' => $issues,
        ];
    }
}
