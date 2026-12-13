<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoService;
use PHPUnit\Framework\Attributes\Group;
use PDO;

#[Group('integration')]
final class StockFifoServiceTest extends StockTestCase
{
    private const START = '2099-01-15';

    public function testFifoRecordsReceiptLayersAndKeepsWeightedAccountingAndIdempotence(): void
    {
        $supplier = $this->createSupplier();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-SALE');
        $this->fifo()->configure($supplier, self::START, $this->userId);
        $first = $this->receiveStock($supplier, $warehouse, $item, '10', 100, self::START);
        $second = $this->receiveStock($supplier, $warehouse, $item, '10', 140, self::START);
        $sale = $this->move($supplier, $warehouse, $item, 'issue', '12', self::START);
        self::assertSame('1440.00', $sale['lines'][0]['value_total']);
        self::assertSame([
            ['10000', '100000', 'receipt', (string) $first['lines'][0]['id']],
            ['2000', '28000', 'receipt', (string) $second['lines'][0]['id']],
        ], $this->pieces($supplier, $sale));
        self::assertSame(['qtyT' => 8000, 'valueC' => 96000], $this->level($supplier, $warehouse, $item));

        $this->documents->post($supplier, (int) $sale['id'], $this->userId);
        self::assertCount(2, $this->pieces($supplier, $sale));
        $this->documents->reverse($supplier, (int) $sale['id'], [], $this->userId);
        $again = $this->move($supplier, $warehouse, $item, 'issue', '20', '2099-01-16');
        self::assertSame(['100000', '140000'], array_column($this->pieces($supplier, $again), 1));
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $item));
    }

    public function testOpeningFifoCanUseReceiptHistoryOrAnAuditableOpeningPool(): void
    {
        foreach (['book' => ['opening', '12000'], 'history' => ['receipt', '10000']] as $basis => [$expected, $value]) {
            $supplier = $this->createSupplier();
            $warehouse = $this->warehouse($supplier);
            $item = $this->item($supplier, 'FIFO-OPEN');
            $first = $this->receiveStock($supplier, $warehouse, $item, '10', 100, '2099-01-12');
            $this->receiveStock($supplier, $warehouse, $item, '10', 140, '2099-01-13');
            $oldIssue = $this->move($supplier, $warehouse, $item, 'issue', '1', '2099-01-14');
            self::assertSame([], $this->pieces($supplier, $oldIssue));

            $this->fifo()->configure($supplier, self::START, openingBasis: $basis);
            $issue = $this->move($supplier, $warehouse, $item, 'issue', '1', self::START);
            self::assertSame([['1000', $value, $expected, $basis === 'history' ? (string) $first['lines'][0]['id'] : null]],
                $this->pieces($supplier, $issue));
            self::assertSame('120.00', $issue['lines'][0]['value_total']);
        }
    }

    public function testTransferPreservesFifoCostAndBlocksUndoAfterConsumption(): void
    {
        $supplier = $this->createSupplier();
        $source = $this->warehouse($supplier, 'A');
        $target = $this->warehouse($supplier, 'B', false);
        $item = $this->item($supplier, 'FIFO-T');
        $this->fifo()->configure($supplier, self::START);
        $first = $this->receiveStock($supplier, $source, $item, '1', 123, self::START);
        $this->receiveStock($supplier, $source, $item, '2', 200, self::START);
        $transfer = $this->move($supplier, $source, $item, 'transfer', '2', self::START, $target);
        self::assertSame('348.67', $transfer['lines'][0]['value_total']);
        $sale = $this->move($supplier, $target, $item, 'issue', '1', self::START);
        self::assertSame([['1000', '12300', 'receipt', (string) $first['lines'][0]['id']]], $this->pieces($supplier, $sale));
        $this->receiveStock($supplier, $target, $item, '1', 400, self::START);
        $this->assertStockError('fifo_reversal_layer_consumed', fn () => $this->documents->reverse($supplier, (int) $transfer['id'], [], $this->userId));
        self::assertSame(2000, $this->level($supplier, $target, $item)['qtyT']);
    }

    public function testReturnsUseOriginalFragmentsAndMarkMissingOrigins(): void
    {
        $supplier = $this->createSupplier();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-RET');
        $this->fifo()->configure($supplier, self::START);
        $client = $this->client($supplier);
        $first = $this->receiveStock($supplier, $warehouse, $item, '1', 50, self::START);
        $second = $this->receiveStock($supplier, $warehouse, $item, '1', 150, self::START);
        $saleInvoice = $this->invoiceDraft($supplier, $client);
        $sale = $this->move($supplier, $warehouse, $item, 'issue', '2', self::START, invoiceId: $saleInvoice);
        self::assertSame(['5000', '15000'], array_column($this->pieces($supplier, $sale), 1));

        foreach ([$first, $second] as $idx => $from) {
            $credit = $this->invoiceDraft($supplier, $client, 'credit_note', ['parent_invoice_id' => $saleInvoice]);
            $return = $this->move($supplier, $warehouse, $item, 'receipt', '1', self::START,
                invoiceId: $credit, origin: 'credit_note', unitCost: '100');
            self::assertSame([['1000', $idx === 0 ? '5000' : '15000', 'receipt', (string) $from['lines'][0]['id']]],
                $this->pieces($supplier, $return));
        }
        $this->assertStockError('fifo_reversal_has_return', fn () => $this->documents->reverse($supplier, (int) $sale['id'], [], $this->userId));

        $unlinked = $this->move($supplier, $warehouse, $item, 'receipt', '1', self::START, origin: 'credit_note', unitCost: '175');
        self::assertSame([['1000', '17500', 'estimated', null]], $this->pieces($supplier, $unlinked));
        $next = $this->move($supplier, $warehouse, $item, 'issue', '3', self::START);
        self::assertSame(['5000', '15000', '17500'], array_column($this->pieces($supplier, $next), 1));
        self::assertSame(['receipt', 'receipt', 'estimated'], array_column($this->pieces($supplier, $next), 2));
    }

    public function testBackdatingFollowsPostingOrderAndConfigurationFailsAtomically(): void
    {
        $supplier = $this->createSupplier();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-DATES');
        $this->receiveStock($supplier, $warehouse, $item, '2', 50, '2099-01-14');
        $this->assertStockError('fifo_existing_movements', fn () => $this->fifo()->configure($supplier, '2099-01-14'));
        $this->fifo()->configure($supplier, self::START);
        $this->fifo()->configure($supplier, self::START);
        $this->assertStockError('fifo_already_configured', fn () => $this->fifo()->configure($supplier, self::START, openingBasis: 'history'));
        $this->move($supplier, $warehouse, $item, 'issue', '1', '2099-01-16');
        $backdated = $this->move($supplier, $warehouse, $item, 'receipt', '1', self::START, unitCost: '25');
        $sale = $this->move($supplier, $warehouse, $item, 'issue', '2', '2099-01-17');
        self::assertSame([['1000', '5000', 'opening', null], ['1000', '2500', 'receipt', (string) $backdated['lines'][0]['id']]],
            $this->pieces($supplier, $sale));
    }

    public function testMovementsBeforeStartKeepLayersInStepWithStock(): void
    {
        $supplier = $this->createSupplier();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-BEFORE');
        $this->receiveStock($supplier, $warehouse, $item, '4', 100, '2099-01-10');
        $early = $this->move($supplier, $warehouse, $item, 'issue', '1', '2099-01-11');
        $this->fifo()->configure($supplier, self::START);
        $first = $this->move($supplier, $warehouse, $item, 'issue', '1', '2099-01-16');
        self::assertSame([['1000', '10000', 'opening', null]], $this->pieces($supplier, $first));

        $late = $this->move($supplier, $warehouse, $item, 'receipt', '2', '2099-01-12', unitCost: '70');
        $this->documents->reverse($supplier, (int) $early['id'], [], $this->userId);
        $sale = $this->move($supplier, $warehouse, $item, 'issue', '5', '2099-01-17');

        self::assertSame([
            ['1000', '10000', 'opening', null],
            ['2000', '14000', 'receipt', (string) $late['lines'][0]['id']],
            ['2000', '20000', 'opening', null],
        ], $this->pieces($supplier, $sale));
        $open = $this->db->pdo()->prepare('SELECT COALESCE(SUM(remaining_qty_t), 0) FROM stock_fifo_layers WHERE supplier_id = ? AND stock_item_id = ?');
        $open->execute([$supplier, $item]);
        self::assertSame(0, (int) $open->fetchColumn());
        self::assertSame(0, $this->level($supplier, $warehouse, $item)['qtyT']);
    }

    public function testCentRemainderIsFullyConsumed(): void
    {
        $supplier = $this->createSupplier();
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'FIFO-ROUND');
        $this->fifo()->configure($supplier, self::START);
        $this->move($supplier, $warehouse, $item, 'receipt', '3', self::START, unitCost: '0.003333');
        $cost = 0;
        for ($i = 0; $i < 3; $i++) {
            $issue = $this->move($supplier, $warehouse, $item, 'issue', '1', self::START);
            $cost += (int) $this->pieces($supplier, $issue)[0][1];
        }
        self::assertSame(1, $cost);
        self::assertSame(['qtyT' => 0, 'valueC' => 0], $this->level($supplier, $warehouse, $item));
    }

    private function fifo(): StockFifoService
    {
        return $this->container->get(StockFifoService::class);
    }

    private function move(
        int $supplier,
        int $warehouse,
        int $item,
        string $type,
        string $qty,
        string $date,
        ?int $targetWarehouse = null,
        ?int $invoiceId = null,
        string $origin = 'manual',
        string $unitCost = '0',
    ): array {
        $draft = $this->documents->create($supplier, [
            'doc_type' => $type, 'origin' => $origin, 'warehouse_id' => $warehouse, 'warehouse_to_id' => $targetWarehouse,
            'doc_date' => $date, 'description' => 'Test FIFO', 'invoice_id' => $invoiceId,
            'lines' => [['stock_item_id' => $item, 'qty' => $qty, 'unit_cost' => $unitCost]],
        ], $this->userId);
        return $this->documents->post($supplier, (int) $draft['id'], $this->userId);
    }

    /** @return list<list<?string>> */
    private function pieces(int $supplier, array $document): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT CAST(quantity_t AS CHAR), CAST(value_c AS CHAR), basis, CAST(source_line_id AS CHAR)
            FROM stock_fifo_movements WHERE supplier_id = ? AND stock_document_line_id = ? ORDER BY id');
        $stmt->execute([$supplier, (int) $document['lines'][0]['id']]);
        return $stmt->fetchAll(PDO::FETCH_NUM);
    }

    private function assertStockError(string $expected, \Closure $operation): void
    {
        try {
            $operation();
            self::fail('Očekávaná chyba: ' . $expected);
        } catch (StockException $error) {
            self::assertSame($expected, $error->errorCode);
        }
    }
}
