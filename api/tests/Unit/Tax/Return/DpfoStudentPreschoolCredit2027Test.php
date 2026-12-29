<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Payroll\IncomeTax\StudentTaxCredit;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Tax\DpfoCalculator;
use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\StudentPreschoolTaxCredits;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Přiznání DPFO a odhad daně za 2027: sleva na studenta (§ 35ba odst. 1 písm. f), § 35bc ZDP,
 * 4 020 Kč, dvanáctina za měsíc) a sleva za umístění dítěte (§ 35ba odst. 1 písm. g),
 * § 35bd ZDP, výdaje nejvýše do minimální mzdy 24 900 Kč na dítě), obojí ve znění zák.
 * č. 180/2026 Sb. Částky sdílí s ročním zúčtováním mezd (mzdový ruleset 2027).
 */
final class DpfoStudentPreschoolCredit2027Test extends TestCase
{
    /** @param array<string,mixed> $profile @return array<string,mixed> */
    private function compute(int $year, array $profile): array
    {
        return (new DpfoReturnCalculator())->compute(
            ['s7_income' => 750000, 's7_expenses' => 450000, 's7_base' => 300000, 'expense_mode' => 'pausal', 'expense_rate' => 60],
            [],
            $profile,
            TaxConstants::forYear($year),
        );
    }

    public function testStudentAmountComesFromPayrollRuleset(): void
    {
        $monthly = CzechPayrollRulesets::provider()
            ->forDate(PayrollRulesetDomain::IncomeTax, '2027-01-01')
            ->parameter(StudentTaxCredit::RULESET_KEY)->value;
        self::assertSame(33500, $monthly);
        self::assertSame(4020, TaxConstants::studentCreditAnnual(2027));
        self::assertNull(TaxConstants::studentCreditAnnual(2026));
        self::assertSame(3015.0, StudentPreschoolTaxCredits::student(2027, 9));
        self::assertSame(4020.0, StudentPreschoolTaxCredits::student(2027, 12, false), '§ 35ba odst. 2 neomezuje písm. f) podle rezidence.');
    }

    public function testStudentCreditLowersTax2027(): void
    {
        $without = $this->compute(2027, []);
        $with = $this->compute(2027, ['student_months' => 10]);
        // 15 % × 300 000 = 45 000 − 30 840 = 14 160; student 10 × 335 = 3 350.
        self::assertSame(14160.0, (float) $without['tax']);
        self::assertSame(3350.0, (float) $with['summary']['student_credit']);
        self::assertSame(10810.0, (float) $with['tax']);
        self::assertSame(34190.0, (float) $with['fields']['uhrn_slevy35ba']);
    }

    public function testPreschoolCreditCappedByMinimumWagePerChild(): void
    {
        $children = [
            ['first_name' => 'A', 'last_name' => 'B', 'preschool_expenses' => 30000.0, 'months' => []],
            ['first_name' => 'C', 'last_name' => 'B', 'preschool_expenses' => 8000.6, 'months' => []],
        ];
        // 24 900 (strop) + 8 000 (dolů na koruny) = 32 900.
        self::assertSame(32900.0, StudentPreschoolTaxCredits::preschool(2027, $children, TaxConstants::forYear(2027)));
        self::assertSame(0.0, StudentPreschoolTaxCredits::preschool(2026, $children, TaxConstants::forYear(2026)));

        $r = $this->compute(2027, ['children' => $children]);
        self::assertSame(32900.0, (float) $r['summary']['preschool_credit']);
        // Slevy § 35ba jdou před zvýhodnění a nejvýš do daně: 45 000 − 30 840 − 32 900 → 0.
        self::assertSame(0.0, (float) $r['fields']['da_slevy35ba']);
        self::assertNotEmpty(array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, '§ 35bd odst. 2')));
        self::assertNotEmpty(array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, '§ 35ba odst. 2')));
        $without = $this->compute(2027, ['student_months' => 12]);
        self::assertEmpty(array_filter($without['warnings'], static fn (string $w): bool => str_contains($w, '§ 35ba odst. 2')));
    }

    public function testCreditsIgnoredBefore2027WithWarning(): void
    {
        $r = $this->compute(2026, ['student_months' => 12, 'children' => [['preschool_expenses' => 10000, 'months' => []]]]);
        self::assertSame(0.0, (float) $r['summary']['student_credit']);
        self::assertSame(0.0, (float) $r['summary']['preschool_credit']);
        self::assertNotEmpty(array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, 'až od zdaňovacího období 2027')));
    }

    public function testOptimizerUsesSameCredits(): void
    {
        $c = TaxConstants::forYear(2027);
        $base = ['activity_rate' => 60, 'use_actual_expenses' => false, 'flat_tax_band' => 'none'];
        $without = DpfoCalculator::computeSection7($base, 750000, $c);
        $with = DpfoCalculator::computeSection7($base + ['student_months' => 12], 750000, $c);
        self::assertSame(4020.0, round((float) $without['income_tax'] - (float) $with['income_tax'], 0));
    }
}
