<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting;

use MyInvoice\Service\Accounting\Assets\DepreciationContext;
use MyInvoice\Service\Accounting\Assets\Strategy\AccountingStraightLineStrategy;
use MyInvoice\Service\Accounting\Assets\Strategy\TaxStraightLineStrategy;
use MyInvoice\Service\Accounting\FirstAccountingPeriodBounds;
use MyInvoice\Service\Accounting\FiscalCalendar;
use PHPUnit\Framework\TestCase;

/**
 * Prodloužené první účetní období (§ 3 odst. 2 ZoÚ): firma vzniklá 10. 11. 2096 vede první
 * období do 31. 12. 2097 s labelem 2097 (rok konce = rok podaného přiznání).
 */
final class ProlongedFirstPeriodTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private static function periods(): array
    {
        return [
            ['fiscal_year' => 2097, 'starts_on' => '2096-11-10', 'ends_on' => '2097-12-31'],
            ['fiscal_year' => 2098, 'starts_on' => '2098-01-01', 'ends_on' => '2098-12-31'],
        ];
    }

    private static function calendar(): FiscalCalendar
    {
        return FiscalCalendar::forPeriods(self::periods())->withPeriods(self::periods());
    }

    public function testCompanyStaysCalendarYear(): void
    {
        self::assertFalse(FiscalCalendar::isFiscalYearShape('2096-11-10', '2097-12-31'));
        $cal = self::calendar();
        self::assertTrue($cal->isCalendar());
        self::assertSame(1, $cal->startMonth());
        self::assertTrue(FiscalCalendar::isLongerThanYear('2096-11-10', '2097-12-31'));
        self::assertFalse(FiscalCalendar::isLongerThanYear('2096-01-01', '2096-12-31'));
        self::assertFalse(FiscalCalendar::isLongerThanYear('2096-02-29', '2097-02-28'));
        self::assertTrue(FiscalCalendar::isLongerThanYear('2096-01-01', '2097-01-01'));
    }

    public function testDatesInsideProlongedPeriodMapToItsLabel(): void
    {
        $cal = self::calendar();
        self::assertSame(2097, $cal->fiscalYearOfDate('2096-11-10'));
        self::assertSame(2097, $cal->fiscalYearOfDate('2096-12-31'));
        self::assertSame(2097, $cal->fiscalYearOfDate('2097-06-30'));
        self::assertSame(2097, $cal->fiscalYearOfDate('2097-12-31'));
        self::assertSame(2098, $cal->fiscalYearOfDate('2098-01-01'));
        // Den před vznikem do prodlouženého období nepatří.
        self::assertSame(2096, $cal->fiscalYearOfDate('2096-11-09'));
    }

    public function testBoundsOfLabelAreRealBounds(): void
    {
        $cal = self::calendar();
        self::assertSame('2096-11-10', $cal->periodStart(2097));
        self::assertSame('2097-12-31', $cal->periodEnd(2097));
        self::assertSame('2098-01-01', $cal->periodStart(2098));
        self::assertSame('2098-12-31', $cal->periodEnd(2098));
        // Rok před prodlouženým obdobím se o ně zkracuje — automat nezaloží překryv.
        self::assertSame('2096-01-01', $cal->periodStart(2096));
        self::assertSame('2096-11-09', $cal->periodEnd(2096));
    }

    public function testMonthIndexesFollowProlongedPeriod(): void
    {
        $cal = self::calendar();
        $nov96 = 2096 * 12 + 10;
        $dec97 = 2097 * 12 + 11;
        self::assertSame($nov96, $cal->firstMonthIndex(2097));
        self::assertSame($dec97, $cal->lastMonthIndex(2097));
        self::assertSame(2097, $cal->fiscalYearOfMonthIndex($nov96));
        self::assertSame(2097, $cal->fiscalYearOfMonthIndex($dec97));
        self::assertSame(2098, $cal->fiscalYearOfMonthIndex($dec97 + 1));
        self::assertSame(2096, $cal->fiscalYearOfMonthIndex($nov96 - 1));
        self::assertSame($nov96 - 1, $cal->lastMonthIndex(2096));
        self::assertSame($dec97 + 1, $cal->firstMonthIndex(2098));
    }

    public function testNormalCompanyIsUnchanged(): void
    {
        $periods = [
            ['fiscal_year' => 2096, 'starts_on' => '2096-11-10', 'ends_on' => '2096-12-31'],
            ['fiscal_year' => 2097, 'starts_on' => '2097-01-01', 'ends_on' => '2097-12-31'],
        ];
        $cal = FiscalCalendar::calendar()->withPeriods($periods);
        self::assertSame([], $cal->extendedPeriods());
        self::assertSame(2096, $cal->fiscalYearOfDate('2096-12-31'));
        self::assertSame('2096-01-01', $cal->periodStart(2096));
        self::assertSame(2097 * 12, $cal->firstMonthIndex(2097));
    }

    /** Řádek s labelem počátku (převzatá historie) se nemapuje — zůstává dosavadní chování. */
    public function testLongPeriodLabelledByStartIsIgnored(): void
    {
        $cal = FiscalCalendar::calendar()->withPeriods([
            ['fiscal_year' => 2096, 'starts_on' => '2096-11-10', 'ends_on' => '2097-12-31'],
        ]);
        self::assertSame([], $cal->extendedPeriods());
        self::assertSame(2097, $cal->fiscalYearOfDate('2097-03-01'));
    }

    public function testFiscalYearCompanyProlongedPeriod(): void
    {
        // Hospodářský rok od července, vznik 10. 5. 2096 → první období do 30. 6. 2097, label 2096.
        $periods = [
            ['fiscal_year' => 2096, 'starts_on' => '2096-05-10', 'ends_on' => '2097-06-30'],
            ['fiscal_year' => 2097, 'starts_on' => '2097-07-01', 'ends_on' => '2098-06-30'],
        ];
        $cal = FiscalCalendar::forPeriods($periods)->withPeriods($periods);
        self::assertSame(7, $cal->startMonth());
        self::assertSame(2096, $cal->fiscalYearOfDate('2096-05-10'));
        self::assertSame(2096, $cal->fiscalYearOfDate('2097-06-30'));
        self::assertSame(2097, $cal->fiscalYearOfDate('2097-07-01'));
        self::assertSame('2096-05-10', $cal->periodStart(2096));
        self::assertSame('2097-06-30', $cal->periodEnd(2096));
        self::assertSame('2096-05-09', $cal->periodEnd(2095));
    }

    public function testAllowedEndsForCalendarYear(): void
    {
        $cal = FiscalCalendar::calendar();
        self::assertSame([
            ['ends_on' => '2096-12-31', 'fiscal_year' => 2096, 'prolonged' => false],
            ['ends_on' => '2097-12-31', 'fiscal_year' => 2097, 'prolonged' => true],
        ], FirstAccountingPeriodBounds::allowedEnds($cal, '2096-11-10'));
        self::assertTrue(FirstAccountingPeriodBounds::mayProlong($cal, '2096-10-01'));
        self::assertFalse(FirstAccountingPeriodBounds::mayProlong($cal, '2096-09-30'));
        self::assertSame(
            [['ends_on' => '2096-12-31', 'fiscal_year' => 2096, 'prolonged' => false]],
            FirstAccountingPeriodBounds::allowedEnds($cal, '2096-09-30'),
        );
        self::assertSame(2097, FirstAccountingPeriodBounds::labelFor($cal, '2096-11-10', '2097-12-31'));
        self::assertSame(2096, FirstAccountingPeriodBounds::labelFor($cal, '2096-11-10', '2096-12-31'));
        self::assertNull(FirstAccountingPeriodBounds::labelFor($cal, '2096-09-30', '2097-12-31'));
        self::assertNull(FirstAccountingPeriodBounds::labelFor($cal, '2096-11-10', '2097-06-30'));
        self::assertNull(FirstAccountingPeriodBounds::labelFor($cal, '2096-11-10', '2098-12-31'));
        // Kalendář s už prodlouženým obdobím nabízí stejné konce (počítá z pravidelných roků).
        self::assertSame(2097, FirstAccountingPeriodBounds::labelFor(self::calendar(), '2096-11-10', '2097-12-31'));
        self::assertSame(2096, FirstAccountingPeriodBounds::labelFor(self::calendar(), '2096-11-10', '2096-12-31'));
    }

    public function testAllowedEndsForFiscalYear(): void
    {
        $cal = new FiscalCalendar(7);
        self::assertSame([
            ['ends_on' => '2096-06-30', 'fiscal_year' => 2095, 'prolonged' => false],
            ['ends_on' => '2097-06-30', 'fiscal_year' => 2096, 'prolonged' => true],
        ], FirstAccountingPeriodBounds::allowedEnds($cal, '2096-04-01'));
        self::assertFalse(FirstAccountingPeriodBounds::mayProlong($cal, '2096-03-31'));
    }

    /** Majetek zařazený 20. 11. 2096 má první daňový odpis v roce 2097 a za celé období jediný roční. */
    public function testTaxDepreciationOneAnnualForProlongedPeriod(): void
    {
        $rows = (new TaxStraightLineStrategy())->plan($this->ctx(self::calendar()));
        self::assertSame(2097, $rows[0]['fiscal_year']);
        self::assertSame(2098, $rows[1]['fiscal_year']);
        self::assertSame(20000.0, (float) $rows[0]['full_amount']);
        self::assertSame(40000.0, (float) $rows[1]['full_amount']);
        self::assertCount(1, array_filter($rows, static fn (array $r): bool => $r['fiscal_year'] === 2097));

        // Bez prodlouženého období by první odpis padl do roku 2096 (kontrola, že test něco hlídá).
        $plain = (new TaxStraightLineStrategy())->plan($this->ctx(FiscalCalendar::calendar()));
        self::assertSame(2096, $plain[0]['fiscal_year']);
    }

    /** Účetní odpisy běží po měsících — prodloužené období nese všechny své měsíce. */
    public function testAccountingDepreciationCoversRealMonths(): void
    {
        $rows = (new AccountingStraightLineStrategy())->plan($this->ctx(self::calendar(), 36));
        self::assertSame(2097, $rows[0]['fiscal_year']);
        // Prosinec 2096 až prosinec 2097 = 13 měsíců (odpis od měsíce po zařazení).
        self::assertSame(13, $rows[0]['months_count']);
        self::assertSame(2098, $rows[1]['fiscal_year']);
        self::assertSame(12, $rows[1]['months_count']);
    }

    private function ctx(FiscalCalendar $calendar, ?int $usefulLife = null): DepreciationContext
    {
        return new DepreciationContext(
            inputPrice: 100000.0,
            taxGroup: 1,
            firstYearIncrease: 'none',
            isFirstOwner: false,
            isM1Vehicle: false,
            m1LimitException: false,
            putIntoUseDate: '2096-11-20',
            disposalDate: null,
            accUsefulLifeMonths: $usefulLife,
            accResidualValue: 0.0,
            openingTaxYears: 0,
            openingTaxAmount: 0.0,
            openingAccMonths: 0,
            openingAccAmount: 0.0,
            calendar: $calendar,
        );
    }
}
