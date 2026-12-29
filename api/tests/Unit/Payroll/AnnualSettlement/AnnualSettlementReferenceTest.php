<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\AnnualSettlement;

use MyInvoice\Service\Payroll\AnnualSettlement\AnnualNonTaxableClaim;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualNonTaxableKind;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementChildMonths;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementCreditMonths;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementInput;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxRates;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxSettlementCalculator;
use MyInvoice\Service\Payroll\IncomeTax\ExternalEmployerTaxCertificate;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\IncomeTax\TaxEvidenceStatus;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnnualSettlementReferenceTest extends TestCase
{
    #[DataProvider('donationExamples')]
    public function testDonationLimitIncludesPreviousEmployer(int $year, int $deduction, int $tax, int $refund): void
    {
        $prior = new ExternalEmployerTaxCertificate(
            'P1', 30_000_000, 2_958_000, TaxEvidenceStatus::Verified, 'P1', 30_000_000, 1_542_000, 0, 0,
        );
        $input = new AnnualSettlementInput(
            $year, 6, 30_000_000, 2_958_000, 1_542_000, 0, 0, 30_000_000, 0, 0,
            [new AnnualSettlementCreditMonths(TaxCreditKind::Taxpayer, 6)], [], [$prior],
            [new AnnualNonTaxableClaim(
                'DAR', AnnualNonTaxableKind::Donation, 20_000_000, evidenceStatus: TaxEvidenceStatus::Verified,
            )],
        );
        $result = (new AnnualTaxSettlementCalculator())->calculate($input, $this->rates($year));

        self::assertTrue($result->performed);
        self::assertSame($deduction * 100, $result->nonTaxableDeductionsMinorUnits);
        self::assertSame($tax * 100, $result->taxAfterAllCreditsMinorUnits);
        self::assertSame($refund * 100, $result->payableMinorUnits);
    }

    public static function donationExamples(): iterable
    {
        yield [2026, 180_000, 32_160, 27_000];
        yield [2027, 90_000, 45_660, 13_500];
    }

    #[DataProvider('years')]
    public function testTaxOnBothSidesOfProgression(int $year, int $averageWage, int $minimumWage): void
    {
        $limit = 36 * $averageWage;
        $rates = $this->rates($year);
        self::assertSame($limit * 100, $rates->highRateThresholdMinorUnits);
        self::assertSame(6 * $minimumWage * 100, $rates->bonusMinimumIncomeMinorUnits);
        foreach ([-10_000, -1, 0, 1, 10_000, 10_001, 75_321_678] as $delta) {
            $income = $limit * 100 + $delta;
            $base = intdiv($income, 10_000) * 100;
            $tax = intdiv(15 * $base + 8 * max(0, $base - $limit) + 99, 100);
            $input = new AnnualSettlementInput(
                $year, 12, $income, 0, 0, 0, 0, $income, 0, 0,
                [new AnnualSettlementCreditMonths(TaxCreditKind::Taxpayer, 12)], [], [],
            );
            $result = (new AnnualTaxSettlementCalculator())->calculate($input, $rates);
            self::assertSame($base * 100, $result->roundedTaxBaseMinorUnits);
            self::assertSame(($tax - 30_840) * 100, $result->taxAfterAllCreditsMinorUnits);
            self::assertSame(0, $result->payableMinorUnits);
        }
    }

    #[DataProvider('years')]
    public function testMonthlyBonusesBelowAndAtIncomeThreshold(int $year, int $averageWage, int $minimumWage): void
    {
        foreach ([-1, 0, 1] as $delta) {
            $income = 6 * $minimumWage * 100 + $delta;
            $input = new AnnualSettlementInput(
                $year, 8, $income, 0, 0, 0, 126_700, $income, 0, 0,
                [new AnnualSettlementCreditMonths(TaxCreditKind::Taxpayer, 8)],
                [new AnnualSettlementChildMonths('D1', 1, 12, 0)], [],
            );
            $result = (new AnnualTaxSettlementCalculator())->calculate($input, $this->rates($year));
            self::assertSame($delta < 0 ? 0 : 1_520_400, $result->annualTaxBonusMinorUnits);
            self::assertSame($delta < 0 ? 0 : 1_393_700, $result->bonusDifferenceMinorUnits);
            self::assertSame($delta < 0 ? 0 : 1_393_700, $result->payableMinorUnits);
        }
    }

    public static function years(): iterable
    {
        yield [2026, 48_967, 22_400];
        yield [2027, 51_663, 24_900];
    }

    private function rates(int $year): AnnualTaxRates
    {
        return AnnualTaxRates::forRuleset(CzechPayrollRulesets::provider()->forDate(
            PayrollRulesetDomain::IncomeTax, sprintf('%04d-12-01', $year),
        ));
    }
}
