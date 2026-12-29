<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\AnnualSettlement;

use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementCreditMonths;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementInput;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualSettlementOutcome;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxRates;
use MyInvoice\Service\Payroll\AnnualSettlement\AnnualTaxSettlementCalculator;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use PHPUnit\Framework\TestCase;

final class AnnualSettlementSeparateAdvance2027Test extends TestCase
{
    public function testSeparateIncomeWithoutMatchingDeclarationStaysOutsideSettlement(): void
    {
        foreach ([2026, 2027] as $year) {
            $result = (new AnnualTaxSettlementCalculator())->calculate(
                $this->input($year),
                $this->rates($year),
            );

            self::assertTrue($result->performed);
            self::assertSame(10_000_000, $result->taxBaseBeforeDeductionsMinorUnits);
            self::assertSame(0, $result->taxDifferenceMinorUnits);
            self::assertSame(AnnualSettlementOutcome::NoDifference, $result->outcome);
            self::assertArrayNotHasKey('separate_base_included', $result->trace);
        }
    }

    private function input(int $year): AnnualSettlementInput
    {
        return new AnnualSettlementInput(
            $year,
            12,
            10_000_000,
            0,
            0,
            0,
            0,
            10_000_000,
            1_249_900,
            187_500,
            [new AnnualSettlementCreditMonths(TaxCreditKind::Taxpayer, 12)],
            [],
            [],
        );
    }

    private function rates(int $year): AnnualTaxRates
    {
        return AnnualTaxRates::forRuleset(
            CzechPayrollRulesets::provider()->forDate(
                PayrollRulesetDomain::IncomeTax,
                sprintf('%04d-12-01', $year),
            ),
        );
    }
}
