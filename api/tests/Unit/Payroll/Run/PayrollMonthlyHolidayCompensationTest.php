<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Run;

use MyInvoice\Service\Payroll\Run\PayrollMonthlyHolidayCompensation;
use PHPUnit\Framework\TestCase;

final class PayrollMonthlyHolidayCompensationTest extends TestCase
{
    public function testNegativeReferenceRequiresMatchingHolidayAndBaseWageInSameEmployment(): void
    {
        $inputs = [
            7 => ['id' => 7, 'component' => ['component_kind' => 'base_wage']],
            -7 => [
                'id' => -7,
                'component' => ['code' => 'NAHRADA_MZDY_SVATEK'],
                'monthly_holiday_compensation' => ['base_input_id' => 7],
            ],
        ];
        $result = ['input_id' => -7, 'component_code' => 'NAHRADA_MZDY_SVATEK'];
        self::assertSame(-7, PayrollMonthlyHolidayCompensation::derivedResultId($result, $inputs));
        foreach ([0, 7, -8, '-7', null] as $id) {
            self::assertNull(PayrollMonthlyHolidayCompensation::derivedResultId(['input_id' => $id] + $result, $inputs));
        }
        self::assertNull(PayrollMonthlyHolidayCompensation::derivedResultId(['component_code' => 'PREMIE'] + $result, $inputs));
        self::assertNull(PayrollMonthlyHolidayCompensation::derivedResultId($result, [-7 => $inputs[-7]]));
        $inputs[7]['component']['component_kind'] = 'severance';
        self::assertNull(PayrollMonthlyHolidayCompensation::derivedResultId($result, $inputs));
        $inputs[7]['component']['component_kind'] = 'base_wage';
        $inputs[-7]['monthly_holiday_compensation']['base_input_id'] = 8;
        self::assertNull(PayrollMonthlyHolidayCompensation::derivedResultId($result, $inputs));
    }
}
