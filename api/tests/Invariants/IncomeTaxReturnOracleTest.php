<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Invariants;

use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\TaxLossAllocationPlan;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Výpočet přiznání DPPO a DPFO proti druhému, nezávislému výpočtu v celých haléřích.
 * Sazby a limity jsou opsané ze zákona, ne z {@see TaxConstants}: test tak zachytí i chybnou konstantu.
 */
final class IncomeTaxReturnOracleTest extends TestCase
{
    private const SEED = 20261228;
    private const CASES = 3000;

    /** 36násobek průměrné mzdy (§ 16 ZDP) a šestinásobek minimální mzdy (§ 35c odst. 4 ZDP). */
    private const PERSONAL = [
        2024 => ['threshold' => 1582812, 'bonus_income' => 113400],
        2025 => ['threshold' => 1676052, 'bonus_income' => 124800],
        2026 => ['threshold' => 1762812, 'bonus_income' => 134400],
    ];

    public function testCorporateReturnMatchesIndependentCalculation(): void
    {
        mt_srand(self::SEED);
        for ($case = 0; $case < self::CASES; $case++) {
            $year = mt_rand(2024, 2026);
            $result = self::cents(-200000000, 900000000);
            $up = $down = [];
            foreach (array_slice([20, 30, 40, 61, 62], 0, mt_rand(0, 5)) as $line) {
                $up[$line] = self::cents(1, 30000000);
            }
            foreach (array_slice([100, 110, 111, 112, 140, 160, 161, 162], 0, mt_rand(0, 8)) as $line) {
                $down[$line] = self::cents(1, 20000000);
            }
            $loss = self::sometimes(400000000);
            $research = self::sometimes(50000000);
            $gifts = array_map(static fn (): int => self::cents(100, 60000000), array_fill(0, mt_rand(0, 3), 0));
            $disabled = mt_rand(0, 3) === 0 ? mt_rand(1, 400) : 0;
            $severe = mt_rand(0, 5) === 0 ? mt_rand(1, 200) : 0;
            $advances = self::sometimes(100000000);

            $base = self::kc($result) + array_sum(array_map(self::kc(...), $up)) - array_sum(array_map(self::kc(...), $down));
            $afterLoss = $base - ($base > 0 ? min(self::kc($loss), $base) : 0);
            $afterResearch = $afterLoss - min(self::kc($research), max(0, $afterLoss));
            $eligible = self::kc(array_sum(array_filter($gifts, static fn (int $gift): bool => $gift >= 200000)));
            $gift = min($eligible, intdiv(max(0, $afterResearch) * 30, 100));
            $gross = intdiv(max(0, $afterResearch - $gift), 1000) * 210;
            $tax = $gross - min($gross, $disabled * 180 + $severe * 600);
            [$regime, $instalment] = match (true) {
                $tax <= 30000 => ['none', 0],
                $tax <= 150000 => ['semiannual', self::ceilHundred($tax * 40)],
                default => ['quarterly', self::ceilHundred($tax * 25)],
            };

            $actual = (new DppoReturnCalculator())->compute([
                'vh' => $result / 100, 'period' => ['starts_on' => "{$year}-01-01", 'ends_on' => "{$year}-12-31"],
            ], [
                'manual_increase_items' => self::items($up), 'manual_decrease_items' => self::items($down),
                'loss_carryforward' => $loss / 100, 'rnd_deduction' => $research / 100, 'donation_items' => self::items($gifts, false),
                'disabled_employees_avg' => $disabled / 100, 'disabled_employees_severe_avg' => $severe / 100, 'tax_paid_advances' => $advances / 100,
            ], TaxConstants::forYear($year));

            $message = "případ {$case}, rok {$year}";
            self::assertEquals($base, $actual['summary']['base'], $message . ': ř. 200');
            self::assertEquals($gift, $actual['summary']['donation_applied'], $message . ': ř. 260');
            self::assertEquals($gross, $actual['summary']['tax_gross'], $message . ': ř. 290');
            self::assertEquals($tax, $actual['tax'], $message . ': ř. 340');
            self::assertEquals(($tax <= 200 ? 0 : $tax) - self::kc($advances), $actual['balance_due'], $message . ': doplatek');
            self::assertSame($regime, $actual['next_advances']['regime'], $message);
            self::assertEquals($instalment, $actual['next_advances']['amount'], $message . ': záloha');
        }
    }

    public function testPersonalReturnMatchesIndependentCalculation(): void
    {
        mt_srand(self::SEED);
        for ($case = 0; $case < self::CASES; $case++) {
            $year = array_rand(self::PERSONAL);
            ['threshold' => $threshold, 'bonus_income' => $bonusIncome] = self::PERSONAL[$year];
            $wage = self::sometimes(250000000);
            $withholding = $wage > 0 ? self::cents(0, intdiv($wage, 5)) : 0;
            $income = self::sometimes(400000000);
            $actualExpenses = mt_rand(0, 1) === 1;
            $rate = [30, 40, 60, 80][mt_rand(0, 3)];
            $spent = $actualExpenses ? self::cents(0, 300000000) : min(intdiv($income * $rate + 50, 100), [30 => 60000000, 40 => 80000000, 60 => 120000000, 80 => 160000000][$rate]);
            $capital = self::sometimes(20000000);
            $rent = self::sometimes(50000000);
            $rentExpenses = $rent > 0 ? self::cents(0, 60000000) : 0;
            $loss = self::sometimes(100000000);
            $mortgage = self::sometimes(25000000);
            $pension = self::sometimes(6000000);
            $gift = self::sometimes(30000000);
            $children = mt_rand(0, 4);
            $spouse = mt_rand(0, 3) === 0;
            $advances = self::sometimes(30000000);

            $other = self::kc($income) - self::kc($spent) + self::kc($capital) + self::kc($rent) - self::kc($rentExpenses);
            $total = self::kc($wage) + max(0, $other);
            $afterLoss = $total - min(self::kc($loss), max(0, $other));
            $giftKc = self::kc($gift);
            $giftApplied = $giftKc >= 1000 || $giftKc * 50 > $total ? min($giftKc, intdiv($total * 30, 100)) : 0;
            $deductions = min(self::kc($mortgage), 150000) + min(self::kc($pension), 48000) + $giftApplied;
            $rounded = intdiv(max(0, $afterLoss - $deductions), 100) * 100;
            $taxCents = min($rounded, $threshold) * 15 + max(0, $rounded - $threshold) * 23;
            $afterCredits = max(0, intdiv($taxCents + 99, 100) - 30840 - ($spouse ? 24840 : 0));
            $childCredit = array_sum(array_slice([15204, 22320, 27840, 27840], 0, $children));
            $bonus = max(0, $childCredit - $afterCredits);
            if ($bonus < 100 || self::kc($wage) + self::kc($income) < $bonusIncome) {
                $bonus = 0;
            }
            $tax = max(0, $afterCredits - $childCredit) - $bonus;

            $actual = (new DpfoReturnCalculator())->compute([
                's7_income' => $income / 100, 's7_expenses' => $spent / 100,
                'expense_mode' => $actualExpenses ? 'actual' : 'pausal', 'expense_rate' => $rate,
            ], [
                's6_employment' => ['income' => $wage / 100, 'withholding' => $withholding / 100],
                's8_capital' => ['base' => $capital / 100],
                's9_rental' => ['income' => $rent / 100, 'expenses' => $rentExpenses / 100, 'expense_mode' => 'actual'],
                'loss_carryforward' => $loss / 100, 'tax_paid_advances' => $advances / 100,
            ], [
                'mortgage_interest' => $mortgage / 100, 'pension_contrib' => $pension / 100, 'donations' => $gift / 100,
                'children_count' => $children, 'spouse_credit' => $spouse,
            ], TaxConstants::forYear($year));

            $message = "případ {$case}, rok {$year}";
            $lines = array_column($actual['lines'], 'value', 'code');
            self::assertEquals($other, $lines['41'], $message . ': ř. 41');
            self::assertEquals($total, $lines['42'], $message . ': ř. 42');
            self::assertEquals($afterLoss, $lines['45'], $message . ': ř. 45');
            self::assertEquals($rounded, $lines['56'], $message . ': ř. 56');
            self::assertEquals(intdiv($taxCents + 99, 100), $lines['57'], $message . ': ř. 57');
            self::assertEquals($bonus, $lines['76'], $message . ': ř. 76');
            self::assertEquals(max(0, $tax), $actual['tax'], $message . ': ř. 74');
            self::assertEquals($tax - self::kc($withholding) - self::kc($advances), $lines['91'], $message . ': ř. 91');
        }
    }

    /**
     * Odečet ztráty (§ 34 odst. 1 ZDP) proti počítání skutečných zdaňovacích období: 5 následujících, 2 předcházející, zpětně
     * nejvýše 30 mil. Kč a jen ztráta za období skončené ode dne 30. 6. 2020. Krátké období před návratem na kalendářní rok se nepočítá.
     */
    public function testLossDeductionMatchesIndependentCountOfPeriods(): void
    {
        mt_srand(self::SEED);
        for ($case = 0; $case < self::CASES; $case++) {
            $month = mt_rand(1, 12);
            $switch = $month > 1 && mt_rand(0, 2) === 0 ? mt_rand(2017, 2027) : null;
            $periods = [];
            for ($label = 2014; $label <= 2030; $label++) {
                $business = $month > 1 && ($switch === null || $label < $switch);
                $start = $business || $label === $switch ? sprintf('%d-%02d-01', $label, $month) : "{$label}-01-01";
                $end = $business ? (new \DateTimeImmutable($start))->modify('+1 year -1 day')->format('Y-m-d') : "{$label}-12-31";
                $periods[$label] = ['end' => $end, 'taxable' => $label !== $switch];
            }
            $year = mt_rand(2016, 2028);
            $losses = [];
            foreach ((array) array_rand($periods, mt_rand(2, 6)) as $i => $origin) {
                $amount = self::cents(1, 5000000000);
                $applied = mt_rand(0, 1) === 0 ? 0 : self::cents(0, $amount);
                $losses[$origin] = ['id' => $i + 1, 'origin_year' => $origin, 'amount' => sprintf('%.2F', $amount / 100), 'applied' => sprintf('%.2F', $applied / 100),
                    'carried_back' => sprintf('%.2F', min($applied, 3000000000) / 100),
                    'carryback_excluded' => TaxLossAllocationPlan::carrybackExcluded($periods[$origin]['end'])];
            }
            ksort($losses);

            $expected = [];
            foreach ($losses as $origin => $loss) {
                if ($origin === $year || !$periods[$year]['taxable']) {
                    continue;
                }
                $between = array_filter($periods, static fn (array $p, int $label): bool => $p['taxable']
                    && ($origin < $year ? $label > $origin && $label <= $year : $label >= $year && $label < $origin), ARRAY_FILTER_USE_BOTH);
                $left = (int) round(((float) $loss['amount'] - (float) $loss['applied']) * 100);
                if ($origin > $year) {
                    $left = $periods[$origin]['end'] >= '2020-06-30' ? min($left, 3000000000 - (int) round((float) $loss['carried_back'] * 100)) : 0;
                }
                if (count($between) <= ($origin < $year ? 5 : 2) && $left > 0) {
                    $expected[$origin] = $left;
                }
            }
            $requested = self::cents(1, 8000000000);
            $rest = $requested;
            foreach ($expected as $origin => $left) {
                $expected[$origin] = min($left, $rest);
                $rest -= $expected[$origin];
            }

            $plan = TaxLossAllocationPlan::build(array_values($losses), $year, $requested / 100, 5, 2, 30000000, $switch);
            $actual = array_map(intval(...), array_column($plan['chunks'], 'amount_cents', 'origin_year'));
            self::assertSame(array_filter($expected), $actual, "případ {$case}, rok {$year}, začátek měsíce {$month}, návrat " . ($switch ?? 'žádný'));
        }
    }

    private static function cents(int $from, int $to): int
    {
        return mt_rand($from, $to);
    }

    private static function sometimes(int $max): int
    {
        return mt_rand(0, 2) === 0 ? 0 : mt_rand(1, $max);
    }

    /** Haléře na celé koruny, polovina od nuly. */
    private static function kc(int $cents): int
    {
        return $cents < 0 ? -intdiv(-$cents + 50, 100) : intdiv($cents + 50, 100);
    }

    /** Setiny koruny nahoru na celé stokoruny. */
    private static function ceilHundred(int $cents): int
    {
        return intdiv($cents + 9999, 10000) * 100;
    }

    /** @param array<int,int> $amounts @return list<array<string,mixed>> */
    private static function items(array $amounts, bool $lines = true): array
    {
        $out = [];
        foreach ($amounts as $line => $cents) {
            $out[] = ['text' => 'Položka ' . $line, 'amount' => $cents / 100] + ($lines ? ['line' => $line] : []);
        }

        return $out;
    }
}
