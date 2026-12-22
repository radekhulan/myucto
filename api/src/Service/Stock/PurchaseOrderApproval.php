<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseOrderRepository;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class PurchaseOrderApproval
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseOrderRepository $orders,
        private readonly ActivityLogger $logger,
    ) {}

    public function policy(int $supplierId, bool $currentRead = false): ?array
    {
        $settings = $this->settings->get($supplierId, $currentRead);
        return $settings['managed'] && $settings['procurement_review'] ? $settings : null;
    }

    public function request(int $supplierId, array $order, int $userId, int $version): void
    {
        if ($order['approval_status'] === 'pending') {
            if ($order['approval_requested_by'] === $userId) return;
            throw new StockException('order_approval_pending', 'Objednávka už čeká na schválení.', 409);
        }
        if ($order['approval_status'] === 'approved') return;
        $this->assertVersion($order, $version);
        if ($this->orders->lines($supplierId, $order['id']) === []) {
            throw new StockException('invalid_order', 'Objednávka musí mít aspoň jeden řádek.');
        }
        $this->orders->putApproval($supplierId, $order['id'], 'pending', $userId, null, null);
        $this->log($supplierId, $order['id'], $userId, 'requested');
    }

    public function decide(int $supplierId, array $order, int $userId, int $version, string $decision, ?string $reason, array $policy): void
    {
        if ($order['approval_decided_by'] === $userId && $order['approval_status'] === $decision) return;
        if ($order['approval_status'] !== 'pending') {
            throw new StockException('order_approval_not_pending', 'Objednávka už nečeká na rozhodnutí.', 409);
        }
        $this->assertVersion($order, $version);
        if ($userId === $order['approval_requested_by'] || $userId === $order['created_by']) {
            throw new StockException('order_approval_self', 'O objednávce musí rozhodnout jiná osoba.', 403);
        }
        if ($decision === 'approved') $this->checkBudget($supplierId, $order, $policy);
        $this->orders->putApproval($supplierId, $order['id'], $decision, $order['approval_requested_by'], $userId, $reason);
        $this->log($supplierId, $order['id'], $userId, $decision, $reason);
    }

    public function assertSendAllowed(int $supplierId, array $order, ?array $policy): void
    {
        if ($policy === null) return;
        if ($order['approval_status'] !== 'approved') {
            throw new StockException('order_approval_required', 'Před odesláním vyžádejte schválení objednávky.', 409);
        }
        $this->checkBudget($supplierId, $order, $policy);
    }

    public function snapshot(int $supplierId, array $order): ?array
    {
        $policy = $this->policy($supplierId);
        if ($policy === null) return null;
        return [
            'status' => $order['approval_status'], 'requested_by' => $order['approval_requested_by'], 'version' => $order['approval_version'],
            'decided_by' => $order['approval_decided_by'], 'reason' => $order['approval_reason'],
            'budget' => $this->budget($supplierId, $order, $policy),
        ];
    }

    public function invalidate(int $supplierId, array $order, ?int $userId): void
    {
        $this->orders->putApproval($supplierId, $order['id'], 'none', null, null, null);
        if ($order['approval_status'] !== 'none') $this->log($supplierId, $order['id'], $userId, 'invalidated');
    }

    private function assertVersion(array $order, int $version): void
    {
        if ($order['approval_version'] !== $version) {
            throw new StockException('order_approval_changed', 'Objednávka se mezitím změnila. Načtěte ji znovu.', 409);
        }
    }

    public function checkBudget(int $supplierId, array $order, ?array $policy): void
    {
        if ($policy === null) return;
        $budget = $this->budget($supplierId, $order, $policy);
        if ($budget === null) return;
        if ($budget['order_czk'] === null || $budget['unknown_rate_count'] > 0) {
            throw new StockException('order_budget_rate_missing', 'Pro kontrolu nákupního rozpočtu doplňte směnný kurz.', 409, $budget);
        }
        if ($budget['order_czk'] > $budget['available_czk']) {
            throw new StockException('order_budget_exceeded', 'Objednávka překračuje dostupný měsíční nákupní rozpočet.', 409, $budget);
        }
    }

    private function budget(int $supplierId, array $order, array $policy): ?array
    {
        $limit = $policy['procurement_budget_czk'];
        if ($limit === null) return null;
        $start = (new DateTimeImmutable($order['order_date']))->modify('first day of this month');
        $stmt = $this->db->pdo()->prepare(
            "WITH month_orders AS (
                SELECT o.id, o.state, o.total_without_vat,
                       CASE WHEN c.code = 'CZK' THEN 1 ELSE NULLIF(o.exchange_rate, 0) END AS rate
                  FROM purchase_orders o JOIN currencies c ON c.id = o.currency_id AND c.supplier_id = o.supplier_id
                 WHERE o.supplier_id = ? AND o.order_date >= ? AND o.order_date < ?
                   AND (o.state <> 'draft' OR o.approval_status = 'approved')
            ), closure AS (
                SELECT mo.id, SUM(GREATEST(0, COALESCE(l.qty_confirmed, l.qty_ordered) - l.qty_cancelled) * l.unit_price) AS retained
                  FROM month_orders mo JOIN purchase_order_lines l ON l.order_id = mo.id AND l.supplier_id = ?
                 WHERE mo.state = 'closed' GROUP BY mo.id
            ), commitments AS (
                SELECT mo.id, mo.state, CASE
                    WHEN mo.state = 'cancelled' THEN 0
                    WHEN mo.state = 'closed' THEN ROUND(COALESCE(c.retained, 0) * mo.rate, 2)
                    ELSE ROUND(mo.total_without_vat * mo.rate, 2)
                END AS reserved_czk
                  FROM month_orders mo LEFT JOIN closure c ON c.id = mo.id
            ), billed AS (
                SELECT pol.order_id, SUM(ROUND(i.total_without_vat * CASE WHEN c.code = 'CZK' THEN 1 ELSE NULLIF(pi.exchange_rate, 0) END, 2)) AS spent_czk,
                       SUM(c.code <> 'CZK' AND (pi.exchange_rate IS NULL OR pi.exchange_rate = 0)) AS unknown_rates
                  FROM month_orders mo JOIN purchase_order_lines pol ON pol.order_id = mo.id AND pol.supplier_id = ?
                  JOIN purchase_invoice_items i ON i.purchase_order_line_id = pol.id
                  JOIN purchase_invoices pi ON pi.id = i.purchase_invoice_id AND pi.supplier_id = pol.supplier_id
                  JOIN currencies c ON c.id = pi.currency_id AND c.supplier_id = pi.supplier_id
                 WHERE pi.status IN ('received', 'booked', 'paid') AND pi.document_kind IN ('invoice', 'receipt', 'credit_note')
                 GROUP BY pol.order_id
            )
            SELECT COALESCE(SUM(CASE WHEN mo.state = 'cancelled' THEN 0 ELSE GREATEST(0, mo.reserved_czk - COALESCE(b.spent_czk, 0)) END), 0) AS reserved_czk,
                   COALESCE(SUM(b.spent_czk), 0) AS spent_czk,
                   SUM((mo.reserved_czk IS NULL) + COALESCE(b.unknown_rates, 0)) AS unknown_rate_count
              FROM commitments mo LEFT JOIN billed b ON b.order_id = mo.id WHERE mo.id <> ?"
        );
        $stmt->execute([$supplierId, $start->format('Y-m-d'), $start->modify('+1 month')->format('Y-m-d'), $supplierId, $supplierId, $order['id']]);
        $totals = $stmt->fetch(PDO::FETCH_ASSOC);
        $currency = $this->db->pdo()->prepare('SELECT code FROM currencies WHERE supplier_id = ? AND id = ?');
        $currency->execute([$supplierId, $order['currency_id']]);
        $rate = $currency->fetchColumn() === 'CZK' ? 1.0 : (float) $order['exchange_rate'];
        return [
            'period' => $start->format('Y-m'), 'limit_czk' => (float) $limit,
            'order_czk' => $rate > 0 ? round((float) $order['total_without_vat'] * $rate, 2) : null,
            'reserved_czk' => (float) $totals['reserved_czk'], 'spent_czk' => (float) $totals['spent_czk'],
            'available_czk' => round($limit - (float) $totals['reserved_czk'] - (float) $totals['spent_czk'], 2),
            'unknown_rate_count' => (int) $totals['unknown_rate_count'],
        ];
    }

    private function log(int $supplierId, int $orderId, ?int $userId, string $decision, ?string $reason = null): void
    {
        $this->logger->log('stock.order_approval_' . $decision, $userId, 'purchase_order', $orderId, ['reason' => $reason], supplierId: $supplierId);
    }
}
