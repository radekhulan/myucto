<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Absence;

use MyInvoice\Service\Payroll\Absence\LeaveAbsenceCreditLimiter;
use PHPUnit\Framework\TestCase;

final class LeaveAbsenceCreditLimiterTest extends TestCase
{
    private const WEEK = 2_400;

    public function testSicknessAndParentalLeaveShareTheTwentyWeekLimit(): void
    {
        $result = LeaveAbsenceCreditLimiter::apply([
            ['type' => 'dpn', 'minutes' => 15 * self::WEEK],
            ['type' => 'ppm', 'minutes' => 28 * self::WEEK],
            ['type' => 'parental', 'minutes' => 10 * self::WEEK],
            ['type' => 'unpaid_leave', 'minutes' => self::WEEK],
        ], 12 * self::WEEK, self::WEEK);

        self::assertSame([15, 28, 5, 0], array_map(static fn (array $row): int => intdiv($row['minutes'], self::WEEK), $result));
        self::assertSame([
            null, null,
            LeaveAbsenceCreditLimiter::REASON_TWENTY_WEEKS,
            LeaveAbsenceCreditLimiter::REASON_TWENTY_WEEKS,
        ], array_column($result, 'reason'));
    }

    public function testLimitedAbsencesNeedTwelveWeeksWorkedOutsideThem(): void
    {
        $absences = [['type' => 'dpn', 'minutes' => 5 * self::WEEK]];

        self::assertSame(
            [['minutes' => 0, 'reason' => LeaveAbsenceCreditLimiter::REASON_TWELVE_WEEKS]],
            LeaveAbsenceCreditLimiter::apply($absences, 12 * self::WEEK - 1, self::WEEK),
        );
        self::assertSame(
            [['minutes' => 5 * self::WEEK, 'reason' => null]],
            LeaveAbsenceCreditLimiter::apply($absences, 12 * self::WEEK, self::WEEK),
        );
    }

    public function testUnlimitedAbsenceCountsTowardsTheTwelveWeeks(): void
    {
        $result = LeaveAbsenceCreditLimiter::apply([
            ['type' => 'dpn', 'minutes' => 5 * self::WEEK],
            ['type' => 'ocr', 'minutes' => 2 * self::WEEK],
        ], 10 * self::WEEK, self::WEEK);

        self::assertSame([5 * self::WEEK, 2 * self::WEEK], array_column($result, 'minutes'));
    }
}
