<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\FiscalCalendar;
use PHPUnit\Framework\TestCase;

/**
 * FiscalCalendar — mapování datum ↔ label období pro kalendářní i hospodářský rok.
 * Kalendářní default musí být shodné s dřívějším substr($date, 0, 4).
 */
final class FiscalCalendarTest extends TestCase
{
    public function testCalendarIsIdentityToSubstr(): void
    {
        $cal = FiscalCalendar::calendar();
        $this->assertTrue($cal->isCalendar());
        foreach (['2023-01-01', '2024-06-15', '2025-12-31', '2026-02-28'] as $date) {
            $this->assertSame((int) substr($date, 0, 4), $cal->fiscalYearOfDate($date), $date);
        }
    }

    public function testCalendarMonthIndexMatchesLegacy(): void
    {
        $cal = FiscalCalendar::calendar();
        // monthIndex = year*12 + (month-1); legacy year = intdiv(monthIndex, 12)
        for ($y = 2024; $y <= 2026; $y++) {
            for ($m = 1; $m <= 12; $m++) {
                $idx = $y * 12 + ($m - 1);
                $this->assertSame(intdiv($idx, 12), $cal->fiscalYearOfMonthIndex($idx));
            }
            $this->assertSame($y * 12 + 11, $cal->lastMonthIndex($y));
            $this->assertSame($y * 12, $cal->firstMonthIndex($y));
        }
        $this->assertSame('2025-01-01', $cal->periodStart(2025));
        $this->assertSame('2025-12-31', $cal->periodEnd(2025));
    }

    public function testFiscalYearJulyToJune(): void
    {
        // Hospodářský rok 1. 7. – 30. 6., label = rok počátku (§21a, konvence F4).
        $cal = FiscalCalendar::fromPeriodStart('2025-07-01');
        $this->assertFalse($cal->isCalendar());
        $this->assertSame(7, $cal->startMonth());

        // Datumy v období 2025-07-01 .. 2026-06-30 → label 2025.
        $this->assertSame(2025, $cal->fiscalYearOfDate('2025-07-01'));
        $this->assertSame(2025, $cal->fiscalYearOfDate('2025-09-15'));
        $this->assertSame(2025, $cal->fiscalYearOfDate('2026-06-30'));
        // Následující období začíná 2026-07-01 → label 2026.
        $this->assertSame(2026, $cal->fiscalYearOfDate('2026-07-01'));
        // Před obdobím: 2025-06-30 spadá do předchozího období (label 2024).
        $this->assertSame(2024, $cal->fiscalYearOfDate('2025-06-30'));

        // Hranice období.
        $this->assertSame('2025-07-01', $cal->periodStart(2025));
        $this->assertSame('2026-06-30', $cal->periodEnd(2025));
        $this->assertSame('2026-07-01', $cal->periodStart(2026));
        $this->assertSame('2027-06-30', $cal->periodEnd(2026));
    }

    public function testFiscalMonthBucketing(): void
    {
        $cal = FiscalCalendar::fromPeriodStart('2025-07-01');
        // červen 2026 (měsíc 6) patří do období 2025; červenec 2026 (měsíc 7) do 2026.
        $juneIdx = 2026 * 12 + (6 - 1);
        $julyIdx = 2026 * 12 + (7 - 1);
        $this->assertSame(2025, $cal->fiscalYearOfMonthIndex($juneIdx));
        $this->assertSame(2026, $cal->fiscalYearOfMonthIndex($julyIdx));
        // první/poslední měsíc období 2025 = červenec 2025 .. červen 2026.
        $this->assertSame(2025 * 12 + 6, $cal->firstMonthIndex(2025));
        $this->assertSame(2026 * 12 + 5, $cal->lastMonthIndex(2025));
        // spojitost: lastMonthIndex(fy) + 1 == firstMonthIndex(fy+1)
        $this->assertSame($cal->firstMonthIndex(2026), $cal->lastMonthIndex(2025) + 1);
    }

    public function testReturnToCalendarYearKeepsFiscalHistory(): void
    {
        $periods = [
            ['fiscal_year' => 2024, 'starts_on' => '2024-07-01', 'ends_on' => '2025-06-30'],
            ['fiscal_year' => 2025, 'starts_on' => '2025-07-01', 'ends_on' => '2025-12-31'],
            ['fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'],
        ];
        $cal = FiscalCalendar::fromPeriods($periods, static fn (): int => 7);

        self::assertTrue($cal->isCalendar());
        foreach ([2023 => ['2023-07-01', '2024-06-30'], 2024 => ['2024-07-01', '2025-06-30'],
            2025 => ['2025-07-01', '2025-12-31'], 2026 => ['2026-01-01', '2026-12-31'], 2027 => ['2027-01-01', '2027-12-31']] as $year => $bounds) {
            self::assertSame($bounds, [$cal->periodStart($year), $cal->periodEnd($year)], (string) $year);
            self::assertSame([$year, $year], array_map($cal->fiscalYearOfDate(...), $bounds));
            self::assertSame($cal->lastMonthIndex($year) + 1, $cal->firstMonthIndex($year + 1));
            self::assertSame($year, $cal->fiscalYearOfMonthIndex($cal->firstMonthIndex($year)));
            self::assertSame($year, $cal->fiscalYearOfMonthIndex($cal->lastMonthIndex($year)));
            self::assertSame($bounds, [$cal->base()->periodStart($year), $cal->base()->periodEnd($year)]);
        }
        self::assertSame([false, true, false], array_map($cal->isTransitional(...), [2024, 2025, 2026]));
    }

    /** Po návratu je režim kalendářní, historie firmy ale ne. */
    public function testCompanyAfterReturnIsNotAlwaysCalendar(): void
    {
        $returned = FiscalCalendar::fromPeriods([
            ['fiscal_year' => 2024, 'starts_on' => '2024-07-01', 'ends_on' => '2025-06-30'],
            ['fiscal_year' => 2025, 'starts_on' => '2025-07-01', 'ends_on' => '2025-12-31'],
        ], static fn (): int => 7);
        self::assertSame([true, false, '2025-12-31'], [$returned->isCalendar(), $returned->isAlwaysCalendar(), $returned->returnedOn()]);
        self::assertSame([[7, false], [7, false], [1, true]],
            array_map(static fn (int $y): array => [$returned->startMonthOf($y), $returned->usesCalendarYear($y)], [2024, 2025, 2026]));
        self::assertSame([true, true, '', 1], [($c = FiscalCalendar::calendar())->isAlwaysCalendar(), $c->usesCalendarYear(2020), $c->returnedOn(), $c->startMonthOf(2020)]);
        self::assertSame([false, false, '', 7], [($f = new FiscalCalendar(7))->isAlwaysCalendar(), $f->usesCalendarYear(2020), $f->returnedOn(), $f->startMonthOf(2020)]);
    }

    /** Bez přechodného období po hospodářském roce platí dosavadní určení režimu. */
    public function testFirmsWithoutReturnKeepTheirCalendar(): void
    {
        $never = static fn (): int => throw new \LogicException('Nastavení se číst nemá.');
        $fiscal = ['fiscal_year' => 2024, 'starts_on' => '2024-07-01', 'ends_on' => '2025-06-30'];
        self::assertEquals(new FiscalCalendar(7), FiscalCalendar::fromPeriods([$fiscal], $never));
        $next = ['fiscal_year' => 2025, 'starts_on' => '2025-07-01', 'ends_on' => '2026-06-30'];
        self::assertEquals(new FiscalCalendar(7), FiscalCalendar::fromPeriods([$next, $fiscal], $never));

        $short = ['fiscal_year' => 2025, 'starts_on' => '2025-03-10', 'ends_on' => '2025-12-31'];
        $year = ['fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'];
        self::assertEquals(FiscalCalendar::calendar(), FiscalCalendar::fromPeriods([$short, $year], static fn (): int => 1));
        self::assertEquals(FiscalCalendar::calendar(), FiscalCalendar::fromPeriods([], static fn (): int => 1));
        self::assertEquals(new FiscalCalendar(8), FiscalCalendar::fromPeriods([$short], static fn (): int => 8));
    }
}
