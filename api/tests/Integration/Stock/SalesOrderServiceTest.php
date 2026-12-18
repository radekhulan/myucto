<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Service\Stock\FulfillmentService;
use MyInvoice\Service\Stock\SalesOrderException;
use MyInvoice\Service\Stock\SalesOrderExpiryJobService;
use MyInvoice\Service\Stock\SalesOrderFulfillmentSourceProvider;
use MyInvoice\Service\Stock\SalesOrderInvoiceService;
use MyInvoice\Service\Stock\SalesOrderService;
use MyInvoice\Service\Stock\StockCommitmentService;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoService;
use MyInvoice\Service\Stock\StockSalesReportService;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class SalesOrderServiceTest extends StockTestCase
{
    private SalesOrderService $orders;
    private FulfillmentService $fulfillment;
    private SalesOrderInvoiceService $orderInvoices;
    private SalesOrderFulfillmentSourceProvider $fulfillmentSource;
    private StockCommitmentService $commitments;
    private SalesOrderExpiryJobService $expiryJobs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orders = $this->container->get(SalesOrderService::class);
        $this->fulfillment = $this->container->get(FulfillmentService::class);
        $this->orderInvoices = $this->container->get(SalesOrderInvoiceService::class);
        $this->fulfillmentSource = $this->container->get(SalesOrderFulfillmentSourceProvider::class);
        $this->commitments = $this->container->get(StockCommitmentService::class);
        $this->expiryJobs = $this->container->get(SalesOrderExpiryJobService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
            foreach ($this->supplierIds as $supplierId) {
                $this->db->pdo()->prepare('DELETE FROM fulfillment_tasks WHERE supplier_id = ?')->execute([$supplierId]);
                $this->db->pdo()->prepare('DELETE FROM sales_orders WHERE supplier_id = ?')->execute([$supplierId]);
            }
        }
        parent::tearDown();
    }

    public function testConfirmationIsIdempotentAndLastAvailableUnitCannotBeOverbooked(): void
    {
        $supplierId = $this->createSupplier();
        $webhooks = $this->container->get(\MyInvoice\Service\Integration\WebhookEndpoints::class);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        $endpoint = $webhooks->create($supplierId, [
            'name' => 'Potvrzení objednávky', 'url' => 'https://receiver.example.test/events',
            'event_types' => ['sales_order.confirmed'],
        ]);
        $pdo->commit();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-LAST');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));

        $first = $this->orders->create($supplierId, $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-1'), $this->userId);
        $second = $this->orders->create($supplierId, $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-2'), $this->userId);

        $confirmed = $this->orders->confirm($supplierId, (int) $first['id'], 'confirm-first');
        $replayed = $this->orders->confirm($supplierId, (int) $first['id'], 'confirm-first');
        self::assertSame('reserved', $confirmed['fulfillment_status']);
        self::assertSame($confirmed['reservations'][0]['id'], $replayed['reservations'][0]['id']);

        try {
            $this->orders->confirm($supplierId, (int) $second['id'], 'confirm-second');
            self::fail('Poslední kus nesmí rezervovat dvě objednávky.');
        } catch (SalesOrderException $e) {
            self::assertSame('insufficient_stock', $e->errorCode);
        }
        self::assertSame(1, (int) $this->db->pdo()->query(
            'SELECT COUNT(*) FROM sales_order_reservations WHERE stock_item_id = ' . $itemId
        )->fetchColumn());
        $events = $webhooks->history($supplierId, $endpoint['id'], PHP_INT_MAX);
        self::assertSame(['sales_order.confirmed'], array_column($events, 'event_type'));
    }

    public function testSalesOrderTaskCanScanEanWithLeadingZeroIncludingLegacyTaskLines(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-SCAN-EAN');
        $ean = '0123456789012';
        $this->db->pdo()->prepare('UPDATE stock_items SET ean = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$ean, $supplierId, $itemId]);
        $this->receiveStock($supplierId, $warehouseId, $itemId, '2.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create(
            $supplierId,
            $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-EAN', '2.000'),
            $this->userId,
        );
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-ean-scan');
        $task = $this->fulfillment->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        $first = $this->fulfillment->scan($supplierId, $task['id'], [
            'client_operation_id' => 'scan-order-ean', 'code' => $ean,
        ], $this->userId, false);
        self::assertSame('1.000', $first['picked_qty']);
        self::assertSame($ean, $task['lines'][0]['component_snapshot']['ean']);

        $this->db->pdo()->prepare("UPDATE fulfillment_task_lines
            SET component_snapshot = JSON_REMOVE(component_snapshot, '$.ean', '$.ean_from_stock_item') WHERE supplier_id = ? AND id = ?")
            ->execute([$supplierId, $task['lines'][0]['id']]);
        $second = $this->fulfillment->scan($supplierId, $task['id'], [
            'client_operation_id' => 'scan-legacy-order-ean', 'code' => $ean,
        ], $this->userId, false);
        self::assertSame('2.000', $second['picked_qty']);
        self::assertSame('packing', $second['status']);
    }

    public function testReplenishingAnOrderAddsEanToNewFulfillmentLines(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $firstItem = $this->item($supplierId, 'SO-AVAILABLE');
        $secondItem = $this->item($supplierId, 'SO-REPLENISHED');
        $ean = '0012345678905';
        $this->db->pdo()->prepare('UPDATE stock_items SET ean = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$ean, $supplierId, $secondItem]);
        $this->receiveStock($supplierId, $warehouseId, $firstItem, '1.000', 20.0, date('Y-m-d'));
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $firstItem, 'TEST-SO-REPLENISHED');
        $payload['allocation_policy'] = 'partial';
        $payload['lines'][] = ['stock_item_id' => $secondItem] + $payload['lines'][0];
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'confirm-first-line');
        $task = $this->fulfillment->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        self::assertSame([$firstItem], array_column($task['lines'], 'stock_item_id'));

        $this->receiveStock($supplierId, $warehouseId, $secondItem, '1.000', 20.0, date('Y-m-d'));
        $this->orders->confirm($supplierId, $order['id'], 'confirm-replenished-line');
        $task = $this->fulfillment->find($supplierId, $task['id']);
        $newLine = array_column($task['lines'], null, 'stock_item_id')[$secondItem];
        self::assertSame($ean, $newLine['component_snapshot']['ean']);
        $scan = $this->fulfillment->scan($supplierId, $task['id'], [
            'client_operation_id' => 'scan-replenished-ean', 'code' => $ean,
        ], $this->userId, false);
        self::assertSame($newLine['id'], $scan['task_line_id']);
    }

    public function testNewEanMatchDoesNotChangeExistingSkuScan(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $code = '0123456789012';
        $eanItem = $this->item($supplierId, 'SO-EAN-COLLISION');
        $skuItem = $this->item($supplierId, $code);
        $this->db->pdo()->prepare('UPDATE stock_items SET ean = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$code, $supplierId, $eanItem]);
        $this->receiveStock($supplierId, $warehouseId, $eanItem, '1.000', 20.0, date('Y-m-d'));
        $this->receiveStock($supplierId, $warehouseId, $skuItem, '1.000', 20.0, date('Y-m-d'));
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $eanItem, 'TEST-SO-CODE-COLLISION');
        $payload['lines'][] = ['stock_item_id' => $skuItem] + $payload['lines'][0];
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'confirm-code-collision');
        $task = $this->fulfillment->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        self::assertSame([$eanItem, $skuItem], array_column($task['lines'], 'stock_item_id'));

        $scan = $this->fulfillment->scan($supplierId, $task['id'], [
            'client_operation_id' => 'scan-known-sku', 'code' => $code,
        ], $this->userId, false);
        self::assertSame($task['lines'][1]['id'], $scan['task_line_id']);

        try {
            $this->fulfillment->scan($supplierId, $task['id'], [
                'client_operation_id' => 'scan-known-sku-again', 'code' => $code,
            ], $this->userId, false);
            self::fail('Opakovaný sken již vychystaného SKU nesmí přidat jinou kartu se stejným EAN.');
        } catch (StockException $e) {
            self::assertSame('fulfillment_scan_unknown', $e->errorCode);
        }
        $reloaded = $this->fulfillment->find($supplierId, $task['id']);
        self::assertSame('0.000', $reloaded['lines'][0]['picked_qty']);
    }

    public function testReservedStockOnlyShipsThroughItsTaskAndPartialShipmentKeepsRemainder(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-EXPEDICE');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '3', 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create($supplierId, $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-EXPEDICE', '3'), $this->userId);
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-shipment');
        $draft = $this->documents->create($supplierId, [
            'doc_type' => 'issue', 'warehouse_id' => $warehouseId, 'doc_date' => date('Y-m-d'), 'description' => 'Samostatný výdej',
            'lines' => [['stock_item_id' => $itemId, 'qty' => '1']],
        ], $this->userId);
        try {
            $this->documents->post($supplierId, (int) $draft['id'], $this->userId);
            self::fail('Samostatný výdej nesmí spotřebovat rezervovanou zásobu.');
        } catch (\MyInvoice\Service\Stock\StockException $e) {
            self::assertSame('insufficient_stock', $e->errorCode);
        }
        $fulfillment = $this->container->get(\MyInvoice\Service\Stock\FulfillmentService::class);
        $task = $fulfillment->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        $fulfillment->scan($supplierId, $task['id'], [
            'client_operation_id' => 'scan-order', 'code' => 'SO-EXPEDICE', 'quantity' => '2',
        ], $this->userId, false);
        $packed = $fulfillment->createShipment($supplierId, $task['id'], [
            'carrier' => 'Test carrier', 'tracking_number' => 'TEST-TRACKING',
            'items' => [['task_line_id' => $task['lines'][0]['id'], 'quantity' => '2']],
        ], $this->userId);
        $shipmentId = (int) $packed['id'];
        $shipped = $fulfillment->dispatch($supplierId, $shipmentId, $this->userId);
        self::assertSame('partially_shipped', $shipped['status']);
        $remaining = $this->orders->detail($supplierId, $order['id']);
        self::assertSame('active', $remaining['reservations'][0]['status']);
        self::assertSame('1.000', $remaining['reservations'][0]['remaining_qty']);
        self::assertSame(1000, $this->commitments->committedForPairs($supplierId, [['warehouse_id' => $warehouseId, 'stock_item_id' => $itemId]])[$warehouseId . ':' . $itemId]);
    }

    public function testPartialShipmentConsumesOnlyShippedQuantityAndCancellationReleasesRemainder(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-PART');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '3.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create(
            $supplierId,
            $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-PART', '3.000'),
            $this->userId,
        );
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-partial');
        $sourceLineId = (string) $order['reservations'][0]['source_line_id'];

        $this->db->pdo()->beginTransaction();
        $this->fulfillmentSource->consumeForShipment($supplierId, (string) $order['order_uuid'], 71001, [[
            'source_line_id' => $sourceLineId,
            'quantity' => '1.000',
        ]]);
        $this->db->pdo()->commit();

        $partiallyShipped = $this->orders->detail($supplierId, (int) $order['id']);
        self::assertSame('partially_fulfilled', $partiallyShipped['fulfillment_status']);
        self::assertSame('1.000', $partiallyShipped['reservations'][0]['qty_consumed']);
        self::assertSame('2.000', $partiallyShipped['reservations'][0]['remaining_qty']);

        $cancelled = $this->orders->cancel($supplierId, (int) $order['id'], 'cancel-remainder');
        self::assertSame('cancelled', $cancelled['commercial_status']);
        self::assertSame('1.000', $cancelled['reservations'][0]['qty_consumed']);
        self::assertSame('2.000', $cancelled['reservations'][0]['qty_released']);
        self::assertSame('0.000', $cancelled['reservations'][0]['remaining_qty']);
    }

    public function testShippingAllPartiallyReservedStockDoesNotCompleteShortOrder(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-SHORT');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-SHORT', '2.000');
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-short');
        self::assertSame('partially_reserved', $order['fulfillment_status']);

        $this->db->pdo()->beginTransaction();
        $this->fulfillmentSource->consumeForShipment($supplierId, (string) $order['order_uuid'], 71002, [[
            'source_line_id' => (string) $order['reservations'][0]['source_line_id'],
            'quantity' => '1.000',
        ]]);
        $this->db->pdo()->commit();

        $afterShipment = $this->orders->detail($supplierId, (int) $order['id']);
        self::assertSame('confirmed', $afterShipment['commercial_status']);
        self::assertSame('partially_fulfilled', $afterShipment['fulfillment_status']);
    }

    public function testPartiallyShippedOrderCanReserveReplenishedRemainderAndReopenItsTask(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-REMAINDER');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '5.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-REMAINDER', '10.000');
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-remainder-first');
        self::assertSame('5.000', $order['reservations'][0]['qty_reserved']);

        $task = $this->fulfillment->createTask(
            $supplierId,
            'sales_order',
            (string) $order['order_uuid'],
            $this->userId,
        );
        $taskId = (int) $task['id'];
        $taskLineId = (int) $task['lines'][0]['id'];
        $this->fulfillment->scan($supplierId, $taskId, [
            'client_operation_id' => 'remainder-scan-first',
            'code' => 'SO-REMAINDER',
            'quantity' => '5.000',
        ], $this->userId, false);
        $firstShipment = $this->fulfillment->createShipment($supplierId, $taskId, [
            'carrier' => 'Test Carrier',
            'tracking_number' => 'REMAINDER-1',
            'items' => [['task_line_id' => $taskLineId, 'quantity' => '5.000']],
        ], $this->userId);
        $afterFirstShipment = $this->fulfillment->dispatch($supplierId, (int) $firstShipment['id'], $this->userId);
        self::assertSame('shipped', $afterFirstShipment['status']);
        self::assertSame(0, $this->level($supplierId, $warehouseId, $itemId)['qtyT']);

        $this->receiveStock($supplierId, $warehouseId, $itemId, '5.000', 21.0, date('Y-m-d'));
        $reallocated = $this->orders->confirm($supplierId, (int) $order['id'], 'reserve-remainder-second');
        self::assertSame('partially_fulfilled', $reallocated['fulfillment_status']);
        self::assertSame('10.000', $reallocated['reservations'][0]['qty_reserved']);
        self::assertSame('5.000', $reallocated['reservations'][0]['qty_consumed']);
        self::assertSame('5.000', $reallocated['reservations'][0]['remaining_qty']);
        self::assertSame($taskId, $reallocated['fulfillment_task_id']);
        $reopened = $this->fulfillment->find($supplierId, $taskId);
        self::assertSame('picking', $reopened['status']);
        self::assertSame('10.000', $reopened['lines'][0]['expected_qty']);
        self::assertSame('5.000', $reopened['lines'][0]['picked_qty']);
        self::assertSame('5.000', $reopened['lines'][0]['shipped_qty']);

        $replayed = $this->orders->confirm($supplierId, (int) $order['id'], 'reserve-remainder-second');
        self::assertSame('10.000', $replayed['reservations'][0]['qty_reserved']);
        self::assertSame('10.000', $this->fulfillment->find($supplierId, $taskId)['lines'][0]['expected_qty']);

        $this->fulfillment->scan($supplierId, $taskId, [
            'client_operation_id' => 'remainder-scan-second',
            'code' => 'SO-REMAINDER',
            'quantity' => '5.000',
        ], $this->userId, false);
        $secondShipment = $this->fulfillment->createShipment($supplierId, $taskId, [
            'carrier' => 'Test Carrier',
            'tracking_number' => 'REMAINDER-2',
            'items' => [['task_line_id' => $taskLineId, 'quantity' => '5.000']],
        ], $this->userId);
        $completedTask = $this->fulfillment->dispatch($supplierId, (int) $secondShipment['id'], $this->userId);
        self::assertSame('shipped', $completedTask['status']);
        self::assertCount(2, $completedTask['shipments']);
        self::assertSame('5.000', $completedTask['shipments'][0]['items'][0]['qty']);
        self::assertSame('5.000', $completedTask['shipments'][1]['items'][0]['qty']);

        $completed = $this->orders->detail($supplierId, (int) $order['id']);
        self::assertSame('completed', $completed['commercial_status']);
        self::assertSame('fulfilled', $completed['fulfillment_status']);
        self::assertSame('10.000', $completed['reservations'][0]['qty_consumed']);
        self::assertSame(0, $this->level($supplierId, $warehouseId, $itemId)['qtyT']);
    }

    public function testReplenishedMissingComponentCanBeAddedToTaskAndShipped(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $availableItemId = $this->item($supplierId, 'SO-COMPONENT-A');
        $missingItemId = $this->item($supplierId, 'SO-COMPONENT-B');
        $this->receiveStock($supplierId, $warehouseId, $availableItemId, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));

        $payload = $this->draft(
            $supplierId,
            $clientId,
            $warehouseId,
            $availableItemId,
            'TEST-SO-REPLENISHED-COMPONENT',
        );
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $line = $order['lines'][0];
        $components = [[
            'stock_item_id' => $availableItemId,
            'warehouse_id' => $warehouseId,
            'quantity' => '1.000',
            'sku' => 'SO-COMPONENT-A',
            'ean' => null,
            'name' => 'Synthetic component A',
            'unit' => 'ks',
        ], [
            'stock_item_id' => $missingItemId,
            'warehouse_id' => $warehouseId,
            'quantity' => '1.000',
            'sku' => 'SO-COMPONENT-B',
            'ean' => null,
            'name' => 'Synthetic component B',
            'unit' => 'ks',
        ]];
        $this->db->pdo()->prepare(
            'UPDATE sales_order_lines SET component_snapshot = ? WHERE supplier_id = ? AND id = ?'
        )->execute([json_encode($components, JSON_THROW_ON_ERROR), $supplierId, $line['id']]);

        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-first-component');
        self::assertSame('partially_reserved', $order['fulfillment_status']);
        self::assertCount(1, $order['reservations']);
        self::assertSame(0, (int) $order['reservations'][0]['component_no']);

        $task = $this->fulfillment->createTask(
            $supplierId,
            'sales_order',
            (string) $order['order_uuid'],
            $this->userId,
        );
        $taskId = (int) $task['id'];
        $firstTaskLineId = (int) $task['lines'][0]['id'];
        $this->fulfillment->scan($supplierId, $taskId, [
            'client_operation_id' => 'scan-first-component',
            'code' => 'SO-COMPONENT-A',
            'quantity' => '1.000',
        ], $this->userId, false);
        $firstShipment = $this->fulfillment->createShipment($supplierId, $taskId, [
            'carrier' => 'Test Carrier',
            'tracking_number' => 'COMPONENT-1',
            'items' => [['task_line_id' => $firstTaskLineId, 'quantity' => '1.000']],
        ], $this->userId);
        $this->fulfillment->dispatch($supplierId, (int) $firstShipment['id'], $this->userId);

        $this->receiveStock($supplierId, $warehouseId, $missingItemId, '1.000', 21.0, date('Y-m-d'));
        $reallocated = $this->orders->confirm($supplierId, (int) $order['id'], 'reserve-second-component');
        self::assertSame('partially_fulfilled', $reallocated['fulfillment_status']);
        self::assertCount(2, $reallocated['reservations']);

        $reopened = $this->fulfillment->find($supplierId, $taskId);
        self::assertSame('picking', $reopened['status']);
        self::assertCount(2, $reopened['lines']);
        $secondTaskLine = array_values(array_filter(
            $reopened['lines'],
            static fn (array $taskLine): bool => (int) $taskLine['stock_item_id'] === $missingItemId,
        ))[0];
        self::assertSame(
            (string) $line['line_uuid'] . '#1',
            $secondTaskLine['component_snapshot']['source_line_id'] ?? null,
        );

        $this->fulfillment->scan($supplierId, $taskId, [
            'client_operation_id' => 'scan-second-component',
            'code' => 'SO-COMPONENT-B',
            'quantity' => '1.000',
        ], $this->userId, false);
        $secondShipment = $this->fulfillment->createShipment($supplierId, $taskId, [
            'carrier' => 'Test Carrier',
            'tracking_number' => 'COMPONENT-2',
            'items' => [['task_line_id' => (int) $secondTaskLine['id'], 'quantity' => '1.000']],
        ], $this->userId);
        $completedTask = $this->fulfillment->dispatch($supplierId, (int) $secondShipment['id'], $this->userId);

        self::assertSame('shipped', $completedTask['status']);
        self::assertCount(2, $completedTask['shipments']);
        $completedOrder = $this->orders->detail($supplierId, (int) $order['id']);
        self::assertSame('completed', $completedOrder['commercial_status']);
        self::assertSame('fulfilled', $completedOrder['fulfillment_status']);
    }

    public function testInvoiceSnapshotPreservesVatModeAndRetryCreatesOneDraft(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-INVOICE');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-INVOICE');
        $payload['prices_include_vat'] = true;
        $payload['lines'][0]['unit_price'] = '121.000000';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-invoice');

        $first = $this->orderInvoices->createDraft($supplierId, (int) $order['id'], $this->userId, 'invoice-first');
        $second = $this->orderInvoices->createDraft($supplierId, (int) $order['id'], $this->userId, 'invoice-replay');
        self::assertSame($first['id'], $second['id']);
        self::assertSame('draft', $first['status']);
        self::assertSame(1, (int) $first['prices_include_vat']);
        $this->issue->assertAvailableForInvoice($supplierId, $first);
        $this->db->pdo()->beginTransaction();
        try {
            $this->issue->issueForInvoice($supplierId, $first, $this->userId);
            self::assertSame([], $this->docsRepo->listByInvoice($supplierId, (int) $first['id']));
        } finally {
            $this->db->pdo()->rollBack();
        }
        self::assertSame(1, (int) $this->db->pdo()->query(
            'SELECT COUNT(*) FROM sales_order_invoice_links WHERE order_id = ' . (int) $order['id']
        )->fetchColumn());
    }

    public function testFifoInvoiceMarginFollowsSplitOrderShipmentsAfterInvoiceEdit(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $clientId = $this->client($supplierId);
        $itemId = $this->item($supplierId, 'SO-FIFO-SPLIT');
        $today = date('Y-m-d');
        $this->container->get(StockFifoService::class)->configure($supplierId, $today);
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 15.0, $today);
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 25.0, $today);
        $order = $this->orders->create(
            $supplierId,
            $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-FIFO-SPLIT', '2.000'),
            $this->userId,
        );
        $this->orders->confirm($supplierId, $order['id'], 'fifo-confirm');
        $invoice = $this->orderInvoices->createDraft($supplierId, $order['id'], $this->userId, 'fifo-invoice');
        $invoiceId = (int) $invoice['id'];
        $invoices = $this->container->get(\MyInvoice\Repository\InvoiceRepository::class);
        $lines = $invoices->itemsFor($invoiceId);
        $lines[0]['description'] = 'Zboží po úpravě popisu';
        $invoices->replaceItems($invoiceId, $lines);
        $this->container->get(\MyInvoice\Service\Invoice\InvoiceCalculator::class)->recompute($invoiceId);
        $this->db->pdo()->prepare("UPDATE invoices SET status = 'issued' WHERE id = ?")->execute([$invoiceId]);
        $task = $this->fulfillment->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        $filters = StockSalesReportService::normalizeFilters(['invoice_id' => $invoiceId, 'include_fifo' => true]);
        $report = $this->container->get(StockSalesReportService::class);
        $pending = $report->report($supplierId, $filters, canReadMargin: true);
        self::assertSame('unavailable', $pending['items'][0]['fifo']['status']);

        for ($i = 1; $i <= 2; $i++) {
            $this->fulfillment->scan($supplierId, $task['id'], [
                'client_operation_id' => 'fifo-scan-' . $i, 'code' => 'SO-FIFO-SPLIT',
            ], $this->userId, false);
            $shipment = $this->fulfillment->createShipment($supplierId, $task['id'], [
                'carrier' => 'Testovací dopravce',
                'tracking_number' => 'FIFO-SHIP-' . $i,
                'items' => [['task_line_id' => $task['lines'][0]['id'], 'quantity' => '1']],
            ], $this->userId);
            $this->fulfillment->dispatch($supplierId, (int) $shipment['id'], $this->userId);
            $data = $report->report($supplierId, $filters, canReadMargin: true);
            $fifo = $data['items'][0]['fifo'];
            self::assertSame($i === 1 ? 'partial' : 'complete', $fifo['status']);
            self::assertSame($i . '.000', $fifo['allocated_qty']);
            self::assertSame('200.00', $fifo['revenue_czk']);
            self::assertSame($i, $fifo['allocations_total']);
        }
        self::assertSame('40.00', $data['fifo_summary']['cost_czk']);
        self::assertSame('160.00', $data['fifo_summary']['gross_profit_czk']);
        self::assertSame([], $this->docsRepo->listByInvoice($supplierId, $invoiceId));
        $return = $this->fulfillment->receiveReturn($supplierId, (int) $shipment['id'], [
            'disposition' => 'sellable',
            'warehouse_id' => $warehouseId,
            'items' => [['shipment_item_id' => (int) $shipment['items'][0]['id'], 'quantity' => '1']],
        ], $this->userId);
        $returnedCost = $this->db->pdo()->prepare(
            "SELECT m.value_c FROM stock_fifo_movements m JOIN stock_document_lines l
                ON l.supplier_id = m.supplier_id AND l.id = m.stock_document_line_id
             WHERE m.supplier_id = ? AND l.document_id = ? AND m.movement_kind = 'return'
               AND m.return_of_movement_id IS NOT NULL"
        );
        $returnedCost->execute([$supplierId, $return['receipt_document_id']]);
        self::assertSame(2500, $returnedCost->fetchColumn());
        $afterReturn = $report->report($supplierId, $filters, canReadMargin: true);
        self::assertSame('partial', $afterReturn['items'][0]['fifo']['status']);
        self::assertNull($afterReturn['items'][0]['fifo']['gross_profit_czk']);
    }

    /** Faktura z objednávky dostane výchozí zaokrouhlení firmy (migrace 2031). */
    public function testInvoiceFromOrderTakesCompanyRoundingDefault(): void
    {
        $supplierId = $this->createSupplier();
        $this->db->pdo()->prepare("UPDATE supplier SET default_rounding_mode = 'whole_czk' WHERE id = ?")->execute([$supplierId]);
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-ROUNDING');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create(
            $supplierId,
            $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-ROUNDING'),
            $this->userId,
        );
        $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-rounding');

        $invoice = $this->orderInvoices->createDraft($supplierId, (int) $order['id'], $this->userId, 'invoice-rounding');

        self::assertSame('whole_czk', $invoice['rounding_mode']);
    }

    public function testCommitmentsCountStandaloneFulfillmentButDoNotDoubleCountOrderTask(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-COMMITMENT');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '3.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create(
            $supplierId,
            $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-COMMITMENT', '2.000'),
            $this->userId,
        );
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-commitment');
        $pair = [['warehouse_id' => $warehouseId, 'stock_item_id' => $itemId]];

        $this->insertFulfillmentAllocation($supplierId, 'sales_order', (string) $order['order_uuid'], $warehouseId, $itemId, '2.000');
        self::assertSame(2000, $this->commitments->committedForPairs($supplierId, $pair)[$warehouseId . ':' . $itemId]);
        self::assertSame([], $this->commitments->committedForPairs($supplierId, $pair, (string) $order['order_uuid']));

        $this->insertFulfillmentAllocation($supplierId, 'stock_issue_draft', 'synthetic-draft', $warehouseId, $itemId, '1.000');
        self::assertSame(3000, $this->commitments->committedForPairs($supplierId, $pair)[$warehouseId . ':' . $itemId]);
        self::assertSame(1000, $this->commitments->committedForPairs($supplierId, $pair, (string) $order['order_uuid'])[$warehouseId . ':' . $itemId]);

        $second = $this->orders->create($supplierId, $this->draft(
            $supplierId,
            $clientId,
            $warehouseId,
            $itemId,
            'TEST-SO-COMMITMENT-2',
        ), $this->userId);
        try {
            $this->orders->confirm($supplierId, (int) $second['id'], 'confirm-blocked-by-fulfillment');
            self::fail('Rozpracovaná samostatná fulfillment úloha musí blokovat novou hard rezervaci.');
        } catch (SalesOrderException $e) {
            self::assertSame('insufficient_stock', $e->errorCode);
        }
    }

    public function testExpiryJobReportsRealProgressAndReleasesReservation(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId);
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-EXPIRY');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '2.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-EXPIRY');
        $payload['reservation_expires_at'] = date('Y-m-d H:i:s', strtotime('-1 hour'));
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-expiry');
        $payload['order_number'] = 'TEST-SO-EXPIRY-SECOND';
        $second = $this->orders->create($supplierId, $payload, $this->userId);
        $this->orders->confirm($supplierId, (int) $second['id'], 'confirm-expiry-second');

        $queued = $this->expiryJobs->enqueue($supplierId, $this->userId);
        self::assertSame(2, (int) $queued['total']);
        $partial = $this->expiryJobs->runNextBatch($supplierId, 1);
        self::assertSame('queued', $partial['status']);
        $completed = $this->expiryJobs->runNextBatch($supplierId, 1);
        self::assertSame('completed', $completed['status']);
        self::assertSame(2, (int) $completed['checkpoint']);
        self::assertSame(2, (int) $completed['report']['expired']);

        $expired = $this->orders->detail($supplierId, (int) $order['id']);
        self::assertSame('cancelled', $expired['commercial_status']);
        self::assertSame('1.000', $expired['reservations'][0]['qty_released']);
    }

    public function testOrderConversionRequiresInvoiceCreationPermission(): void
    {
        $supplierId = $this->createSupplier();
        $action = $this->container->get(\MyInvoice\Action\Stock\SalesOrderAction::class);
        foreach ([0 => 403, 2 => 404] as $invoicePermission => $status) {
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/stock/sales-orders/0/invoice')
                ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'readonly'])
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
                ->withAttribute('auth.effective_role', new \MyInvoice\Security\EffectiveRole(1, 'Syntetická role', 'staff', true, ['stock' => 1, 'stock.orders.write' => 2, 'invoices.create' => $invoicePermission]))
                ->withParsedBody(['idempotency_key' => 'permission-test']);
            self::assertSame($status, $action->invoice($request, new \Slim\Psr7\Response(), ['id' => '0'])->getStatusCode());
        }
    }

    public function testOrderPdfPrintsStoredLinesAndIsScopedToSupplier(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId, 'Odběratel PDF s.r.o.');
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-PDF');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '5.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $draft = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-PDF/1', '2.500');
        $draft['lines'][0]['discount_percent'] = '10';
        $draft['lines'][] = ['description' => 'Doprava', 'quantity' => '1', 'unit_price' => '1.2345', 'vat_rate_id' => $this->vatRateId];
        $draft['lines'][] = ['description' => 'Balné', 'quantity' => '1', 'unit_price' => '20.1', 'vat_rate_id' => $this->vatRateId];
        $draft['reservation_expires_at'] = '2099-12-20 14:30:00';
        $order = $this->orders->create($supplierId, $draft, $this->userId);
        $order = $this->orders->confirm($supplierId, (int) $order['id'], 'confirm-pdf');

        $action = $this->container->get(\MyInvoice\Action\Stock\SalesOrderAction::class);
        $request = fn (int $sid) => (new \Slim\Psr7\Factory\ServerRequestFactory())
            ->createServerRequest('GET', '/api/stock/sales-orders/' . $order['id'] . '/pdf')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $sid);

        $pdf = $action->pdf($request($supplierId), new \Slim\Psr7\Response(), ['id' => (string) $order['id']]);
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        self::assertStringContainsString('filename="objednavka-TEST-SO-PDF_1.pdf"', $pdf->getHeaderLine('Content-Disposition'));
        self::assertStringStartsWith('%PDF', (string) $pdf->getBody());

        $foreign = $action->pdf($request($this->createSupplier()), new \Slim\Psr7\Response(), ['id' => (string) $order['id']]);
        self::assertSame(404, $foreign->getStatusCode());

        $renderer = $this->container->get(\MyInvoice\Service\Pdf\SalesOrderPdfRenderer::class);
        $html = (fn (array $data): string => $this->renderTemplate('sales_order.twig', $data))
            ->call($renderer, ['order' => $order, 'supplier' => [], 'state_label' => 'Potvrzená', 'has_discount' => true]);
        self::assertStringContainsString('TEST-SO-PDF/1', $html);
        self::assertStringContainsString('Odběratel PDF s.r.o.', $html);
        self::assertStringContainsString('<td class="num">2,5</td>', $html);
        self::assertStringContainsString('<td class="num">10 %</td>', $html);
        self::assertStringContainsString('<td class="num">100,00</td>', $html);
        self::assertStringContainsString('<td class="num">1,2345</td>', $html);
        self::assertStringContainsString('<td class="num">20,10</td>', $html);
        self::assertStringContainsString('20.12.2099 14:30', $html);
        self::assertStringContainsString('<td class="num">225,00</td>', $html);
        self::assertStringContainsString((string) number_format((float) $order['total_with_vat'], 2, ',', ' '), $html);
    }

    public function testOrderPrintSkipsReleasedQuantityLikeInvoice(): void
    {
        $supplierId = $this->createSupplier();
        $clientId = $this->client($supplierId, 'Odběratel uvolnění s.r.o.');
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'SO-REL');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '20.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $lines = fn (string $a, string $b): array => [
            ['stock_item_id' => $itemId, 'warehouse_id' => $warehouseId, 'quantity' => $a, 'unit_price' => '33.333', 'discount_percent' => '10', 'vat_rate_id' => $this->vatRateId],
            ['stock_item_id' => $itemId, 'warehouse_id' => $warehouseId, 'quantity' => $b, 'unit_price' => '100', 'vat_rate_id' => $this->vatRateId],
            ['description' => 'Doprava', 'quantity' => '1', 'unit_price' => '10', 'vat_rate_id' => $this->vatRateId],
        ];
        $draft = $this->draft($supplierId, $clientId, $warehouseId, $itemId, 'TEST-SO-REL/1');
        $draft['lines'] = $lines('3', '2');
        $order = $this->orders->confirm($supplierId, (int) $this->orders->create($supplierId, $draft, $this->userId)['id'], 'confirm-rel');

        // Bez uvolnění se tisk nemění.
        self::assertSame($order, SalesOrderService::withoutReleased($order));
        $plain = (fn (array $data): string => $this->renderTemplate('sales_order.twig', $data))
            ->call($this->container->get(\MyInvoice\Service\Pdf\SalesOrderPdfRenderer::class), ['order' => $order, 'supplier' => [], 'state_label' => '', 'has_discount' => false]);
        self::assertStringContainsString('>Objednáno</th>', $plain);

        $this->orders->releaseReservation($supplierId, (int) $order['id'], $order['lines'][0]['line_uuid'], '1', 'rel-part');
        $this->orders->releaseReservation($supplierId, (int) $order['id'], $order['lines'][1]['line_uuid'], '2', 'rel-full');
        $order = $this->orders->detail($supplierId, (int) $order['id']);
        $printed = SalesOrderService::withoutReleased($order);

        self::assertSame([1, 3], array_map(fn ($l) => (int) $l['line_no'], $printed['lines']));
        self::assertSame('2.000', $printed['lines'][0]['quantity']);
        self::assertSame('3.000', $printed['lines'][0]['qty_ordered']);
        self::assertArrayNotHasKey('qty_ordered', $printed['lines'][1]);

        // Součty jsou stejné, jako kdyby se objednalo rovnou zbylé množství.
        $draft['order_number'] = 'TEST-SO-REL/2';
        $draft['lines'] = [$lines('2', '1')[0], $lines('2', '1')[2]];
        $expected = $this->orders->create($supplierId, $draft, $this->userId);
        foreach (['total_without_vat', 'total_vat', 'total_with_vat'] as $key) {
            self::assertSame($expected[$key], $printed[$key], $key);
        }
        self::assertSame($expected['lines'][0]['total_with_vat'], $printed['lines'][0]['total_with_vat']);

        $renderer = $this->container->get(\MyInvoice\Service\Pdf\SalesOrderPdfRenderer::class);
        $html = (fn (array $data): string => $this->renderTemplate('sales_order.twig', $data))
            ->call($renderer, ['order' => $printed, 'supplier' => [], 'state_label' => '', 'has_discount' => true]);
        self::assertStringContainsString('Objednáno 3, uvolněno 1', $html);
        self::assertStringContainsString('>Množství</th>', $html);
        self::assertStringNotContainsString('>Objednáno</th>', $html);
        self::assertStringContainsString('Doprava', $html);

        // Zrušená objednávka uvolní celou rezervaci, tisk si ale ponechá všechny řádky.
        $cancelled = $this->orders->cancel($supplierId, (int) $order['id'], 'cancel-rel');
        self::assertSame($cancelled, SalesOrderService::withoutReleased($cancelled));
    }

    private function insertFulfillmentAllocation(
        int $supplierId,
        string $sourceType,
        string $sourceId,
        int $warehouseId,
        int $itemId,
        string $quantity,
    ): void {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO fulfillment_tasks (supplier_id, source_type, source_id, source_snapshot, created_by)
             VALUES (?, ?, ?, "{}", ?)'
        )->execute([$supplierId, $sourceType, $sourceId, $this->userId]);
        $taskId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO fulfillment_task_lines
                (task_id, supplier_id, source_line_id, stock_item_id, warehouse_id, component_snapshot, expected_qty)
             VALUES (?, ?, ?, ?, ?, "{}", ?)'
        )->execute([$taskId, $supplierId, 'line-' . $taskId, $itemId, $warehouseId, $quantity]);
    }

    private function draft(
        int $supplierId,
        int $clientId,
        int $warehouseId,
        int $itemId,
        string $number,
        string $quantity = '1.000',
    ): array {
        return [
            'client_id' => $clientId,
            'currency_id' => $this->currencyIdFor($supplierId),
            'order_number' => $number,
            'allocation_policy' => 'all_or_nothing',
            'prices_include_vat' => false,
            'lines' => [[
                'stock_item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
                'unit_price' => '100.000000',
                'vat_rate_id' => $this->vatRateId,
            ]],
        ];
    }
}
