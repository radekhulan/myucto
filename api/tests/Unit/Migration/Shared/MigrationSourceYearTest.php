<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Migration\Shared;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Migration\Pohoda\PohodaPostingDates;
use MyInvoice\Service\Migration\Shared\FiscalYearMismatchException;
use MyInvoice\Service\Migration\Shared\MigrationPeriods;
use PHPUnit\Framework\TestCase;

/**
 * Jeden účetní rok zdroje musí padnout do jednoho účetního roku firmy — jinak se převod
 * zastaví a navrhne začátek účetního roku podle zdroje.
 */
final class MigrationSourceYearTest extends TestCase
{
    public function testFiscalSourceFitsFiscalCompany(): void
    {
        MigrationPeriods::assertSourceYear(new FiscalCalendar(8), ['2024-08-01', '2024-12-31', '2025-07-31'], '2024');
        $this->addToAssertionCount(1);
    }

    public function testCalendarSourceFitsCalendarCompany(): void
    {
        MigrationPeriods::assertSourceYear(FiscalCalendar::calendar(), ['2025-01-01 00:00:00', '2025-12-31'], '2025');
        $this->addToAssertionCount(1);
    }

    public function testFiscalSourceIntoCalendarCompanyStopsWithAugustSuggestion(): void
    {
        try {
            MigrationPeriods::assertSourceYear(FiscalCalendar::calendar(), ['2024-08-01', '2025-03-01', '2025-07-31'], '2024/2025');
            self::fail('Hospodářský rok zdroje se nesmí rozdělit do dvou kalendářních let.');
        } catch (FiscalYearMismatchException $e) {
            self::assertSame(8, $e->suggestedStartMonth);
            self::assertStringContainsString('srpen', $e->getMessage());
        }
    }

    public function testCalendarSourceIntoFiscalCompanyStopsWithJanuarySuggestion(): void
    {
        try {
            MigrationPeriods::assertSourceYear(new FiscalCalendar(8), ['2025-01-02', '2025-09-30'], '2025');
            self::fail('Kalendářní rok zdroje se nesmí rozdělit do dvou hospodářských let.');
        } catch (FiscalYearMismatchException $e) {
            self::assertSame(1, $e->suggestedStartMonth);
        }
    }

    public function testInvalidAndEmptyDatesAreIgnored(): void
    {
        MigrationPeriods::assertSourceYear(FiscalCalendar::calendar(), ['', 'n/a', '2025-05-05'], '2025');
        MigrationPeriods::assertSourceYear(FiscalCalendar::calendar(), [], '2025');
        $this->addToAssertionCount(2);
    }

    public function testBoundsFollowCalendar(): void
    {
        self::assertSame(['2025-08-01', '2026-07-31'], MigrationPeriods::bounds(new FiscalCalendar(8), 2025));
        self::assertSame(['2025-01-01', '2025-12-31'], MigrationPeriods::calendarYear(2025));
    }

    /** Období 2026 (1-6/2026), 2026/2 (7/2026-6/2027) a navazující roky: zastaví se rok se dvěma obdobími a rok hned po něm. */
    public function testYearWithTwoPeriodsStops(): void
    {
        $company = FiscalCalendar::fromPeriods([
            ['fiscal_year' => 2024, 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31'],
            ['fiscal_year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31'],
            ['fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'],
            ['fiscal_year' => 20262, 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30'],
        ], static fn (): int => 1);
        $stops = [];
        foreach ([2024, 2025, 2026, 20262, 2027, 2028] as $year) {
            try {
                MigrationPeriods::assertSinglePeriodYear($company, $year);
            } catch (FiscalYearMismatchException) {
                $stops[] = $year;
            }
        }
        self::assertSame([2026, 20262, 2027], $stops);
        foreach ([FiscalCalendar::calendar(), new FiscalCalendar(8)] as $regular) {
            MigrationPeriods::assertSinglePeriodYear($regular, 2026);
        }
    }

    /** Agenda POHODY 2026/2: účetní datum 5. 7. 2027 patří do převáděného navazujícího roku 2027 a nesmí se posunout. */
    public function testPohodaPostingDateAfterSecondPeriodOfYearStays(): void
    {
        $company = FiscalCalendar::fromPeriods([
            ['fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'],
            ['fiscal_year' => 20262, 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30'],
        ], static fn (): int => 1);
        self::assertFalse((new PohodaPostingDates($company, 20262))->needsCorrection('2027-07-05', '2027-06-28'));
        self::assertTrue((new PohodaPostingDates($company, 20262, [2027]))->needsCorrection('2027-07-05', '2027-06-28'));
        self::assertTrue((new PohodaPostingDates($company, 20262))->needsCorrection('2026-06-28', '2026-07-05'));
    }
}
