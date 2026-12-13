<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Stock;

use Closure;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingReplay;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class StockFifoAccountingReplayTest extends TestCase
{
    public function testTransferPreservesSourceAndQuantityAndRespectsArrivalOrder(): void
    {
        $replay = new StockFifoAccountingReplay([self::balance(1, 1, 3000, 10)]);
        $replay->apply(self::line(1, 'receipt', 1, 1, 2000, 100));
        $replay->apply(self::line(2, 'receipt', 2, 1, 1000, 20));
        self::assertSame(60, $replay->apply(self::line(3, 'transfer', 1, 1, 4000, to: 2)));
        self::assertSame(23, $replay->apply(self::line(4, 'issue', 2, 1, 2000)));
        self::assertSame([
            ['quantity_t' => 1000, 'value_c' => 20, 'source_line_id' => 2, 'basis' => 'receipt'],
            ['quantity_t' => 1000, 'value_c' => 3, 'source_line_id' => null, 'basis' => 'opening'],
        ], $replay->allocations(4));
        self::assertSame(7, $replay->apply(self::line(5, 'issue', 2, 1, 2000)));
        self::assertSame([
            '1:1' => self::balance(1, 1, 1000, 50),
            '2:1' => self::balance(2, 1, 1000, 50),
        ], $replay->balances());
        self::assertSame(50, $replay->apply(self::line(6, 'issue', 2, 1, 1000)));
        self::assertSame(1, $replay->allocations(6)[0]['source_line_id']);
    }

    public function testRoundingAndReturnsConserveCentsAndMarkOnlyTheAssessedRemainder(): void
    {
        $replay = new StockFifoAccountingReplay([]);
        $replay->apply(self::line(1, 'receipt', 1, 1, 3000, 4));
        self::assertSame(4, $replay->apply(self::line(2, 'issue', 1, 1, 3000)));
        self::assertSame(1, $replay->apply(self::line(3, 'receipt', 2, 1, 1000, 900, returns: [2])));
        self::assertSame(103, $replay->apply(self::line(4, 'receipt', 2, 1, 3000, 300, returns: [2, 2])));
        self::assertSame([
            ['quantity_t' => 2000, 'value_c' => 3, 'source_line_id' => 1, 'basis' => 'receipt'],
            ['quantity_t' => 1000, 'value_c' => 100, 'source_line_id' => null, 'basis' => 'estimated'],
        ], $replay->allocations(4));
        self::assertFalse($replay->usedEstimate(3));
        self::assertTrue($replay->usedEstimate(4));
        self::assertSame(104, $replay->apply(self::line(5, 'issue', 2, 1, 4000)));
        self::assertTrue($replay->usedEstimate(5));
        self::assertSame(self::balance(2, 1, 0, 0), $replay->balances()['2:1']);
    }

    public function testReturnReversalReleasesItsAllocationWithoutFreeingAnotherReturn(): void
    {
        $replay = new StockFifoAccountingReplay([]);
        $replay->apply(self::line(1, 'receipt', 1, 1, 3000, 100));
        $replay->apply(self::line(2, 'issue', 1, 1, 3000));
        $replay->apply(self::line(3, 'receipt', 1, 1, 1000, returns: [2]));
        self::assertSame(34, $replay->apply(self::line(4, 'receipt', 1, 1, 1000, returns: [2])));
        self::assertSame(34, $replay->apply(self::line(5, 'issue', 1, 1, 1000, original: 4)));
        self::assertSame(67, $replay->apply(self::line(6, 'receipt', 1, 1, 2000, returns: [2])));
        self::assertFalse($replay->usedEstimate(6));
        self::assertSame(self::balance(1, 1, 3000, 100), $replay->balances()['1:1']);
        $this->stockError('fifo_reversal_has_return', fn () => $replay->apply(self::line(7, 'receipt', 1, 1, 3000, original: 2)));
        self::assertSame(self::balance(1, 1, 3000, 100), $replay->balances()['1:1']);
    }

    public function testReversingAnIssueReinsertsItsLayersAtTheirOriginalPosition(): void
    {
        $replay = new StockFifoAccountingReplay([]);
        $replay->apply(self::line(1, 'receipt', 1, 1, 1000, 10));
        $replay->apply(self::line(2, 'issue', 1, 1, 1000));
        $replay->apply(self::line(3, 'receipt', 1, 1, 2000, 40));
        self::assertSame(10, $replay->apply(self::line(4, 'receipt', 1, 1, 1000, original: 2)));
        self::assertSame(10, $replay->apply(self::line(5, 'issue', 1, 1, 1000)));
        self::assertSame(1, $replay->allocations(5)[0]['source_line_id']);
        $this->stockError('fifo_reversal_source_missing', fn () => $replay->apply(self::line(6, 'receipt', 1, 1, 1000, original: 2)));
        self::assertSame(self::balance(1, 1, 2000, 40), $replay->balances()['1:1']);
    }

    public function testTransferReversalRejectsConsumedArrivalAndCanRetryAfterDependentIssueIsReversed(): void
    {
        $replay = new StockFifoAccountingReplay([]);
        $replay->apply(self::line(1, 'receipt', 1, 1, 1000, 10));
        $replay->apply(self::line(2, 'receipt', 1, 1, 1000, 30));
        $replay->apply(self::line(3, 'transfer', 1, 1, 2000, to: 2));
        $replay->apply(self::line(4, 'issue', 2, 1, 500));
        $before = $replay->balances();
        $this->stockError('fifo_reversal_layer_consumed', fn () => $replay->apply(self::line(5, 'transfer', 2, 1, 2000, to: 1, original: 3)));
        self::assertSame($before, $replay->balances());
        self::assertSame(5, $replay->apply(self::line(6, 'receipt', 2, 1, 500, original: 4)));
        self::assertSame(40, $replay->apply(self::line(5, 'transfer', 2, 1, 2000, to: 1, original: 3)));
        self::assertSame(self::balance(1, 1, 2000, 40), $replay->balances()['1:1']);
        self::assertSame(self::balance(2, 1, 0, 0), $replay->balances()['2:1']);
    }

    public function testAssemblyCombinesAllComponentsAndMustBeReversedBeforeItsIssue(): void
    {
        $replay = new StockFifoAccountingReplay([self::balance(1, 1, 1000, 100)]);
        $replay->apply(self::line(1, 'receipt', 1, 2, 2000, 20, returns: []));
        $replay->apply(self::line(2, 'issue', 1, 1, 1000, document: 199));
        $replay->apply(self::line(3, 'issue', 1, 2, 2000, document: 199));
        self::assertSame(120, $replay->apply(self::line(4, 'receipt', 1, 3, 1000, 900, assembly: 199)));
        self::assertTrue($replay->usedEstimate(4));
        $this->stockError('fifo_assembly_cost_missing', fn () => $replay->apply(self::line(5, 'receipt', 1, 3, 1000, 900, assembly: 199)));
        $this->stockError('fifo_reversal_has_assembly', fn () => $replay->apply(self::line(6, 'receipt', 1, 2, 2000, original: 3)));
        self::assertSame(120, $replay->apply(self::line(7, 'issue', 1, 3, 1000, original: 4)));
        self::assertSame(20, $replay->apply(self::line(6, 'receipt', 1, 2, 2000, original: 3)));
        self::assertSame(100, $replay->apply(self::line(8, 'receipt', 1, 1, 1000, original: 2)));
    }

    public function testDifferentItemOrMissingSourceUsesAnExplicitAssessment(): void
    {
        $replay = new StockFifoAccountingReplay([
            self::balance(1, 1, 1000, 500),
            self::balance(1, 2, 1000, 900),
        ]);
        $replay->apply(self::line(1, 'issue', 1, 2, 1000));
        self::assertSame(700, $replay->apply(self::line(2, 'receipt', 1, 1, 1000, 700, returns: [999, 1])));
        self::assertTrue($replay->usedEstimate(2));
        self::assertSame(1200, $replay->apply(self::line(3, 'issue', 1, 1, 2000)));
    }

    public function testRejectsAnOverdrawBeforeChangingAnyPartOfThePool(): void
    {
        $replay = new StockFifoAccountingReplay([self::balance(1, 1, 3000, 100)]);
        $before = $replay->balances();
        $this->stockError('fifo_layer_shortage', fn () => $replay->apply(self::line(1, 'transfer', 1, 1, 3001, to: 2)));
        self::assertSame($before, $replay->balances());
        self::assertSame(100, $replay->apply(self::line(1, 'issue', 1, 1, 3000)));
        self::assertSame(self::balance(1, 1, 0, 0), $replay->balances()['1:1']);
    }

    public function testLargeDecimalValuationCannotOverflowDuringRounding(): void
    {
        $quantity = 99_999_999_999_999;
        $value = 99_999_999_999_999;
        $replay = new StockFifoAccountingReplay([self::balance(1, 1, $quantity, $value)]);
        self::assertSame(33_333_333_333_333, $replay->apply(self::line(1, 'issue', 1, 1, 33_333_333_333_333)));
        self::assertSame(66_666_666_666_666, $replay->apply(self::line(2, 'issue', 1, 1, 66_666_666_666_666)));
        self::assertSame(self::balance(1, 1, 0, 0), $replay->balances()['1:1']);
    }

    public function testLocationTransferDoesNotMoveAccountingLayers(): void
    {
        $replay = new StockFifoAccountingReplay([self::balance(1, 1, 1000, 500)]);
        self::assertSame(0, $replay->apply(self::line(1, 'transfer', 1, 1, 1000, to: 1)));
        self::assertSame(0, $replay->apply(self::line(2, 'transfer', 1, 1, 1000, to: 1, original: 1)));
        self::assertSame(self::balance(1, 1, 1000, 500), $replay->balances()['1:1']);
        self::assertSame([], $replay->allocations(1));
    }

    /** @param ?list<int> $returns @return array<string,mixed> */
    private static function line(
        int $id,
        string $type,
        int $warehouse,
        int $item,
        int $quantity,
        int $value = 0,
        ?int $to = null,
        ?int $original = null,
        ?array $returns = null,
        ?int $assembly = null,
        ?int $document = null,
    ): array {
        return [
            'id' => $id,
            'document_id' => $document ?? $id,
            'doc_type' => $type,
            'warehouse_id' => $warehouse,
            'warehouse_to_id' => $to,
            'stock_item_id' => $item,
            'quantity_t' => $quantity,
            'value_c' => $value,
            'original_line_id' => $original,
            'return_issue_line_ids' => $returns,
            'assembly_issue_document_id' => $assembly,
        ];
    }

    /** @return array{warehouse_id:int,stock_item_id:int,quantity_t:int,value_c:int} */
    private static function balance(int $warehouse, int $item, int $quantity, int $value): array
    {
        return ['warehouse_id' => $warehouse, 'stock_item_id' => $item, 'quantity_t' => $quantity, 'value_c' => $value];
    }

    private function stockError(string $expected, Closure $operation): void
    {
        try {
            $operation();
            self::fail('Skladový pohyb měl skončit chybou.');
        } catch (StockException $error) {
            self::assertSame($expected, $error->errorCode);
        }
    }
}
