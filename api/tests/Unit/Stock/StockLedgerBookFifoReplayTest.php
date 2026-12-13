<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Stock;

use MyInvoice\Service\Stock\StockLedgerReplay;
use MyInvoice\Service\Stock\StockValuationMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class StockLedgerBookFifoReplayTest extends TestCase
{
    public function testOfficialIssueUsesStoredPriceButLegacyIssueReplaysMovingAverage(): void
    {
        $line = ['qty' => '12.000', 'value_total' => '1280.00', 'direction' => -1, 'status' => 'posted'];
        $fifo = StockLedgerReplay::advance(20_000, 240_000, $line + ['uses_book_fifo' => true]);
        $legacy = StockLedgerReplay::advance(20_000, 240_000, $line);
        self::assertSame(8_000, $fifo['qtyT']);
        self::assertSame(112_000, $fifo['valueC']);
        self::assertSame(96_000, $legacy['valueC']);
    }

    public function testOfficialReplaySkipsBothSidesOfReversalWithoutAnIntermediateShortage(): void
    {
        $original = ['qty' => '12.000', 'value_total' => '1280.00', 'direction' => -1, 'status' => 'reversed', 'uses_book_fifo' => true];
        $counterpart = ['qty' => '12.000', 'value_total' => '1280.00', 'direction' => 1, 'status' => 'posted',
            'is_reversal' => true, 'uses_book_fifo' => true];
        $state = StockLedgerReplay::advance(1000, 900, $original);
        $restored = StockLedgerReplay::advance($state['qtyT'], $state['valueC'], $counterpart);
        self::assertSame(1000, $restored['qtyT']);
        self::assertSame(900, $restored['valueC']);
    }

    public function testValuationMetadataDistinguishesHistoricalMixedAndFifoPeriods(): void
    {
        self::assertSame(['method' => 'weighted_average', 'fifo_from' => null],
            StockValuationMethod::forDates('2026-03-01', '2026-02-28'));
        self::assertSame(['method' => 'fifo', 'fifo_from' => '2026-03-01'],
            StockValuationMethod::forDates('2026-03-01', '2026-03-01'));
        $mixed = StockValuationMethod::forDates('2026-03-01', '2026-05-01', '2026-02-28');
        self::assertSame(['method' => 'mixed', 'fifo_from' => '2026-03-01'], $mixed);
        self::assertSame('Účetní ocenění: vážený průměr, od 01.03.2026 FIFO', StockValuationMethod::exportLabel($mixed));
    }
}
