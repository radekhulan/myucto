<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax;

use MyInvoice\Service\Tax\EetTaxSettlement;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * § 35be a § 16ab odst. 4 až 6 ZDP ve znění zák. č. 180/2026 Sb. (od 1. 1. 2027).
 */
final class EetTaxSettlementTest extends TestCase
{
    public function testTermsAreKnownOnlyForVerifiedYear(): void
    {
        self::assertSame(['max_credit' => 5000, 'section7_base_rate' => 0.15], TaxConstants::salesEvidenceCreditTerms(2027));
        self::assertSame(['monthly_surcharge' => 1400, 'prior_income_limit' => 1000000], TaxConstants::eetOffTerms(2027));
        self::assertNull(TaxConstants::salesEvidenceCreditTerms(2026));
    }

    /** @return iterable<string, array{float, float}> */
    public static function salesEvidenceCreditCases(): iterable
    {
        // 15 % × 300 000 = 45 000; 45 000 − 30 840 = 14 160 → strop písm. a)
        yield 'strop 5 000 Kč' => [300000.0, 5000.0];
        // 15 % × 230 000 = 34 500; 34 500 − 30 840 = 3 660 → písm. b)
        yield 'kladný rozdíl pod stropem' => [230000.0, 3660.0];
        // 15 % × 205 600 = 30 840 → rozdíl 0 → písm. c)
        yield 'rozdíl nula' => [205600.0, 0.0];
        yield 'záporný rozdíl' => [100000.0, 0.0];
    }

    #[DataProvider('salesEvidenceCreditCases')]
    public function testSalesEvidenceCreditFollowsSection35be(float $section7Base, float $expected): void
    {
        $credit = TaxConstants::forYear(2027)['credit_taxpayer'];

        self::assertSame($expected, EetTaxSettlement::salesEvidenceCredit(2027, $section7Base, (float) $credit, true, true));
    }

    public function testSalesEvidenceCreditOnlyForFirstRecordingPeriodResidentFrom2027(): void
    {
        self::assertSame(0.0, EetTaxSettlement::salesEvidenceCredit(2027, 300000.0, 30840.0, false, true));
        self::assertSame(0.0, EetTaxSettlement::salesEvidenceCredit(2027, 300000.0, 30840.0, true, false));
        self::assertSame(0.0, EetTaxSettlement::salesEvidenceCredit(2026, 300000.0, 30840.0, true, true));
    }

    public function testSurchargeIncreasesTaxWithoutBonus(): void
    {
        self::assertSame(
            ['tax' => 12400.0 + 4 * 1400.0, 'bonus' => 0.0, 'surcharge' => 5600.0],
            EetTaxSettlement::applySurcharge(2027, 12400.0, 0.0, 4),
        );
    }

    public function testSurchargeIsFirstOffsetAgainstBonus(): void
    {
        // § 16ab odst. 5: bonus 10 000 ≥ 3 × 1 400 → bonus 5 800, daň 0
        self::assertSame(
            ['tax' => 0.0, 'bonus' => 5800.0, 'surcharge' => 4200.0],
            EetTaxSettlement::applySurcharge(2027, 0.0, 10000.0, 3),
        );
        // § 16ab odst. 6: bonus 2 000 < 12 × 1 400 → bonus 0, daň 16 800 − 2 000
        self::assertSame(
            ['tax' => 14800.0, 'bonus' => 0.0, 'surcharge' => 16800.0],
            EetTaxSettlement::applySurcharge(2027, 0.0, 2000.0, 12),
        );
    }

    public function testSurchargeIsRejectedForYearWithoutVerifiedRate(): void
    {
        self::assertSame(['tax' => 100.0, 'bonus' => 0.0, 'surcharge' => 0.0], EetTaxSettlement::applySurcharge(2026, 100.0, 0.0, 0));
        $this->expectException(\InvalidArgumentException::class);
        EetTaxSettlement::applySurcharge(2026, 100.0, 0.0, 1);
    }
}
