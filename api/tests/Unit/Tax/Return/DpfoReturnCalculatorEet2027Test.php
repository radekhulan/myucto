<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Return;

use MyInvoice\Service\Tax\DpfoCalculator;
use MyInvoice\Service\Tax\Return\DpfoReturnCalculator;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\TestCase;

/**
 * Přiznání za rok 2027: sleva na evidenci tržeb (§ 35ba odst. 1 písm. h), § 35be ZDP)
 * a přirážka za přihlášení k EET OFF v řádném přiznání (§ 16ab odst. 4 až 6 ZDP),
 * obojí ve znění zák. č. 180/2026 Sb.
 */
final class DpfoReturnCalculatorEet2027Test extends TestCase
{
    /**
     * @param array<string,mixed> $data @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function run2027(array $data, array $profile): array
    {
        $data += ['expense_mode' => 'pausal', 'expense_rate' => 60];

        return (new DpfoReturnCalculator())->compute($data, [], $profile, TaxConstants::forYear(2027));
    }

    public function testSalesEvidenceCreditLowersTaxInFirstRecordingYear(): void
    {
        $data = ['s7_income' => 750000, 's7_expenses' => 450000, 's7_base' => 300000];

        $without = $this->run2027($data, []);
        $with = $this->run2027($data, ['sales_evidence_credit' => true]);

        // 15 % × 300 000 = 45 000; sleva na poplatníka 30 840 → 14 160.
        self::assertSame(14160.0, (float) $without['tax']);
        // 45 000 − 30 840 = 14 160 > 5 000 → sleva 5 000 (§ 35be odst. 1 písm. a)).
        self::assertSame(5000.0, (float) $with['summary']['sales_evidence_credit']);
        self::assertSame(9160.0, (float) $with['tax']);
        self::assertSame(35840.0, (float) $with['fields']['uhrn_slevy35ba']);
        self::assertNotEmpty(array_filter($with['warnings'], static fn (string $w): bool => str_contains($w, '§ 35be')));
    }

    public function testSurchargeIncreasesTaxDue(): void
    {
        $r = $this->run2027(
            ['s7_income' => 750000, 's7_expenses' => 450000, 's7_base' => 300000],
            ['eet_surcharge_months' => 4],
        );

        self::assertSame(5600.0, (float) $r['summary']['eet_surcharge']);
        self::assertSame(14160.0 + 5600.0, (float) $r['summary']['final_tax']);
        self::assertSame(19760.0, (float) $r['balance_due']);
    }

    public function testSurchargeIsOffsetAgainstChildBonus(): void
    {
        // § 7 základ 160 000 → daň 24 000 pokryje sleva; bonus na 1 dítě 15 204 Kč.
        $r = $this->run2027(
            ['s7_income' => 400000, 's7_expenses' => 240000, 's7_base' => 160000],
            ['children_count' => 1, 'eet_surcharge_months' => 3],
        );

        self::assertSame(15204.0, (float) $r['summary']['child_bonus']);
        // § 16ab odst. 5: bonus se sníží o 3 × 1 400 = 4 200 Kč.
        self::assertSame(-15204.0 + 4200.0, (float) $r['summary']['final_tax']);
    }

    public function testOptimizerEstimateUsesTheSameRules(): void
    {
        $c = TaxConstants::forYear(2027);
        $profile = ['activity_rate' => 60, 'sales_evidence_credit' => true, 'eet_surcharge_months' => 2];

        $r = DpfoCalculator::computeSection7($profile, 750000.0, $c);

        // 45 000 − 30 840 − 5 000 + 2 × 1 400
        self::assertSame(11960.0, round((float) $r['income_tax'], 2));
    }
}
