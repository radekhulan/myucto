<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Invoice\UnitPricePrecision;
use PDO;
use PDOException;

final class GastroOrders
{
    private const MAX_ITEMS = 200;
    private const COURSES = ['starter', 'soup', 'main', 'dessert', 'drinks'];
    private const MODIFIERS = ['no_onion', 'no_sauce', 'sauce_on_side', 'no_side', 'no_ice'];
    private const MAX_TABLES = 200;

    public function __construct(private readonly Connection $db) {}

    public function tables(int $supplierId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT t.id, t.zone, t.label, o.id AS order_id, o.status AS order_status,
                    o.version AS order_version, JSON_LENGTH(o.items_json) AS item_count,
                    (SELECT COUNT(*) FROM pos_guest_orders g
                      WHERE g.supplier_id = t.supplier_id AND g.table_id = t.id AND g.status = \'pending\') AS guest_pending_count
               FROM pos_gastro_tables t
               LEFT JOIN pos_gastro_orders o ON o.supplier_id = t.supplier_id AND o.active_table_id = t.id
              WHERE t.supplier_id = ?
              ORDER BY t.zone, t.label, t.id'
        );
        $statement->execute([$supplierId]);

        return array_map(static fn (array $table): array => [
            'id' => (int) $table['id'],
            'zone' => $table['zone'],
            'label' => $table['label'],
            'order_id' => $table['order_id'] === null ? null : (int) $table['order_id'],
            'order_status' => $table['order_status'],
            'order_version' => $table['order_version'] === null ? null : (int) $table['order_version'],
            'item_count' => (int) $table['item_count'],
            'guest_pending_count' => (int) $table['guest_pending_count'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createTable(int $supplierId, array $input): array
    {
        $zone = self::text($input['zone'] ?? null, 'zone', 60);
        $label = self::text($input['label'] ?? null, 'label', 60);

        return $this->transaction(function (PDO $pdo) use ($supplierId, $zone, $label): array {
            $lock = $pdo->prepare('SELECT id FROM supplier WHERE id = ? FOR UPDATE');
            $lock->execute([$supplierId]);
            if ($lock->fetchColumn() === false) {
                throw self::missing();
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM pos_gastro_tables WHERE supplier_id = ?');
            $count->execute([$supplierId]);
            if ((int) $count->fetchColumn() >= self::MAX_TABLES) {
                throw QuickReceiptException::validation('Byl dosažen limit stolů.', 'label');
            }
            try {
                $insert = $pdo->prepare('INSERT INTO pos_gastro_tables (supplier_id, zone, label) VALUES (?, ?, ?)');
                $insert->execute([$supplierId, $zone, $label]);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                throw new QuickReceiptException('gastro_table_duplicate', 'V zóně už je stůl se stejným názvem.', 409);
            }
            return [
                'id' => (int) $pdo->lastInsertId(), 'zone' => $zone, 'label' => $label,
                'order_id' => null, 'order_status' => null, 'order_version' => null, 'item_count' => 0,
                'guest_pending_count' => 0,
            ];
        });
    }

    public function open(int $supplierId, int $actorId, int $tableId): array
    {
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $tableId): array {
            $this->lockTables($pdo, $supplierId, [$tableId]);
            $current = $pdo->prepare(
                'SELECT * FROM pos_gastro_orders WHERE supplier_id = ? AND active_table_id = ? FOR UPDATE'
            );
            $current->execute([$supplierId, $tableId]);
            $order = $current->fetch(PDO::FETCH_ASSOC);
            if ($order !== false) {
                return self::present($order);
            }
            return $this->insertOrder($pdo, $supplierId, $actorId, $tableId, [], 'here');
        });
    }

    public function detail(int $supplierId, int $orderId): array
    {
        return self::present($this->findOrder($this->db->pdo(), $supplierId, $orderId));
    }

    public function append(int $supplierId, int $actorId, int $orderId, array $input): array
    {
        $version = self::positiveInt($input['version'] ?? null, 'version');
        $items = self::items($input['items'] ?? null);
        $ids = array_column($items, 'id');
        $stockIds = array_values(array_unique(array_filter(array_column($items, 'stock_item_id'))));

        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $items, $ids, $stockIds): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId, true);
            $current = self::decode($order['items_json']);
            $existing = array_column($current, null, 'id');
            $replayed = array_intersect_key($existing, array_flip($ids));
            if ($replayed !== [] && count($replayed) === count($items) && $this->sameItems($replayed, $items)) {
                return self::present($order);
            }
            self::assertVersion($order, $version);
            self::requireStatus($order, 'open');
            if ($replayed !== []) {
                throw new QuickReceiptException('gastro_items_conflict', 'Některé z těchto položek už na účtu existují.', 409);
            }
            if (count($current) + count($items) > self::MAX_ITEMS) {
                throw QuickReceiptException::validation('Účet má příliš mnoho položek.', 'items');
            }
            $paid = $pdo->prepare(
                "SELECT 1 FROM pos_gastro_order_settlements WHERE supplier_id = ? AND order_id = ? AND completed_at IS NOT NULL
                  AND JSON_OVERLAPS(JSON_EXTRACT(items_json, '$[*].id'), ?) LIMIT 1"
            );
            $paid->execute([$supplierId, $orderId, self::encode($ids)]);
            if ($paid->fetchColumn() !== false) {
                throw new QuickReceiptException('gastro_items_paid', 'Některé z těchto položek už byly na tomto účtu zaplaceny.', 409);
            }
            $this->verifyStock($pdo, $supplierId, $stockIds);
            return $this->write($pdo, $order, $actorId, 'appended', array_merge($current, $items), context: ['item_ids' => $ids]);
        });
    }

    public function edit(int $supplierId, int $actorId, int $orderId, array $input): array
    {
        $version = self::positiveInt($input['version'] ?? null, 'version');
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $input): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId, true);
            self::assertVersion($order, $version);
            self::requireStatus($order, 'open');
            $items = self::decode($order['items_json']);
            $mode = $order['order_mode'];
            $context = [];
            if (array_key_exists('order_mode', $input)) {
                $mode = $input['order_mode'];
                if (!in_array($mode, ['here', 'takeaway'], true)) {
                    throw QuickReceiptException::validation('Zvolte konzumaci zde nebo s sebou.', 'order_mode');
                }
            } else {
                $itemId = self::itemId($input['item_id'] ?? null);
                $context = ['item_id' => $itemId];
                $lineById = array_column($items, null, 'id');
                $item = $lineById[$itemId] ?? throw self::missing();
                $quantity = self::quantity($input['quantity'] ?? null, allowZero: true);
                $note = self::text($input['kitchen_note'] ?? '', 'kitchen_note', 240, optional: true);
                $previousInstructions = self::kitchenInstructions($item);
                $instructions = self::kitchenInstructions($input + $previousInstructions);
                if (self::milli($quantity) < self::milli($item['sent_quantity'])
                    || ($item['sent_quantity'] !== '0.000' && ($note !== $item['kitchen_note'] || $instructions !== $previousInstructions))) {
                    throw new QuickReceiptException('gastro_item_already_sent', 'Množství už odeslané do kuchyně nelze snížit a kuchyňské pokyny už nelze přepsat.', 409);
                }
                if ($quantity === '0.000') {
                    unset($lineById[$itemId]);
                } else {
                    unset($item['course'], $item['modifiers']);
                    $item['quantity'] = $quantity;
                    $item['kitchen_note'] = $note;
                    $lineById[$itemId] = $item + $instructions;
                }
                $items = array_values($lineById);
            }
            if ($items === self::decode($order['items_json']) && $mode === $order['order_mode']) {
                return self::present($order);
            }
            return $this->write($pdo, $order, $actorId, 'edited', $items, mode: $mode, context: $context);
        });
    }

    public function transition(int $supplierId, int $actorId, int $orderId, int $version, string $next): array
    {
        if (!in_array($next, ['ready', 'open', 'cancelled'], true)) {
            throw new \InvalidArgumentException('Unsupported service transition.');
        }
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $next): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId, true);
            self::assertVersion($order, $version);
            self::requireStatus($order, $next === 'open' ? 'ready' : 'open');
            if ($next === 'open') {
                $reservation = $pdo->prepare(
                    'SELECT order_id FROM pos_gastro_order_settlements WHERE supplier_id = ? AND active_order_id = ?'
                );
                $reservation->execute([$supplierId, $orderId]);
                if ($reservation->fetchColumn() !== false) {
                    throw new QuickReceiptException('gastro_payment_locked', 'Účet už je rezervovaný k placení.', 409);
                }
            }
            $items = self::decode($order['items_json']);
            if ($next === 'ready' && $items === []) {
                throw QuickReceiptException::validation('Prázdný účet nelze připravit k placení.', 'items');
            }
            if ($next === 'cancelled' && $items !== []) {
                throw QuickReceiptException::validation('Před uvolněním stolu odeberte položky z účtu.', 'items');
            }
            return $this->write($pdo, $order, $actorId, $next === 'open' ? 'reopened' : $next, $items, status: $next);
        });
    }

    public function sendToKitchen(int $supplierId, int $actorId, int $orderId, int $version, mixed $scope = null): array
    {
        $course = $scope === 'unassigned' ? null : self::course($scope);
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $scope, $course): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId, true);
            self::assertVersion($order, $version);
            self::requireStatus($order, 'open');
            $items = self::decode($order['items_json']);
            $sent = [];
            foreach ($items as $index => $item) {
                $delta = self::milli($item['quantity']) - self::milli($item['sent_quantity']);
                if ($delta === 0 || ($scope !== null && ($item['course'] ?? null) !== $course)) {
                    continue;
                }
                $sent[] = [
                    'description' => $item['description'],
                    'unit' => $item['unit'],
                    'quantity' => self::quantityFromMilli($delta),
                    'note' => $item['kitchen_note'],
                ] + self::kitchenInstructions($item);
                $items[$index]['sent_quantity'] = $item['quantity'];
            }
            if ($sent === []) {
                throw QuickReceiptException::validation(
                    $scope === null ? 'Na účtu nejsou položky k odeslání.' : 'Ve vybraném chodu nejsou položky k odeslání.', 'items',
                );
            }
            $next = $this->write($pdo, $order, $actorId, 'sent', $items, context: $scope === null ? [] : ['course' => $scope]);
            $insert = $pdo->prepare(
                'INSERT INTO pos_gastro_kitchen_tickets (supplier_id, order_id, order_version, order_mode, items_json, sent_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$supplierId, $orderId, $next['version'], $order['order_mode'], self::encode($sent), $actorId]);

            return $next;
        });
    }

    public function kitchen(int $supplierId): array
    {
        $select = $this->db->pdo()->prepare(
            "SELECT k.id, k.order_id, k.order_mode, k.items_json, k.sent_at, t.zone, t.label
               FROM pos_gastro_kitchen_tickets k
               JOIN pos_gastro_orders o ON (o.supplier_id = k.supplier_id AND o.id = k.order_id)
               JOIN pos_gastro_tables t ON (t.supplier_id = o.supplier_id AND t.id = o.table_id)
              WHERE k.supplier_id = ? AND k.status = 'queued'
              ORDER BY k.id LIMIT 100"
        );
        $select->execute([$supplierId]);
        return array_map(static fn (array $ticket): array => [
            'id' => (int) $ticket['id'],
            'order_id' => (int) $ticket['order_id'],
            'order_mode' => $ticket['order_mode'],
            'zone' => $ticket['zone'], 'label' => $ticket['label'], 'sent_at' => $ticket['sent_at'],
            'items' => self::decode($ticket['items_json']),
        ], $select->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array{waiting:list<int>,ready:list<int>} */
    public function pickupBoard(int $supplierId): array
    {
        $statement = $this->db->pdo()->prepare(
            "SELECT id, 'waiting' AS queue FROM (
                SELECT id
                  FROM pos_gastro_kitchen_tickets
                 WHERE supplier_id = ? AND status = 'queued'
                 ORDER BY id LIMIT 100
            ) waiting
            UNION ALL
            SELECT id, 'ready' AS queue FROM (
                SELECT id, ready_at
                  FROM pos_gastro_kitchen_tickets
                 WHERE supplier_id = ? AND status = 'ready'
                   AND ready_at >= CURRENT_TIMESTAMP - INTERVAL 15 MINUTE
                 ORDER BY ready_at DESC, id DESC LIMIT 100
            ) ready
            ORDER BY queue, id"
        );
        $statement->execute([$supplierId, $supplierId]);
        $result = ['waiting' => [], 'ready' => []];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['queue']][] = (int) $row['id'];
        }
        return $result;
    }

    public function kitchenReady(int $supplierId, int $actorId, int $ticketId): array
    {
        $pdo = $this->db->pdo();
        $update = $pdo->prepare(
            "UPDATE pos_gastro_kitchen_tickets SET status = 'ready', ready_at = NOW(), ready_by = ?
              WHERE supplier_id = ? AND id = ? AND status = 'queued'"
        );
        $update->execute([$actorId, $supplierId, $ticketId]);
        if ($update->rowCount() === 0) {
            $check = $pdo->prepare('SELECT id FROM pos_gastro_kitchen_tickets WHERE supplier_id = ? AND id = ?');
            $check->execute([$supplierId, $ticketId]);
            if ($check->fetchColumn() === false) {
                throw self::missing();
            }
        }
        return ['id' => $ticketId, 'status' => 'ready'];
    }

    public function move(int $supplierId, int $actorId, int $orderId, int $version, int $targetTableId): array
    {
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $targetTableId): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId, true);
            self::assertVersion($order, $version);
            self::requireStatus($order, 'open');
            $origin = (int) $order['table_id'];
            if ($origin === $targetTableId) {
                return self::present($order);
            }
            $this->lockTables($pdo, $supplierId, [$origin, $targetTableId]);
            $this->requireEmptyTable($pdo, $supplierId, $targetTableId);
            return $this->write($pdo, $order, $actorId, 'moved', self::decode($order['items_json']), tableId: $targetTableId,
                context: ['from_table_id' => $origin, 'to_table_id' => $targetTableId]);
        });
    }

    public function merge(int $supplierId, int $actorId, int $orderId, int $version, int $targetId, int $targetVersion): array
    {
        if ($orderId === $targetId) {
            throw QuickReceiptException::validation('Zvolte jiný účet ke sloučení.', 'target_order_id');
        }
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $targetId, $targetVersion): array {
            $ids = [$orderId, $targetId];
            sort($ids, SORT_NUMERIC);
            $orders = [];
            foreach ($ids as $id) {
                $orders[$id] = $this->findOrder($pdo, $supplierId, $id, true);
            }
            $source = $orders[$orderId];
            $target = $orders[$targetId];
            self::assertVersion($source, $version);
            self::assertVersion($target, $targetVersion);
            self::requireStatus($source, 'open');
            self::requireStatus($target, 'open');
            $sourceItems = self::decode($source['items_json']);
            $targetItems = self::decode($target['items_json']);
            self::requireUnsent($sourceItems);
            if ($source['order_mode'] !== $target['order_mode']) {
                throw QuickReceiptException::validation('Sloučit lze jen účty se stejným způsobem konzumace.', 'target_order_id');
            }
            $items = array_merge($targetItems, $sourceItems);
            if (count($items) > self::MAX_ITEMS || count(array_unique(array_column($items, 'id'))) !== count($items)) {
                throw new QuickReceiptException('gastro_items_conflict', 'Položky účtů nelze beze ztrát sloučit.', 409);
            }
            $this->write($pdo, $source, $actorId, 'merged', $sourceItems, status: 'merged', context: ['target_order_id' => $targetId]);
            return $this->write($pdo, $target, $actorId, 'merged', $items, context: ['source_order_id' => $orderId]);
        });
    }

    public function split(int $supplierId, int $actorId, int $orderId, int $version, int $targetTableId, array $selectedIds): array
    {
        if ($selectedIds === [] || count($selectedIds) > self::MAX_ITEMS || !array_is_list($selectedIds)) {
            throw QuickReceiptException::validation('Vyberte položky k přesunu.', 'item_ids');
        }
        $itemIds = array_values(array_unique(array_map(self::itemId(...), $selectedIds)));
        return $this->transaction(function (PDO $pdo) use ($supplierId, $actorId, $orderId, $version, $targetTableId, $itemIds): array {
            $source = $this->findOrder($pdo, $supplierId, $orderId, true);
            self::assertVersion($source, $version);
            self::requireStatus($source, 'open');
            $origin = (int) $source['table_id'];
            if ($origin === $targetTableId) {
                throw QuickReceiptException::validation('Zvolte jiný volný stůl.', 'target_table_id');
            }
            $items = array_column(self::decode($source['items_json']), null, 'id');
            $selected = array_intersect_key($items, array_flip($itemIds));
            if (count($selected) !== count($itemIds) || count($selected) === count($items)) {
                throw QuickReceiptException::validation('Vyberte část existujících položek účtu.', 'item_ids');
            }
            self::requireUnsent(array_values($selected));
            $this->lockTables($pdo, $supplierId, [$origin, $targetTableId]);
            $this->requireEmptyTable($pdo, $supplierId, $targetTableId);
            $target = $this->insertOrder($pdo, $supplierId, $actorId, $targetTableId, array_values($selected), $source['order_mode'],
                ['source_order_id' => $orderId, 'item_ids' => $itemIds]);
            return [
                'source' => $this->write($pdo, $source, $actorId, 'split', array_values(array_diff_key($items, $selected)),
                    context: ['target_order_id' => $target['id'], 'item_ids' => $itemIds]),
                'target' => $target,
            ];
        });
    }

    public function paymentItems(array $items, mixed $selection): array
    {
        if ($selection === null) {
            return $items;
        }
        if (!is_array($selection) || !array_is_list($selection) || !$selection || count($selection) >= count($items)) {
            throw QuickReceiptException::validation('Vyberte část existujících položek účtu.', 'item_ids');
        }
        $ids = array_map(self::itemId(...), $selection);
        $selected = array_intersect_key(array_column($items, null, 'id'), array_flip($ids));
        if (count($selected) !== count($ids)) {
            throw QuickReceiptException::validation('Vyberte část existujících položek účtu.', 'item_ids');
        }
        return array_values($selected);
    }

    public function applyReceiptSettlement(PDO $pdo, array $order, int $actorId, int $receiptId, int $invoiceId, array $itemIds): void
    {
        $items = self::decode($order['items_json']);
        $remaining = array_values(array_diff_key(array_column($items, null, 'id'), array_flip($itemIds)));
        if (count($items) !== count($remaining) + count($itemIds)) {
            throw new \LogicException('The settled items no longer match the gastro order.');
        }
        $context = ['receipt_id' => $receiptId, 'invoice_id' => $invoiceId, 'item_ids' => $itemIds];
        if ($remaining) {
            $this->write($pdo, $order, $actorId, 'part_paid', $remaining, context: $context);
        } else {
            $this->write($pdo, $order, $actorId, 'paid', $items, status: 'paid', context: $context);
        }
    }

    private function insertOrder(PDO $pdo, int $supplierId, int $actorId, int $tableId, array $items, string $mode, array $context = []): array
    {
        $insert = $pdo->prepare(
            'INSERT INTO pos_gastro_orders (supplier_id, table_id, items_json, order_mode, created_by)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$supplierId, $tableId, self::encode($items), $mode, $actorId]);
        $order = $this->findOrder($pdo, $supplierId, (int) $pdo->lastInsertId(), true);
        $this->event($pdo, $order, $actorId, 'opened', $context);
        return self::present($order);
    }

    private function write(PDO $pdo, array $order, int $actorId, string $event, array $items,
        ?string $status = null, ?int $tableId = null, ?string $mode = null, array $context = []): array
    {
        $update = $pdo->prepare(
            'UPDATE pos_gastro_orders SET items_json = ?, status = ?, table_id = ?, order_mode = ?, version = version + 1
              WHERE supplier_id = ? AND id = ? AND version = ?'
        );
        $update->execute([self::encode($items), $status ?? $order['status'], $tableId ?? $order['table_id'],
            $mode ?? $order['order_mode'], $order['supplier_id'], $order['id'], $order['version']]);
        $changed = $this->findOrder($pdo, (int) $order['supplier_id'], (int) $order['id'], true);
        $this->event($pdo, $changed, $actorId, $event, $context);
        return self::present($changed);
    }

    private function event(PDO $pdo, array $order, int $actorId, string $event, array $context): void
    {
        $insert = $pdo->prepare(
            'INSERT INTO pos_gastro_order_events (supplier_id, order_id, order_version, event_type, user_id, context_json)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([$order['supplier_id'], $order['id'], $order['version'], $event, $actorId, self::encode($context)]);
    }

    private function findOrder(PDO $pdo, int $supplierId, int $orderId, bool $lock = false): array
    {
        $query = $pdo->prepare('SELECT * FROM pos_gastro_orders WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$supplierId, $orderId]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: throw self::missing();
    }

    private function lockTables(PDO $pdo, int $supplierId, array $ids): void
    {
        sort($ids, SORT_NUMERIC);
        $markers = implode(', ', array_fill(0, count($ids), '?'));
        $query = $pdo->prepare("SELECT id FROM pos_gastro_tables WHERE supplier_id = ? AND id IN ($markers) ORDER BY id FOR UPDATE");
        $query->execute([$supplierId, ...$ids]);
        if (count($query->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
            throw self::missing();
        }
    }

    private function requireEmptyTable(PDO $pdo, int $supplierId, int $tableId): void
    {
        $query = $pdo->prepare('SELECT id FROM pos_gastro_orders WHERE supplier_id = ? AND active_table_id = ?');
        $query->execute([$supplierId, $tableId]);
        if ($query->fetchColumn() !== false) {
            throw new QuickReceiptException('gastro_table_occupied', 'Na cílovém stole je otevřený účet.', 409);
        }
    }

    private function verifyStock(PDO $pdo, int $supplierId, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $markers = implode(', ', array_fill(0, count($ids), '?'));
        $stock = $pdo->prepare("SELECT COUNT(*) FROM stock_items WHERE supplier_id = ? AND id IN ($markers)");
        $stock->execute([$supplierId, ...$ids]);
        if ((int) $stock->fetchColumn() !== count($ids)) {
            throw QuickReceiptException::validation('Některá skladová karta není v této firmě dostupná.', 'stock_item_id');
        }
    }

    private function transaction(callable $work): array
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $work($pdo);
        }
        $pdo->beginTransaction();
        try {
            $result = $work($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function sameItems(array $existing, array $incoming): bool
    {
        foreach ($incoming as $item) {
            $stored = $existing[$item['id']];
            $stored['sent_quantity'] = '0.000';
            if ($stored !== $item) {
                return false;
            }
        }
        return true;
    }

    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'table_id' => (int) $row['table_id'],
            'version' => (int) $row['version'], 'status' => $row['status'], 'order_mode' => $row['order_mode'],
            'items' => self::decode($row['items_json']), 'updated_at' => $row['updated_at'],
        ];
    }

    private static function missing(): QuickReceiptException
    {
        return new QuickReceiptException('not_found', 'Stůl, účet nebo bon nebyl nalezen.', 404);
    }

    private static function assertVersion(array $order, int $version): void
    {
        if ((int) $order['version'] !== $version) {
            throw new QuickReceiptException('gastro_version_conflict', 'Účet byl mezitím změněn. Načtěte jeho aktuální stav.',
                409, ['order_id' => (int) $order['id'], 'version' => (int) $order['version']]);
        }
    }

    private static function requireStatus(array $order, string $status): void
    {
        if ($order['status'] !== $status) {
            throw new QuickReceiptException('gastro_order_status', 'V aktuálním stavu účtu tento krok nelze provést.', 409);
        }
    }

    private static function requireUnsent(array $items): void
    {
        foreach ($items as $item) {
            if ($item['sent_quantity'] !== '0.000') {
                throw new QuickReceiptException('gastro_item_already_sent', 'Přenést mezi účty lze jen položky, které ještě nejsou v kuchyni.', 409);
            }
        }
    }

    private static function items(mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_ITEMS || !array_is_list($raw)) {
            throw QuickReceiptException::validation('Přidejte alespoň jednu položku.', 'items');
        }
        $items = [];
        foreach ($raw as $line) {
            if (!is_array($line)) {
                throw QuickReceiptException::validation('Neplatný řádek objednávky.', 'items');
            }
            $id = self::itemId($line['id'] ?? null);
            if (isset($items[$id])) {
                throw QuickReceiptException::validation('Duplicitní identifikátor položky.', 'items');
            }
            $rate = self::decimal($line['vat_rate'] ?? null, 'vat_rate', 2, 2);
            if ((float) $rate >= 100) {
                throw QuickReceiptException::validation('Neplatná sazba DPH.', 'vat_rate');
            }
            $items[$id] = [
                'id' => $id,
                'description' => self::text($line['description'] ?? null, 'description', 500),
                'unit' => self::text($line['unit'] ?? '', 'unit', 20, optional: true),
                'quantity' => self::quantity($line['quantity'] ?? null),
                'unit_price' => UnitPricePrecision::toDecimalString(self::decimal(
                    $line['unit_price'] ?? null, 'unit_price', 8, UnitPricePrecision::DECIMALS,
                )),
                'vat_rate' => $rate,
                'stock_item_id' => isset($line['stock_item_id']) ? self::positiveInt($line['stock_item_id'], 'stock_item_id') : null,
                'kitchen_note' => self::text($line['kitchen_note'] ?? '', 'kitchen_note', 240, optional: true),
                'sent_quantity' => '0.000',
            ] + self::kitchenInstructions($line);
        }
        return array_values($items);
    }

    private static function kitchenInstructions(array $line): array
    {
        $course = self::course($line['course'] ?? null);
        $modifiers = $line['modifiers'] ?? [];
        if (!is_array($modifiers) || !array_is_list($modifiers) || count($modifiers) > count(self::MODIFIERS)) {
            throw QuickReceiptException::validation('Vyberte platné rychlé pokyny pro kuchyň.', 'modifiers');
        }
        foreach ($modifiers as $modifier) {
            if (!in_array($modifier, self::MODIFIERS, true)) {
                throw QuickReceiptException::validation('Vyberte platný rychlý pokyn pro kuchyň.', 'modifiers');
            }
        }
        if (in_array('no_sauce', $modifiers, true) && in_array('sauce_on_side', $modifiers, true)) {
            throw QuickReceiptException::validation('Vyberte, zda má být položka bez omáčky, nebo s omáčkou zvlášť.', 'modifiers');
        }
        $instructions = $course !== null ? ['course' => $course] : [];
        if ($modifiers !== []) {
            $instructions['modifiers'] = array_values(array_intersect(self::MODIFIERS, $modifiers));
        }
        return $instructions;
    }

    private static function course(mixed $value): ?string
    {
        if ($value !== null && !in_array($value, self::COURSES, true)) {
            throw QuickReceiptException::validation('Vyberte platný chod.', 'course');
        }
        return $value;
    }

    public static function positiveInt(mixed $raw, string $field): int
    {
        $value = is_scalar($raw) && !is_bool($raw)
            ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($value === false) {
            throw QuickReceiptException::validation('Neplatná hodnota identifikátoru nebo verze.', $field);
        }
        return $value;
    }

    private static function itemId(mixed $raw): string
    {
        if (!is_string($raw) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $raw)) {
            throw QuickReceiptException::validation('Neplatný identifikátor položky.', 'item_id');
        }
        return $raw;
    }

    private static function text(mixed $value, string $field, int $maxLength, bool $optional = false): string
    {
        $text = is_string($value) ? trim($value) : null;
        if ($text === null || (!$optional && $text === '') || mb_strlen($text) > $maxLength) {
            throw QuickReceiptException::validation('Text chybí nebo je příliš dlouhý.', $field);
        }
        return $text;
    }

    private static function quantity(mixed $raw, bool $allowZero = false): string
    {
        $value = self::decimal($raw, 'quantity', 7, 3);
        if ((!$allowZero && $value === '0.000') || self::milli($value) > 1_000_000_000) {
            throw QuickReceiptException::validation('Množství položky je mimo rozsah.', 'quantity');
        }
        return $value;
    }

    private static function decimal(mixed $raw, string $field, int $digits, int $places): string
    {
        $value = is_string($raw) || is_int($raw) || is_float($raw) ? (string) $raw : '';
        if (!preg_match('/^(\d{1,' . $digits . '})(?:\.(\d{1,' . $places . '}))?$/D', $value, $match)) {
            throw QuickReceiptException::validation('Neplatná desetinná hodnota.', $field);
        }
        return (int) $match[1] . '.' . str_pad($match[2] ?? '', $places, '0');
    }

    private static function milli(string $quantity): int
    {
        [$integer, $fraction] = explode('.', $quantity, 2);
        return (int) $integer * 1000 + (int) $fraction;
    }

    private static function quantityFromMilli(int $quantity): string
    {
        return sprintf('%d.%03d', intdiv($quantity, 1000), $quantity % 1000);
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
