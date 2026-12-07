<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Accounting;

use MyInvoice\Service\Accounting\Reports\AverageEmployeesCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Průměrný přepočtený počet zaměstnanců podle metodiky ČSÚ ze syntetických podkladů mzdové
 * evidence: úvazky, dohody, mateřská a rodičovská, nástup v průběhu měsíce a převzaté měsíce.
 */
final class AverageEmployeesCalculatorTest extends TestCase
{
    public function testPartTimeIsWeightedAndAgreementsAreNotCounted(): void
    {
        $result = AverageEmployeesCalculator::compute(
            '2030-01-01',
            '2030-12-31',
            [
                self::employment(1),
                self::employment(2),
                self::employment(3, 'dpp'),
                self::employment(4, 'statutory_body'),
            ],
            [
                1 => [self::term('2020-01-01', 10_000)],
                2 => [self::term('2020-01-01', 5_000)],
                3 => [self::term('2020-01-01', 10_000)],
            ],
        );

        self::assertSame(1.5, $result['value']);
        self::assertSame('1.5000', $result['exact']);
        self::assertSame(2, $result['rounded']);
        self::assertCount(12, $result['monthly']);
        self::assertSame(2, $result['monthly'][0]['headcount']);
        $byId = array_column($result['employments'], null, 'id');
        self::assertFalse($byId[3]['counted']);
        self::assertSame(['relation_not_counted'], $byId[3]['notes']);
        self::assertFalse($byId[4]['counted']);
    }

    public function testStartDuringMonthCountsCalendarDays(): void
    {
        // Nástup 17. 6.: červen 14/30, červenec až prosinec plně → (14/30 + 6) / 12.
        $result = AverageEmployeesCalculator::compute(
            '2030-01-01',
            '2030-12-31',
            [self::employment(1, 'employment', '2030-06-17')],
            [1 => [self::term('2030-06-17', 10_000)]],
        );

        self::assertSame(number_format((14 / 30 + 6) / 12, 4, '.', ''), $result['exact']);
        self::assertSame(0.5, $result['value']);
    }

    public function testMaternityParentalAndLongUnpaidLeaveAreExcluded(): void
    {
        $result = AverageEmployeesCalculator::compute(
            '2030-01-01',
            '2030-12-31',
            [self::employment(1), self::employment(2), self::employment(3)],
            [],
            [
                1 => [['type' => 'ppm', 'from' => '2030-01-01', 'to' => '2030-06-30']],
                2 => [['type' => 'parental', 'from' => '2030-07-01', 'to' => '2030-12-31']],
                // Krátké neplacené volno se počítá, delší než 4 týdny ne.
                3 => [
                    ['type' => 'unpaid_leave', 'from' => '2030-02-02', 'to' => '2030-02-06'],
                    ['type' => 'unpaid_leave', 'from' => '2030-09-01', 'to' => '2030-10-31'],
                ],
            ],
        );

        self::assertSame(number_format((6 + 6 + 10) / 12, 4, '.', ''), $result['exact']);
        $byId = array_column($result['employments'], null, 'id');
        self::assertContains('maternity_or_parental_leave', $byId[1]['notes']);
        self::assertContains('long_unpaid_leave', $byId[3]['notes']);
        self::assertContains('no_terms_full_time', $byId[1]['notes']);
    }

    public function testTakeoverMonthsUseMonthlyReportsAndCarryLastStateForward(): void
    {
        // Leden až březen převzaté z hlášení, duben až červen bez mezd v MyÚčtu.
        // #1 v únoru v hlášení chybí; #2 je od února na rodičovské (0 dnů pojištění);
        // #3 dlouho nemocný se počítá; #4 v posledním hlášení (březen) chybí.
        $report = ['insurance_days' => 31, 'excluded_days' => 0, 'gross_minor' => 100];
        $parental = ['insurance_days' => 0, 'excluded_days' => 28, 'gross_minor' => 0];
        $sick = ['insurance_days' => 31, 'excluded_days' => 31, 'gross_minor' => 0];
        $result = AverageEmployeesCalculator::compute(
            '2030-01-01',
            '2030-06-30',
            [self::employment(1), self::employment(2), self::employment(3), self::employment(4)],
            [],
            [],
            [
                '2030-01' => [1 => $report, 2 => $report, 3 => $report, 4 => $report],
                '2030-02' => [2 => $parental, 3 => $sick, 4 => $report],
                '2030-03' => [1 => $report, 2 => $parental, 3 => $report],
            ],
        );

        $fte = array_column($result['monthly'], 'fte', 'month');
        self::assertSame(['2030-01' => 4.0, '2030-02' => 2.0, '2030-03' => 2.0, '2030-04' => 2.0, '2030-05' => 2.0, '2030-06' => 2.0], $fte);
        $sources = array_column($result['monthly'], 'source', 'month');
        self::assertSame('takeover', $sources['2030-03']);
        self::assertSame('carried', $sources['2030-04']);
        self::assertSame('2030-03', $result['monthly'][3]['reference_month']);
        self::assertSame(2.3, $result['value']);
        $byId = array_column($result['employments'], null, 'id');
        self::assertContains('not_in_takeover_report', $byId[1]['notes']);
        self::assertContains('carried_parental_leave', $byId[2]['notes']);
        self::assertContains('takeover_long_absence_review', $byId[3]['notes']);
        self::assertContains('carried_not_reported', $byId[4]['notes']);
    }

    public function testNativePayrollMonthEndsCarryForward(): void
    {
        $parental = ['insurance_days' => 0, 'excluded_days' => 31, 'gross_minor' => 0];
        $result = AverageEmployeesCalculator::compute(
            '2030-01-01',
            '2030-03-31',
            [self::employment(1)],
            [],
            [],
            ['2030-01' => [1 => $parental]],
            ['2030-02'],
        );

        $sources = array_column($result['monthly'], 'source', 'month');
        self::assertSame(['2030-01' => 'takeover', '2030-02' => 'payroll', '2030-03' => 'employment'], $sources);
        self::assertSame(['2030-01' => 0.0, '2030-02' => 1.0, '2030-03' => 1.0], array_column($result['monthly'], 'fte', 'month'));
    }

    public function testShortPeriodAveragesOverItsMonths(): void
    {
        // Účetní období od 1. 7.: průměr se počítá za měsíce období, ne za celý rok.
        $result = AverageEmployeesCalculator::compute('2030-07-01', '2030-12-31', [self::employment(1)]);

        self::assertSame(6, $result['months']);
        self::assertSame(1.0, $result['value']);
    }

    public function testRoundingForTaxReturn(): void
    {
        self::assertSame(0, AverageEmployeesCalculator::roundForReturn(0.4));
        self::assertSame(1, AverageEmployeesCalculator::roundForReturn(0.5));
        self::assertSame(10, AverageEmployeesCalculator::roundForReturn('10.4'));
        self::assertSame(0, AverageEmployeesCalculator::roundForReturn(-1));
    }

    /** @return array{id:int,code:string,relation_type:string,status:string,start:?string,end:?string} */
    private static function employment(int $id, string $relation = 'employment', string $start = '2020-01-01', ?string $end = null): array
    {
        return ['id' => $id, 'code' => 'ZAM-' . $id, 'relation_type' => $relation, 'status' => 'active', 'start' => $start, 'end' => $end];
    }

    /** @return array{from:string,to:?string,workload_basis_points:int} */
    private static function term(string $from, int $points): array
    {
        return ['from' => $from, 'to' => null, 'workload_basis_points' => $points];
    }
}
