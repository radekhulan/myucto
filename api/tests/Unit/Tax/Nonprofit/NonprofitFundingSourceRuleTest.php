<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Accounting\Funding\NativeCostCoverage;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zdroj financování nákladů podle původu zápisu (NonprofitTaxRules::fundingSourceOwned). Shodu s potvrzením krytí
 * pro každý původ zápisu ověřuje J6FundGiftReceiptTest nad databází; tady jsou případy řádku posouzení.
 */
final class NonprofitFundingSourceRuleTest extends TestCase
{
    /** @return iterable<string, array{array<string,mixed>, bool}> */
    public static function rows(): iterable
    {
        foreach (NonprofitTaxRules::FUNDING_SOURCE_ENTRY_TYPES as $type) yield $type => [['source_type' => $type], true];
        foreach ([...NativeCostCoverage::EXCLUDED_INCOME_SOURCES, 'accrual_release', 'nonprofit_membership', 'offset'] as $type) {
            yield 'bez vlastníka ' . $type => [['source_type' => $type], false];
        }
        yield 'ruční zúčtování daru' => [['source_type' => 'manual', 'fund_release' => ['mode' => 'manual']], true];
        yield 'zúčtování modulu fondů' => [['source_type' => 'manual', 'fund_release' => ['mode' => 'capital']], false];
        // Řádky nestránkovaného posouzení původ zápisu nenesou; pravidlo je nekontroluje, vazbu odmítne až potvrzení krytí.
        yield 'řádek bez původu zápisu' => [['kind' => 'revenue'], true];
    }

    /** @param array<string,mixed> $row */
    #[DataProvider('rows')]
    public function testFundingSourceByEntryOrigin(array $row, bool $owned): void
    {
        self::assertSame($owned, NonprofitTaxRules::fundingSourceOwned($row));
    }

    /**
     * Fondy příjmů výpočtu (J6AuthoritativeCalculator::fundingIncomePools): výnos bez vlastníka účetního toku fondem není,
     * jeho vrácení (záporná částka) ale dál vyžaduje doloženou vazbu na původní řádek financování.
     */
    public function testUnownedSourceReturnStillRequiresReview(): void
    {
        $row = static fn (int $amount): array => ['id' => 'line:1', 'kind' => 'revenue', 'amount_cents' => $amount, 'source_type' => 'accrual_release',
            'activity_kind_id' => 1, 'decision' => ['title' => 'gift'], 'classification' => ['regime' => 'subject']];
        $pools = static fn (int $amount): array => J6CalculatorFactory::authoritative()->fundingIncomePools(['rows' => [$row($amount)]], [], []);
        self::assertSame([], $pools(1000));
        try {
            $pools(-1000);
            self::fail('Vrácení zdroje bez vazby prošlo.');
        } catch (NonprofitTaxAssessmentException $failure) {
            self::assertSame('nonprofit_tax_review_required', $failure->errorCode);
        }
    }

    /** Vazbu na původní řádek nepotřebuje jen řízené storno čerpání modulu fondů, ne každý záporný řádek modulu ani ruční zúčtování. */
    public function testOnlyControlledReversalOfCapitalReleaseNeedsNoReview(): void
    {
        $passes = static function (array $release): bool {
            $row = ['id' => 'line:1', 'kind' => 'revenue', 'amount_cents' => -1000, 'source_type' => 'nonprofit_capital', 'fund_release' => $release,
                'activity_kind_id' => 1, 'decision' => ['title' => 'gift'], 'classification' => ['regime' => 'subject']];
            try {
                return J6CalculatorFactory::authoritative()->fundingIncomePools(['rows' => [$row]], [], []) === [];
            } catch (NonprofitTaxAssessmentException) {
                return false;
            }
        };
        self::assertSame([true, false, false, false], array_map($passes, [['mode' => 'capital', 'operation' => 'reverse'], ['mode' => 'capital', 'operation' => 'release'],
            ['mode' => 'capital'], ['mode' => 'manual', 'operation' => 'reverse']]));
    }
}
