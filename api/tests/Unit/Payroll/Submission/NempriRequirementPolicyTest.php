<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Payroll\Submission;

use MyInvoice\Service\Payroll\Submission\Sickness\NempriRequirementPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Rozhodné období v NEMPRI po zavedení JMHZ (Čl. XXV bod 1 zák. č. 360/2025 Sb.).
 * Data jsou syntetická.
 */
final class NempriRequirementPolicyTest extends TestCase
{
    /** Událost 15. 3. 2027 spadá do 12 měsíců od 1. 4. 2026. */
    public function testEventInTransitionRequiresDecisiveIncome(): void
    {
        $result = NempriRequirementPolicy::forCase(
            ['incapacity_from' => '2027-03-15'],
            ['start_date' => '2020-01-01'],
        );

        self::assertTrue($result['required']);
        self::assertSame(NempriRequirementPolicy::CODE_TRANSITION_EVENT, $result['code']);
        self::assertSame('2026-03-01', $result['decisive_period_from']);
    }

    /** Událost 10. 4. 2027, rozhodné období 4/2026 až 3/2027 pokrývá celé JMHZ. */
    public function testEventAfterTransitionWithJmhzPeriodDoesNotRequireDecisiveIncome(): void
    {
        $result = NempriRequirementPolicy::forCase(
            ['incapacity_from' => '2027-04-10'],
            ['start_date' => '2020-01-01'],
        );

        self::assertFalse($result['required']);
        self::assertSame(NempriRequirementPolicy::CODE_FROM_JMHZ, $result['code']);
        self::assertSame('2026-04-01', $result['decisive_period_from']);
    }

    /**
     * Událost v dubnu 2027 s obdobím posunutým podle § 18 odst. 6 do roku 2026,
     * který obsahuje březen 2026 před JMHZ.
     */
    public function testEventAfterTransitionWithPeriodBeforeJmhzRequiresDecisiveIncome(): void
    {
        $result = NempriRequirementPolicy::assess('2027-04-20', '2026-01-01', '2026-12-31');

        self::assertTrue($result['required']);
        self::assertSame(NempriRequirementPolicy::CODE_BEFORE_JMHZ, $result['code']);
    }

    public function testPeriodStartingInMarch2026RequiresDecisiveIncome(): void
    {
        self::assertTrue(NempriRequirementPolicy::assess('2027-04-02', '2026-03-31', '2027-03-31')['required']);
        self::assertFalse(NempriRequirementPolicy::assess('2027-04-02', '2026-04-01', '2027-03-31')['required']);
    }

    /** Hranice přechodu: 31. 3. 2027 ještě ano, 1. 4. 2027 už rozhoduje období. */
    public function testTransitionBoundary(): void
    {
        self::assertTrue(NempriRequirementPolicy::assess('2027-03-31', '2026-05-01', '2027-02-28')['required']);
        self::assertFalse(NempriRequirementPolicy::assess('2027-04-01', '2026-05-01', '2027-03-31')['required']);
    }

    /**
     * Nástup 1. 6. 2026, neschopnost 20. 3. 2027: období podle § 18 odst. 4 leží
     * celé v JMHZ, událost je ale v přechodu, takže se nese.
     */
    public function testShortenedPeriodDuringTransitionStillRequired(): void
    {
        $result = NempriRequirementPolicy::forCase(
            ['incapacity_from' => '2027-03-20'],
            ['start_date' => '2026-06-01'],
        );

        self::assertTrue($result['required']);
        self::assertSame('2026-06-01', $result['decisive_period_from']);
    }

    /** § 18 odst. 5: událost v měsíci nástupu, pravděpodobný příjem JMHZ nenese. */
    public function testProbableIncomeIsAlwaysRequired(): void
    {
        $result = NempriRequirementPolicy::forCase(
            ['incapacity_from' => '2027-06-10'],
            ['start_date' => '2027-06-01'],
        );

        self::assertTrue($result['required']);
        self::assertSame(NempriRequirementPolicy::CODE_PROBABLE_INCOME, $result['code']);
        self::assertTrue(NempriRequirementPolicy::assess('2027-06-10', null)['required']);
    }

    /** Událost v ochranné lhůtě: rozhodný den je den po skončení zaměstnání (§ 19 odst. 11). */
    public function testProtectionPeriodUsesDayAfterEmploymentEnd(): void
    {
        $result = NempriRequirementPolicy::forCase(
            ['incapacity_from' => '2027-04-03'],
            ['start_date' => '2020-01-01', 'end_date' => '2027-03-30'],
        );

        self::assertTrue($result['required']);
        self::assertSame(NempriRequirementPolicy::CODE_TRANSITION_EVENT, $result['code']);
    }
}
