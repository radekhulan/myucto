<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use PDO;

final class PurchaseProcurementTasks
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseOrderApproval $approval,
        private readonly PurchaseProcurementReview $review,
        private readonly ActivityLogger $logger,
    ) {}

    public function forInvoice(int $supplierId, int $invoiceId): array
    {
        return $this->load('t.purchase_invoice_id = ?', [$supplierId, $invoiceId]);
    }

    public function forOrder(int $supplierId, int $orderId, int $userId): array
    {
        if ($this->approval->policy($supplierId) === null) return [];
        return $this->load('t.purchase_order_id = ? AND t.assigned_to = ?', [$supplierId, $orderId, $userId]);
    }

    public function countByOrders(int $supplierId, int $userId, array $orderIds): array
    {
        if ($orderIds === []) return [];
        $marks = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT purchase_order_id, COUNT(*) AS open_count FROM purchase_procurement_tasks
              WHERE supplier_id = ? AND assigned_to = ? AND status = 'open' AND purchase_order_id IN ($marks)
              GROUP BY purchase_order_id"
        );
        $stmt->execute([$supplierId, $userId, ...$orderIds]);
        return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'open_count', 'purchase_order_id'));
    }

    public function buyers(int $supplierId): array
    {
        return $this->loadBuyers($supplierId, null);
    }

    public function assign(int $supplierId, int $invoiceId, int $itemId, string $issue, ?int $buyerId, ?string $note, int $actor): int
    {
        return $this->transaction(function () use ($supplierId, $invoiceId, $itemId, $issue, $buyerId, $note, $actor): int {
            if ($this->approval->policy($supplierId, true) === null) {
                throw new StockException('procurement_review_disabled', 'Předběžná kontrola nákupu není zapnutá.', 409);
            }
            $pdo = $this->db->pdo();
            $lock = $pdo->prepare('SELECT id FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
            $lock->execute([$supplierId, $invoiceId]);
            if ($lock->fetchColumn() === false) throw new StockException('not_found', 'Přijatý doklad nebyl nalezen.', 404);
            $lines = array_column($this->review->preview($supplierId, $invoiceId, null)['lines'], null, 'invoice_item_id');
            $item = $lines[$itemId] ?? null;
            $comparison = $item['comparison'] ?? null;
            if ($comparison === null || !in_array($issue, $comparison['issues'], true)) {
                throw new StockException('procurement_issue_changed', 'Tato odchylka už není u řádku dostupná.', 409);
            }
            $assigned = $buyerId ?? (int) $comparison['buyer_user_id'];
            if ($assigned < 1 || $this->loadBuyers($supplierId, $assigned) === []) {
                throw new StockException('procurement_buyer_missing', 'Vyberte aktivního nákupčího s přístupem do skladu této firmy.', 422);
            }
            $existing = $pdo->prepare("SELECT id, assigned_to FROM purchase_procurement_tasks
                                         WHERE supplier_id = ? AND purchase_invoice_item_id = ? AND issue_code = ? AND open_slot = 1 FOR UPDATE");
            $existing->execute([$supplierId, $itemId, $issue]);
            $previous = $existing->fetch(PDO::FETCH_ASSOC);
            if ($previous !== false) {
                if ((int) $previous['assigned_to'] === $assigned) return (int) $previous['id'];
                throw new StockException('procurement_task_pending', 'Tuto odchylku už řeší jiný nákupčí.', 409);
            }
            $facts = ['description' => $item['description'], 'unit' => $item['unit']] + array_intersect_key($comparison, array_flip([
                'ordered', 'received', 'previously_billed', 'current_billed', 'order_variance', 'delivery_variance', 'order_price', 'invoice_price', 'currency',
            ]));
            $stmt = $pdo->prepare('INSERT INTO purchase_procurement_tasks
                (supplier_id, purchase_order_id, purchase_invoice_id, purchase_invoice_item_id, purchase_order_line_id,
                 issue_code, assigned_to, requested_by, request_note, facts)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$supplierId, $comparison['order_id'], $invoiceId, $itemId, $item['order_line_id'],
                $issue, $assigned, $actor, $note, json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $id = (int) $pdo->lastInsertId();
            $this->logger->log('purchase_invoice.procurement_assigned', $actor, 'purchase_invoice', $invoiceId,
                ['task_id' => $id, 'assigned_to' => $assigned, 'invoice_item_id' => $itemId, 'issue_code' => $issue], supplierId: $supplierId);
            return $id;
        });
    }

    public function resolve(int $supplierId, int $orderId, int $taskId, int $actor, string $outcome, string $note): void
    {
        $this->transaction(function () use ($supplierId, $orderId, $taskId, $actor, $outcome, $note): void {
            if ($this->approval->policy($supplierId, true) === null) {
                throw new StockException('procurement_review_disabled', 'Předběžná kontrola nákupu není zapnutá.', 409);
            }
            $pdo = $this->db->pdo();
            $stmt = $pdo->prepare('SELECT purchase_invoice_id, status FROM purchase_procurement_tasks
                                    WHERE supplier_id = ? AND purchase_order_id = ? AND id = ? AND assigned_to = ? FOR UPDATE');
            $stmt->execute([$supplierId, $orderId, $taskId, $actor]);
            $task = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($task === false) throw new StockException('not_found', 'Předaná odchylka nebyla nalezena.', 404);
            if ($task['status'] === $outcome) return;
            if ($task['status'] !== 'open') throw new StockException('procurement_task_changed', 'Odchylka už byla vyřízena.', 409);
            $stmt = $pdo->prepare('UPDATE purchase_procurement_tasks SET status = ?, resolution_note = ?, resolved_by = ?, resolved_at = NOW()
                                    WHERE supplier_id = ? AND purchase_order_id = ? AND id = ? AND assigned_to = ?');
            $stmt->execute([$outcome, $note, $actor, $supplierId, $orderId, $taskId, $actor]);
            $this->logger->log('purchase_invoice.procurement_' . $outcome, $actor, 'purchase_invoice', (int) $task['purchase_invoice_id'],
                ['task_id' => $taskId], supplierId: $supplierId);
        });
    }

    private function loadBuyers(int $supplierId, ?int $userId): array
    {
        $filter = $userId === null ? '' : ' AND u.id = ?';
        $stmt = $this->db->pdo()->prepare(
            "SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name
               FROM user_suppliers us JOIN users u ON u.id = us.user_id AND u.is_active = 1
               JOIN roles base ON base.id = u.role_id AND base.role_type = 'staff' AND base.is_active = 1
               JOIN roles r ON r.id = COALESCE(us.role_id, u.role_id) AND r.role_type = 'staff' AND r.is_active = 1
               JOIN role_permissions p ON p.role_id = r.id AND p.permission_key = 'stock' AND p.access_level >= 1
              WHERE us.supplier_id = ?$filter
              UNION ALL
             SELECT u.id, COALESCE(NULLIF(u.name, ''), u.email) AS name
               FROM roles r JOIN users u ON u.role_id = r.id AND u.is_active = 1
              WHERE r.system_key = 'superadmin' AND r.role_type = 'superadmin' AND r.is_active = 1$filter
              ORDER BY name, id LIMIT 150"
        );
        $stmt->execute($userId === null ? [$supplierId] : [$supplierId, $userId, $userId]);
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => $row['name']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function load(string $filter, array $parameters): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT t.id, t.purchase_order_id, t.purchase_invoice_id, t.purchase_invoice_item_id,
                    t.purchase_order_line_id, t.issue_code, t.assigned_to, t.requested_at, t.request_note,
                    t.status, t.resolution_note, t.resolved_at, t.facts, buyer.name AS buyer_name, requester.name AS requester_name
               FROM purchase_procurement_tasks t LEFT JOIN users buyer ON buyer.id = t.assigned_to
               LEFT JOIN users requester ON requester.id = t.requested_by
              WHERE t.supplier_id = ? AND $filter
              ORDER BY (t.status = 'open') DESC, t.id DESC LIMIT 100");
        $stmt->execute($parameters);
        return array_map(static function (array $row): array {
            $row['facts'] = json_decode((string) $row['facts'], true, flags: JSON_THROW_ON_ERROR);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function transaction(callable $run): mixed
    {
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $result = $run();
            if ($own) $pdo->commit();
            return $result;
        } finally {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
        }
    }
}
