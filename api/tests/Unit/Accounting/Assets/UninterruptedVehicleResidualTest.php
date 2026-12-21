<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Assets;

use MyInvoice\Service\Accounting\Assets\DepreciationCalculator;
use MyInvoice\Service\Accounting\Assets\DepreciationContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * § 30g odst. 3 ZDP: zůstatková cena vozidla M1 v režimu § 30e se pro jiné účely než odpisy
 * určí, jako by se odpisovalo bez přerušení.
 *
 * VC 3 000 000, skupina 2, zařazení 2. 1. 2024, 2025 přerušeno, prodej 1. 3. 2026:
 *   rovnoměrně § 31: 330 000 + 667 500 + 667 500/2 = 1 331 250 → ZC 1 668 750
 *     (s přerušením 330 000 + 333 750 → 2 336 250)
 *   zrychleně § 32: 3 000 000/5 = 600 000; 2 × 2 400 000/(6 − 1) = 960 000;
 *     2 × 1 440 000/(6 − 2)/2 = 360 000 → ZC 1 080 000
 */
final class UninterruptedVehicleResidualTest extends TestCase
{
    #[DataProvider('limitedVehicles')]
    public function testResidualAsIfWithoutInterruption(string $method, float $firstYear, float $expected): void
    {
        $ctx = $this->context(['confirmedEntries' => $this->entries($firstYear)]);

        self::assertSame($expected, (new DepreciationCalculator())->uninterruptedVehicleResidual($ctx, $method));
    }

    public static function limitedVehicles(): iterable
    {
        yield 'rovnoměrně' => ['straight', 330000.0, 1668750.0];
        yield 'zrychleně' => ['accelerated', 600000.0, 1080000.0];
    }

    public function testDepreciationOfDisposalYearStaysOnPlanWithInterruption(): void
    {
        $plan = (new DepreciationCalculator())->plan($this->context(), 'straight', 'by_tax')['tax'];

        self::assertSame([2024, 2025, 2026], array_column($plan, 'fiscal_year'));
        self::assertSame([330000.0, 0.0, 333750.0], array_map('floatval', array_column($plan, 'full_amount')));
        self::assertSame(222500.0, (float) $plan[2]['amount'], 'Uplatněný odpis krácený § 30e: 333 750 × 2/3.');
        self::assertSame(2336250.0, (float) $plan[2]['residual_end']);
    }

    /** Vstupní cena nad limit až technickým zhodnocením (§ 30e odst. 2) pravidlo zapíná také. */
    public function testImprovementLiftsVehicleOverLimit(): void
    {
        $calculator = new DepreciationCalculator();
        $entries = $this->entries(209000.0);
        $improvement = static fn (string $date): array => [['completed_on' => $date, 'amount' => 300000.0]];

        self::assertNotNull($calculator->uninterruptedVehicleResidual($this->context([
            'inputPrice' => 1900000.0, 'improvements' => $improvement('2025-06-01'), 'confirmedEntries' => $entries,
        ]), 'straight'));
        self::assertNull($calculator->uninterruptedVehicleResidual($this->context([
            'inputPrice' => 1900000.0, 'confirmedEntries' => $entries,
        ]), 'straight'));
    }

    /** @param array<string,mixed> $over */
    #[DataProvider('otherAssets')]
    public function testRuleDoesNotApply(array $over, string $method = 'straight'): void
    {
        self::assertNull((new DepreciationCalculator())->uninterruptedVehicleResidual($this->context($over), $method));
    }

    public static function otherAssets(): iterable
    {
        yield 'není M1' => [['isM1Vehicle' => false]];
        yield 'výjimka z limitu' => [['m1LimitException' => true]];
        yield 'přesně na limitu' => [['inputPrice' => 2000000.0]];
        yield 'nevyřazené' => [['disposalDate' => null]];
        yield 'bez přerušení' => [['confirmedEntries' => [self::entry(2024, 330000.0), self::entry(2025, 667500.0)]]];
        yield 'mimořádné odpisy § 30a' => [['taxGroup' => 2], 'extraordinary'];
        yield 'daňový = účetní' => [[], 'by_accounting'];
        yield 'neodpisované' => [[], 'none'];
    }

    /** @param array<string,mixed> $over */
    private function context(array $over = []): DepreciationContext
    {
        return new DepreciationContext(...array_replace([
            'inputPrice' => 3000000.0, 'taxGroup' => 2, 'firstYearIncrease' => 'none', 'isFirstOwner' => true,
            'isM1Vehicle' => true, 'm1LimitException' => false,
            'putIntoUseDate' => '2024-01-02', 'disposalDate' => '2026-03-01',
            'accUsefulLifeMonths' => null, 'accResidualValue' => 0.0,
            'openingTaxYears' => 0, 'openingTaxAmount' => 0.0, 'openingAccMonths' => 0, 'openingAccAmount' => 0.0,
            'confirmedEntries' => $this->entries(330000.0),
        ], $over));
    }

    /** @return list<array<string,mixed>> */
    private function entries(float $firstYear): array
    {
        return [self::entry(2024, $firstYear), self::entry(2025, 0.0, true)];
    }

    /** @return array<string,mixed> */
    private static function entry(int $year, float $full, bool $paused = false): array
    {
        return ['fiscal_year' => $year, 'kind' => 'tax', 'amount' => $full, 'full_amount' => $full, 'is_paused' => $paused, 'is_half' => false];
    }
}
