<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Service\Stock\FulfillmentService;
use MyInvoice\Service\Stock\SalesOrderException;
use MyInvoice\Service\Stock\SalesOrderInvoiceService;
use MyInvoice\Service\Stock\SalesOrderService;
use MyInvoice\Service\Stock\StockCommitmentService;
use MyInvoice\Service\Stock\StockException;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class SalesOrderReleaseReservationTest extends StockTestCase
{
    private SalesOrderService $orders;
    private SalesOrderInvoiceService $orderInvoices;
    private StockCommitmentService $commitments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orders = $this->container->get(SalesOrderService::class);
        $this->orderInvoices = $this->container->get(SalesOrderInvoiceService::class);
        $this->commitments = $this->container->get(StockCommitmentService::class);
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

    public function testPartialReleaseFreesStockAndIsIdempotent(): void
    {
        [$supplierId, $warehouseId, $itemId, $order] = $this->confirmedOrder('5.000', '5.000');
        $lineUuid = $order['lines'][0]['line_uuid'];

        $released = $this->orders->releaseReservation($supplierId, $order['id'], $lineUuid, '2.000', 'rel-1');
        $replay = $this->orders->releaseReservation($supplierId, $order['id'], $lineUuid, '2.000', 'rel-1');

        $line = $released['lines'][0];
        self::assertSame(['5.000', '0.000', '2.000', '3.000'], [$line['qty_reserved'], $line['qty_consumed'], $line['qty_released'], $line['qty_releasable']]);
        self::assertSame('2.000', $replay['lines'][0]['qty_released']);
        self::assertSame('reserved', $released['fulfillment_status']);
        self::assertSame('active', $released['reservations'][0]['status']);
        self::assertSame('5.000', $released['lines'][0]['quantity'], 'řádek se nemění');
        self::assertSame(3000, $this->committed($supplierId, $warehouseId, $itemId));
    }

    public function testReleasingWholeLineAndMoreThanReservedIsRejected(): void
    {
        [$supplierId, $warehouseId, $itemId, $order] = $this->confirmedOrder('2.000', '2.000');
        $lineUuid = $order['lines'][0]['line_uuid'];

        try {
            $this->orders->releaseReservation($supplierId, $order['id'], $lineUuid, '2.001', 'rel-too-much');
            self::fail('Nelze uvolnit víc než rezervované.');
        } catch (SalesOrderException $e) {
            self::assertSame('release_quantity_exceeded', $e->errorCode);
        }

        $released = $this->orders->releaseReservation($supplierId, $order['id'], $lineUuid, '2.000', 'rel-all');
        self::assertSame('released', $released['reservations'][0]['status']);
        self::assertSame('unfulfilled', $released['fulfillment_status']);
        self::assertSame(0, $this->committed($supplierId, $warehouseId, $itemId));
        try {
            $this->orders->releaseReservation($supplierId, $order['id'], $lineUuid, '0.001', 'rel-after-all');
            self::fail('Po uvolnění všeho už není co uvolnit.');
        } catch (SalesOrderException $e) {
            self::assertSame('release_quantity_exceeded', $e->errorCode);
        }
    }

    public function testReplenishAfterReleaseDoesNotReserveReleasedQuantityAgain(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'REL-REPL');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '10.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-REL-REPL', '4.000');
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-repl-confirm');
        self::assertSame('reserved', $order['fulfillment_status']);
        $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '3.000', 'rel-repl');

        $again = $this->orders->confirm($supplierId, $order['id'], 'rel-repl-confirm-again');

        self::assertSame('4.000', $again['reservations'][0]['qty_reserved']);
        self::assertSame('1.000', $again['reservations'][0]['remaining_qty']);
        self::assertSame(1000, $this->committed($supplierId, $warehouseId, $itemId));
        self::assertSame([], $this->orders->shortageQueue($supplierId));
    }

    public function testReleasingReservedPartOfPartiallyReservedLineKeepsRemainingShortage(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'REL-SHORT');
        $this->receiveStock($supplierId, $warehouseId, $itemId, '2.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-REL-SHORT', '5.000');
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-short-confirm');
        self::assertSame('partially_reserved', $order['fulfillment_status']);
        self::assertCount(1, $this->orders->shortageQueue($supplierId));

        // Zákazník odřekl 2 z 5 ks; zbylé 3 ks dál chce, takže nedostatek zůstává ve frontě.
        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '2.000', 'rel-short');
        self::assertSame('partially_reserved', $order['fulfillment_status']);
        self::assertCount(1, $this->orders->shortageQueue($supplierId));
        self::assertSame(0, $this->committed($supplierId, $warehouseId, $itemId));

        $this->receiveStock($supplierId, $warehouseId, $itemId, '10.000', 20.0, date('Y-m-d'));
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-short-confirm-again');
        self::assertSame('reserved', $order['fulfillment_status']);
        self::assertSame('5.000', $order['reservations'][0]['qty_reserved']);
        self::assertSame('3.000', $order['reservations'][0]['remaining_qty']);
        self::assertSame(3000, $this->committed($supplierId, $warehouseId, $itemId), 'dorezervuje se jen neodřeknutý zbytek');
        self::assertSame([], $this->orders->shortageQueue($supplierId));
    }

    public function testReleasingWholeLineOfMultiLineOrderKeepsShortageOfOtherLine(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemA = $this->item($supplierId, 'REL-ML-A');
        $itemB = $this->item($supplierId, 'REL-ML-B');
        $this->receiveStock($supplierId, $warehouseId, $itemA, '10.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $this->receiveStock($supplierId, $warehouseId, $itemB, '1.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemA, 'TEST-SO-REL-ML', '5.000');
        $payload['lines'][] = ['stock_item_id' => $itemB, 'quantity' => '3.000'] + $payload['lines'][0];
        $payload['allocation_policy'] = 'partial';
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-ml-confirm');
        self::assertSame('partially_reserved', $order['fulfillment_status']);

        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '5.000', 'rel-ml-a');
        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][1]['line_uuid'], '1.000', 'rel-ml-b');

        // Nic rezervovaného nezbylo, ale řádek B pořád chce 2 ks: stav ani fronta nedostatků se nemění.
        self::assertSame('partially_reserved', $order['fulfillment_status']);
        $queue = $this->orders->shortageQueue($supplierId);
        self::assertCount(1, $queue);
        self::assertSame($order['lines'][1]['line_uuid'], $queue[0]['line_uuid']);

        $this->receiveStock($supplierId, $warehouseId, $itemB, '10.000', 20.0, date('Y-m-d'));
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-ml-confirm-again');
        self::assertSame('reserved', $order['fulfillment_status']);
        self::assertSame(0, $this->committed($supplierId, $warehouseId, $itemA), 'odřeknutý řádek A se znovu nerezervuje');
        self::assertSame(2000, $this->committed($supplierId, $warehouseId, $itemB));
    }

    public function testReleasingEverythingOfMultiLineOrderMakesItUnfulfilled(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemA = $this->item($supplierId, 'REL-MLALL-A');
        $itemB = $this->item($supplierId, 'REL-MLALL-B');
        foreach ([$itemA, $itemB] as $itemId) {
            $this->receiveStock($supplierId, $warehouseId, $itemId, '10.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        }
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemA, 'TEST-SO-REL-MLALL', '5.000');
        $payload['lines'][] = ['stock_item_id' => $itemB, 'quantity' => '3.000'] + $payload['lines'][0];
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-mlall-confirm');

        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '5.000', 'rel-mlall-a');
        self::assertSame('reserved', $order['fulfillment_status'], 'řádek B je dál rezervovaný');
        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][1]['line_uuid'], '3.000', 'rel-mlall-b');

        self::assertSame('unfulfilled', $order['fulfillment_status']);
        self::assertSame([], $this->orders->shortageQueue($supplierId));
    }

    public function testReleaseIsAllowedAfterFulfillmentTaskWasCancelled(): void
    {
        [$supplierId, , , $order] = $this->confirmedOrder('2.000', '2.000');
        $task = $this->container->get(FulfillmentService::class)->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        $this->db->pdo()->prepare('UPDATE fulfillment_tasks SET status = "cancelled" WHERE supplier_id = ? AND id = ?')
            ->execute([$supplierId, (int) $task['id']]);

        $detail = $this->orders->detail($supplierId, $order['id']);
        self::assertSame('cancelled', $detail['fulfillment_task_status']);

        $released = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '1.000', 'rel-cancelled-task');
        self::assertSame('1.000', $released['lines'][0]['qty_released']);
    }

    public function testInvoiceFromOrderBillsOnlyUnreleasedQuantityAndReleaseAfterInvoiceIsRejected(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemA = $this->item($supplierId, 'REL-INV-A');
        $itemB = $this->item($supplierId, 'REL-INV-B');
        foreach ([$itemA, $itemB] as $itemId) {
            $this->receiveStock($supplierId, $warehouseId, $itemId, '10.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        }
        $payload = $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemA, 'TEST-SO-REL-INV', '5.000');
        $payload['lines'][] = ['stock_item_id' => $itemB, 'quantity' => '2.000'] + $payload['lines'][0];
        $order = $this->orders->create($supplierId, $payload, $this->userId);
        $order = $this->orders->confirm($supplierId, $order['id'], 'rel-inv-confirm');
        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '2.000', 'rel-inv-a');
        $order = $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][1]['line_uuid'], '2.000', 'rel-inv-b');
        self::assertSame('reserved', $order['fulfillment_status'], 'zbývá 3 ks u A');

        $invoice = $this->orderInvoices->createDraft($supplierId, $order['id'], $this->userId, 'rel-inv-draft');

        $items = $this->container->get(\MyInvoice\Repository\InvoiceRepository::class)->itemsFor((int) $invoice['id']);
        self::assertCount(1, $items);
        self::assertSame(3.0, (float) $items[0]['quantity']);
        try {
            $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '1.000', 'rel-inv-late');
            self::fail('Po vystavení faktury nelze uvolnit.');
        } catch (SalesOrderException $e) {
            self::assertSame('release_invoice_exists', $e->errorCode);
        }
    }

    public function testInvoiceIsRefusedWhenEverythingIsReleased(): void
    {
        [$supplierId, , , $order] = $this->confirmedOrder('2.000', '2.000');
        $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '2.000', 'rel-nothing');
        try {
            $this->orderInvoices->createDraft($supplierId, $order['id'], $this->userId, 'rel-nothing-invoice');
            self::fail('Není co fakturovat.');
        } catch (SalesOrderException $e) {
            self::assertSame('nothing_to_invoice', $e->errorCode);
        }
    }

    public function testReleaseIsRejectedWhileFulfillmentTaskExists(): void
    {
        [$supplierId, , , $order] = $this->confirmedOrder('2.000', '2.000');
        $this->container->get(FulfillmentService::class)->createTask($supplierId, 'sales_order', $order['order_uuid'], $this->userId);
        try {
            $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '1.000', 'rel-task');
            self::fail('Při vychystávání nelze uvolnit.');
        } catch (SalesOrderException $e) {
            self::assertSame('release_fulfillment_started', $e->errorCode);
        }
    }

    public function testReleaseNeedsConfirmedOrder(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'REL-DRAFT');
        $order = $this->orders->create($supplierId, $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-REL-DRAFT', '1.000'), $this->userId);
        try {
            $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '1.000', 'rel-draft');
            self::fail('Koncept nelze uvolnit.');
        } catch (SalesOrderException $e) {
            self::assertSame('state_conflict', $e->errorCode);
        }
    }

    /** @return array{0:int,1:int,2:int,3:array<string,mixed>} */
    public function testQuarantinedQuantityIsNotReservable(): void
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'REL-Q-' . uniqid());
        $this->receiveStock($supplierId, $warehouseId, $itemId, '10.000', 20.0, date('Y-m-d', strtotime('-1 day')));
        $this->db->pdo()->prepare('UPDATE stock_levels SET quarantine_qty = 4.5 WHERE supplier_id = ? AND warehouse_id = ? AND stock_item_id = ?')
            ->execute([$supplierId, $warehouseId, $itemId]);
        $order = $this->orders->create($supplierId, $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-Q-' . uniqid(), '6.000'), $this->userId);
        try {
            $this->orders->confirm($supplierId, $order['id'], 'confirm-' . uniqid());
        } catch (SalesOrderException) {
        }
        self::assertSame(0, $this->committed($supplierId, $warehouseId, $itemId));
        $small = $this->orders->create($supplierId, $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-Q2-' . uniqid(), '5.500'), $this->userId);
        $this->orders->confirm($supplierId, $small['id'], 'confirm-' . uniqid());
        self::assertSame(5500, $this->committed($supplierId, $warehouseId, $itemId));
    }

    public function testReservedQuantityCannotEnterQuarantineUntilReleased(): void
    {
        [$supplierId, $warehouseId, $itemId, $order] = $this->confirmedOrder('5.000', '5.000');
        $change = function (int $quantity) use ($supplierId, $warehouseId, $itemId): void {
            $pdo = $this->db->pdo();
            $pdo->beginTransaction();
            try {
                $this->levels->changeQuarantine($supplierId, $warehouseId, $itemId, $quantity);
                $pdo->commit();
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        };
        try {
            $change(1);
            self::fail('Rezervované množství nelze dát do karantény.');
        } catch (StockException $e) {
            self::assertSame('stock_quarantine_balance', $e->errorCode);
        }
        $this->orders->releaseReservation($supplierId, $order['id'], $order['lines'][0]['line_uuid'], '2.000', 'rel-quarantine');
        $change(2000);
        self::assertSame(3000, $this->committed($supplierId, $warehouseId, $itemId));
        $query = $this->db->pdo()->prepare('SELECT quarantine_qty FROM stock_levels WHERE supplier_id = ? AND warehouse_id = ? AND stock_item_id = ?');
        $query->execute([$supplierId, $warehouseId, $itemId]);
        self::assertSame('2.000', $query->fetchColumn());
    }

    private function confirmedOrder(string $stock, string $quantity): array
    {
        $supplierId = $this->createSupplier();
        $warehouseId = $this->warehouse($supplierId);
        $itemId = $this->item($supplierId, 'REL-' . uniqid());
        $this->receiveStock($supplierId, $warehouseId, $itemId, $stock, 20.0, date('Y-m-d', strtotime('-1 day')));
        $order = $this->orders->create($supplierId, $this->draft($supplierId, $this->client($supplierId), $warehouseId, $itemId, 'TEST-SO-REL-' . uniqid(), $quantity), $this->userId);
        return [$supplierId, $warehouseId, $itemId, $this->orders->confirm($supplierId, $order['id'], 'confirm-' . uniqid())];
    }

    private function committed(int $supplierId, int $warehouseId, int $itemId): int
    {
        return $this->commitments->committedForPairs($supplierId, [['warehouse_id' => $warehouseId, 'stock_item_id' => $itemId]])[$warehouseId . ':' . $itemId] ?? 0;
    }

    private function draft(int $supplierId, int $clientId, int $warehouseId, int $itemId, string $number, string $quantity = '1.000'): array
    {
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
