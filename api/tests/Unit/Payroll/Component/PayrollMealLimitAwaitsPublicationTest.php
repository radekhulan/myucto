<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Component;

use MyInvoice\Service\Payroll\Component\PayrollBenefitBasketService;
use MyInvoice\Service\Payroll\Component\PayrollBenefitExemptionBasket;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2026;
use MyInvoice\Service\Payroll\Ruleset\CzechPayrollRulesets2027;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Ruleset\PayrollRuleValue;
use MyInvoice\Tests\Fixtures\Payroll\Payroll2027IncomeTaxRulesetFixture;
use PHPUnit\Framework\TestCase;

final class PayrollMealLimitAwaitsPublicationTest extends TestCase
{
    public function testMealLimitAwaitsPublicationOnlyWhileTheRulesetSaysSo(): void
    {
        $service = new PayrollBenefitBasketService(new PayrollRulesetProvider([
            ...CzechPayrollRulesets2026::provider()->versions(),
            ...CzechPayrollRulesets2027::provider()->versions(),
        ]));

        $pending = new PayrollBenefitBasketService(new PayrollRulesetProvider([
            Payroll2027IncomeTaxRulesetFixture::incomeTax([
                'benefit_exemption.meal.per_shift' => PayrollRuleValue::manualReview('Čeká na vyhlášení.'),
            ]),
        ]));

        self::assertTrue($pending->limitAwaitsPublication(PayrollBenefitExemptionBasket::MealPerShift, '2027-01-01'));
        self::assertFalse($service->limitAwaitsPublication(PayrollBenefitExemptionBasket::MealPerShift, '2027-01-01'));
        self::assertFalse($service->limitAwaitsPublication(PayrollBenefitExemptionBasket::MealPerShift, '2026-07-01'));
        self::assertFalse($service->limitAwaitsPublication(PayrollBenefitExemptionBasket::NonCashHealth, '2027-01-01'));
    }
}
