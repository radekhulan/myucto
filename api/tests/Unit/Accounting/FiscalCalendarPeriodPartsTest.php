<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Tax\Return\TaxLossAllocationPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Období, která začínají v témže roce: změna účetního roku a vstup do likvidace. Hranice jsou zadané ručně. */
final class FiscalCalendarPeriodPartsTest extends TestCase
{
    public function testKeyKeepsYearsUntouchedAndSortsPartsBetweenThem(): void
    {
        self::assertSame([2026, 1, 20260, '2026'], [FiscalPeriodKey::year(2026), FiscalPeriodKey::part(2026), FiscalPeriodKey::ordinal(2026), FiscalPeriodKey::label(2026)]);
        self::assertSame([2026, 2, 20262, '2026/2'], [FiscalPeriodKey::year(20262), FiscalPeriodKey::part(20262), FiscalPeriodKey::ordinal(20262), FiscalPeriodKey::label(20262)]);
        $keys = [2027, 20263, 2025, 20262, 2026];
        usort($keys, FiscalPeriodKey::compare(...));
        self::assertSame([2025, 2026, 20262, 20263, 2027], $keys);
        self::assertFalse(FiscalPeriodKey::isValid(20261, 2000, 2200), 'První období nese vždy samotný rok.');
        self::assertFalse(FiscalPeriodKey::isValid(20260, 2000, 2200));
        self::assertTrue(FiscalPeriodKey::isValid(20262, 2000, 2200));
        self::assertFalse(FiscalPeriodKey::isValid(23002, 2000, 2200));
    }

    /** @return iterable<string, array{list<array{int,string,string}>, list<int>, int}> */
    public static function histories(): iterable
    {
        yield 'kalendářní na hospodářský, zkrácené' => [[[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'],
            [2026, '2026-01-01', '2026-06-30'], [20262, '2026-07-01', '2027-06-30'], [2027, '2027-07-01', '2028-06-30']], [2026], 7];
        yield 'kalendářní na hospodářský, 18 měsíců' => [[[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-12-31'],
            [2026, '2026-01-01', '2027-06-30'], [2027, '2027-07-01', '2028-06-30']], [], 7];
        yield 'hospodářský na kalendářní, zkrácené' => [[[2023, '2023-07-01', '2024-06-30'], [2024, '2024-07-01', '2025-06-30'],
            [2025, '2025-07-01', '2025-12-31'], [2026, '2026-01-01', '2026-12-31']], [2025], 1];
        yield 'hospodářský na kalendářní, 18 měsíců' => [[[2023, '2023-07-01', '2024-06-30'], [2024, '2024-07-01', '2025-06-30'],
            [2025, '2025-07-01', '2026-12-31'], [2027, '2027-01-01', '2027-12-31']], [], 1];
        yield 'likvidace uprostřed kalendářního roku' => [[[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-03-31'],
            [20262, '2026-04-01', '2026-12-31'], [2027, '2027-01-01', '2027-12-31']], [], 1];
        yield 'likvidace uprostřed hospodářského roku' => [[[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2026-01-31'],
            [20252, '2026-02-01', '2026-06-30'], [2026, '2026-07-01', '2027-06-30']], [], 7];
        yield 'tři období v jednom roce' => [[[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-03-31'],
            [20262, '2026-04-01', '2026-08-31'], [20263, '2026-09-01', '2026-12-31'], [2027, '2027-01-01', '2027-12-31']], [], 1];
        yield 'na hospodářský a zpět' => [[[2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-06-30'],
            [20252, '2025-07-01', '2026-06-30'], [2026, '2026-07-01', '2026-12-31'], [2027, '2027-01-01', '2027-12-31']], [2025, 2026], 1];
        yield 'z hospodářského na kalendářní a zase zpět' => [[[2022, '2022-07-01', '2023-06-30'], [2023, '2023-07-01', '2023-12-31'],
            [2024, '2024-01-01', '2024-12-31'], [2025, '2025-01-01', '2025-09-30'], [20252, '2025-10-01', '2026-09-30'], [2026, '2026-10-01', '2027-09-30']], [2023, 2025], 10];
        yield 'likvidace k 1. lednu v hospodářském roce' => [[[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2025-12-31'],
            [20252, '2026-01-01', '2026-06-30'], [2026, '2026-07-01', '2027-06-30']], [], 7];
        yield 'jiný začátek hospodářského roku' => [[[2024, '2024-07-01', '2025-06-30'], [2025, '2025-07-01', '2026-06-30'],
            [2026, '2026-07-01', '2026-09-30'], [20262, '2026-10-01', '2027-09-30'], [2027, '2027-10-01', '2028-09-30']], [2026], 10];
        yield 'změna na hospodářský a likvidace v dalším roce' => [[[2025, '2025-01-01', '2025-12-31'], [2026, '2026-01-01', '2026-06-30'],
            [20262, '2026-07-01', '2027-06-30'], [2027, '2027-07-01', '2027-10-31'], [20272, '2027-11-01', '2028-06-30']], [2026], 7];
    }

    /** @param list<array{int,string,string}> $history @param list<int> $transitional */
    #[DataProvider('histories')]
    public function testEveryDayAndMonthBelongsToItsPeriod(array $history, array $transitional, int $startMonth): void
    {
        $calendar = FiscalCalendar::fromPeriods(array_map(static fn (array $p): array => ['fiscal_year' => $p[0], 'starts_on' => $p[1], 'ends_on' => $p[2]], $history), static fn (): int => 1);
        self::assertSame($startMonth, $calendar->startMonth());
        foreach ($history as $i => [$key, $starts, $ends]) {
            self::assertSame([$starts, $ends], [$calendar->periodStart($key), $calendar->periodEnd($key)], "Hranice $key");
            for ($day = new \DateTimeImmutable($starts), $end = new \DateTimeImmutable($ends); $day <= $end; $day = $day->modify('+1 day')) {
                self::assertSame($key, $calendar->fiscalYearOfDate($day->format('Y-m-d')), $day->format('Y-m-d'));
            }
            $month = static fn (string $d): int => (int) substr($d, 0, 4) * 12 + (int) substr($d, 5, 2) - 1;
            self::assertSame([$month($starts), $month($ends)], [$calendar->firstMonthIndex($key), $calendar->lastMonthIndex($key)], "Měsíce $key");
            for ($m = $month($starts); $m <= $month($ends); $m++) {
                self::assertSame($key, $calendar->fiscalYearOfMonthIndex($m));
            }
            self::assertSame(in_array($key, $transitional, true), $calendar->isTransitional($key), "Přechodné $key");
            if (isset($history[$i + 1])) {
                self::assertSame($history[$i + 1][0], $calendar->next($key));
                self::assertSame($key, $calendar->before($history[$i + 1][0]));
            }
        }
        $last = end($history);
        self::assertSame(FiscalPeriodKey::year($last[0]) + 1, $calendar->next($last[0]), 'Po poslední změně pokračuje obvyklé označení.');
        self::assertSame(FiscalPeriodKey::year($history[0][0]) - 1, $calendar->before($history[0][0]));
    }

    private static function calendar(string $history): FiscalCalendar
    {
        $periods = iterator_to_array(self::histories())[$history][0];
        return FiscalCalendar::fromPeriods(array_map(static fn (array $p): array => ['fiscal_year' => $p[0], 'starts_on' => $p[1], 'ends_on' => $p[2]], $periods), static fn (): int => 1);
    }

    /**
     * Páté zdaňovací období po vzniku ztráty (§ 34 odst. 1 ZDP) odpočítané ručně. Přechodné období a část roku před vstupem
     * do likvidace se nepočítají, období delší než rok ano.
     */
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2025, 2030])]
    #[TestWith(['kalendářní na hospodářský, 18 měsíců', 2025, 2030])]
    #[TestWith(['hospodářský na kalendářní, zkrácené', 2024, 2030])]
    #[TestWith(['hospodářský na kalendářní, zkrácené', 2025, 2030])]
    #[TestWith(['hospodářský na kalendářní, 18 měsíců', 2024, 2030])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2025, 2030])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2026, 2031])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 20262, 2031])]
    #[TestWith(['likvidace uprostřed hospodářského roku', 2024, 2029])]
    public function testFifthTaxPeriodAfterLoss(string $history, int $origin, int $expected): void
    {
        self::assertSame($expected, TaxLossAllocationPlan::lastForwardYear($origin, 5, self::calendar($history)));
    }

    /** Uplatnění 5 období vpřed a 2 zpět. V období, za které se jen podává přiznání, odečíst jde (pokyn GFŘ D-59), po uplynutí lhůty už ne. */
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2021, 2026, true])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2021, 20262, true])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2021, 2027, false])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2020, 2026, false])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2027, 2026, true])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2027, 2025, true])]
    #[TestWith(['kalendářní na hospodářský, zkrácené', 2027, 2024, false])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2021, 2026, true])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2021, 20262, true])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2020, 2026, false])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2026, 20262, true])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2028, 20262, true])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2028, 2026, true])]
    #[TestWith(['likvidace uprostřed kalendářního roku', 2028, 2025, false])]
    public function testLossCanBeDeductedWithinPeriod(string $history, int $origin, int $applied, bool $expected): void
    {
        self::assertSame($expected, TaxLossAllocationPlan::eligibleOrigin($origin, $applied, 5, 2, self::calendar($history)));
    }

    public function testShortenedFirstPeriodOfNewCompanyIsNotPeriodChange(): void
    {
        $calendar = FiscalCalendar::fromPeriods([['fiscal_year' => 2023, 'starts_on' => '2024-01-01', 'ends_on' => '2024-07-31'],
            ['fiscal_year' => 2024, 'starts_on' => '2024-08-01', 'ends_on' => '2025-07-31']], static fn (): int => 1);
        self::assertFalse($calendar->isTransitional(2023));
        self::assertSame(2023, $calendar->fiscalYearOfDate('2024-03-15'));
    }

    public function testMarkedFirstPeriodIsPeriodChange(): void
    {
        $periods = [['fiscal_year' => 2026, 'starts_on' => '2026-07-01', 'ends_on' => '2027-01-31', 'before_year_change' => 1],
            ['fiscal_year' => 2027, 'starts_on' => '2027-02-01', 'ends_on' => '2028-01-31']];
        $calendar = FiscalCalendar::fromPeriods($periods, static fn (): int => 1);
        self::assertTrue($calendar->isTransitional(2026));
        self::assertSame([7, 2], [$calendar->startMonthOf(2026), $calendar->startMonth()]);
        self::assertSame([2025, 2026, 2027], array_map($calendar->fiscalYearOfDate(...), ['2026-06-30', '2027-01-31', '2027-02-01']));
        unset($periods[0]['before_year_change']);
        self::assertFalse(FiscalCalendar::fromPeriods($periods, static fn (): int => 1)->isPeriodChange(2026));
    }

    public function testFreeKeyUsesNextPartOnlyWhenYearIsTaken(): void
    {
        self::assertSame(2026, FiscalCalendar::freeKey(2026, [2025]));
        self::assertSame(20262, FiscalCalendar::freeKey(2026, [2025, 2026]));
        self::assertSame(20263, FiscalCalendar::freeKey(2026, [2026, 20262]));
    }

    /** Starší hospodářské roky vedla firma jinde, první období v aplikaci už je přechodné. */
    #[TestWith(['2025-12-31', '2026-01-01', true])]
    #[TestWith(['2026-12-31', '2027-01-01', false])]
    public function testReturnToCalendarYearInFirstRecordedPeriod(string $ends, string $next, bool $transitional): void
    {
        $periods = [['fiscal_year' => 2025, 'starts_on' => '2025-07-01', 'ends_on' => $ends],
            ['fiscal_year' => (int) substr($next, 0, 4), 'starts_on' => $next, 'ends_on' => substr($next, 0, 4) . '-12-31']];
        $calendar = FiscalCalendar::fromPeriods($periods, static fn (): int => 7);
        self::assertTrue($calendar->isCalendar());
        self::assertTrue($calendar->isPeriodChange(2025));
        self::assertSame($transitional, $calendar->isTransitional(2025));
        self::assertSame(['2025-07-01', $ends], [$calendar->periodStart(2025), $calendar->periodEnd(2025)]);
        self::assertSame(2024, $calendar->fiscalYearOfDate('2025-06-30'));
        self::assertSame((int) substr($next, 0, 4), $calendar->next(2025));
        self::assertSame(2025, $calendar->fiscalYearOfDate($ends));

        // Příznak změny nezávisí na nastavení firmy ani na tom, jestli navazující rok ještě existuje.
        $periods[0]['before_year_change'] = 1;
        foreach ([$periods, [$periods[0]]] as $marked) {
            $calendar = FiscalCalendar::fromPeriods($marked, static fn (): int => 1);
            self::assertTrue($calendar->isPeriodChange(2025));
            self::assertSame(7, $calendar->startMonthOf(2025));
            self::assertSame(['2025-07-01', $ends], [$calendar->periodStart(2025), $calendar->periodEnd(2025)]);
        }
        unset($periods[0]['before_year_change']);

        // Nová firma s kalendářním rokem založená 1. 7. nic nemění.
        self::assertFalse(FiscalCalendar::fromPeriods($periods, static fn (): int => 1)->isPeriodChange(2025));
    }
}
