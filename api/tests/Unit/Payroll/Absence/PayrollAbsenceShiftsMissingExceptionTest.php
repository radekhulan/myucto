<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Absence;

use MyInvoice\Service\Payroll\Absence\PayrollAbsenceShiftsMissingException;
use PHPUnit\Framework\TestCase;

final class PayrollAbsenceShiftsMissingExceptionTest extends TestCase
{
    public function testMessagesUseCzechDates(): void
    {
        $calendar = new PayrollAbsenceShiftsMissingException(1, '2026-12-07', '2026-12-20', true);
        $shifts = new PayrollAbsenceShiftsMissingException(1, '2026-12-07', '2026-12-20');

        self::assertStringContainsString('Ke dni 7. 12. 2026 chybí', $calendar->getMessage());
        self::assertStringContainsString('v době 7. 12. 2026 až 20. 12. 2026 žádnou', $shifts->getMessage());
        self::assertSame('2026-12', $calendar->period());
    }
}
