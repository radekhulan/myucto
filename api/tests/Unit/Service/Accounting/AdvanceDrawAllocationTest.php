<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting;

use MyInvoice\Service\Accounting\AdvanceDrawAllocation;
use PHPUnit\Framework\TestCase;

/**
 * Rozdělení částečného čerpání zálohy s DDKP po sazbách, sdílené vydanou i přijatou stranou.
 */
final class AdvanceDrawAllocationTest extends TestCase
{
    public function testPartialDrawIsSplitInRatioOfRemainingGross(): void
    {
        $rest = [
            1 => ['base' => 1000.00, 'gross' => 1210.00, 'rate' => 21.0],
            2 => ['base' => 500.00, 'gross' => 560.00, 'rate' => 12.0],
        ];
        $parts = AdvanceDrawAllocation::split($rest, 885.00);

        self::assertSame([1, 2], array_keys($parts));
        self::assertSame(605.00, $parts[1]['gross']);
        self::assertSame(500.00, $parts[1]['base']);
        self::assertSame(280.00, $parts[2]['gross'], 'Poslední sazba dostane rozdíl do zadané částky.');
        self::assertSame(250.00, $parts[2]['base']);
    }

    public function testExhaustingDrawTakesExactRemainderOfEveryGroup(): void
    {
        $rest = [
            7 => ['base' => 198.36, 'gross' => 240.01, 'rate' => 21.0],
            9 => ['base' => 10.01, 'gross' => 11.21, 'rate' => 12.0],
        ];
        $parts = AdvanceDrawAllocation::split($rest, 251.22);

        self::assertSame(['base' => 198.36, 'gross' => 240.01], $parts[7], 'Přesný zbytek, ne přepočet sazbou (198,36 × 1,21 = 240,02).');
        self::assertSame(['base' => 10.01, 'gross' => 11.21], $parts[9]);
    }

    public function testNetBasisDerivesGrossFromRate(): void
    {
        $parts = AdvanceDrawAllocation::split([3 => ['base' => 818.19, 'gross' => 990.01, 'rate' => 21.0]], 413.22, AdvanceDrawAllocation::BASIS_NET);

        self::assertSame(['base' => 413.22, 'gross' => 500.0], $parts[3]);
    }

    public function testNothingToSplit(): void
    {
        self::assertSame([], AdvanceDrawAllocation::split([], 100.0));
    }
}
