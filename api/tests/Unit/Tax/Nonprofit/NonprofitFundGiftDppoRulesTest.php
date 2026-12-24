<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Nonprofit\Capital\CapitalException;
use MyInvoice\Service\Nonprofit\Capital\CapitalPolicy;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoLegalRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoStoredProof;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use PHPUnit\Framework\TestCase;

/**
 * Dary přes fond 911 v přiznání DPPO: řádky 30 a 140 v uloženém důkazu, povinnost podat přiznání
 * a storno z dřívějšího roku; příznak kapitálového dovybavení v politice zdroje fondu.
 */
final class NonprofitFundGiftDppoRulesTest extends TestCase
{
    public function testStoredProofAcceptsFundReceiptOnLine30AndReleaseOnLine140Only(): void
    {
        $rows = [self::receipt('line:1', 50000), self::release('line:2', 30000)];
        self::assertIsArray(self::coverage($rows, [['source_id' => 'line:1', 'line' => 30, 'amount_cents' => 50000],
            ['source_id' => 'line:2', 'line' => 140, 'amount_cents' => 30000]]));
        foreach ([[140, 140], [30, 30]] as [$receiptLine, $releaseLine]) {
            try {
                self::coverage($rows, [['source_id' => 'line:1', 'line' => $receiptLine, 'amount_cents' => 50000],
                    ['source_id' => 'line:2', 'line' => $releaseLine, 'amount_cents' => 30000]]);
                self::fail('Přijetí patří jen na ř. 30, zúčtování výnosu ne na ř. 30.');
            } catch (TaxReturnException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAddedFundGiftCreatesFilingObligationButPriorPeriodReversalDoesNot(): void
    {
        $obligation = NonprofitDppoLegalRules::obligation('narrow_vpp', [self::receipt('line:1', 50000)], 0);
        self::assertTrue($obligation['required']);
        self::assertSame(['line:1'], $obligation['taxable_sources']);
        $reversal = self::receipt('line:2', -50000) + ['prior_period_reversal' => true];
        self::assertFalse(NonprofitDppoLegalRules::obligation('narrow_vpp', [$reversal], 0)['required']);
        self::assertFalse(NonprofitDppoLegalRules::obligation('narrow_vpp', [self::release('line:3', 30000)], 0)['required'],
            'Dar zdaněný v roce přijetí (ř. 140) povinnost podat přiznání nezakládá.');
    }

    public function testPriorPeriodReceiptReversalIsNotBridgedOnLine30AndIsWarned(): void
    {
        $reversal = self::receipt('line:2', -50000) + ['line_id' => 2, 'prior_period_reversal' => true];
        $result = self::j6Result([$reversal]);
        $bridge = (new NonprofitDppoClassificationBridge())->build($result);
        self::assertArrayNotHasKey(30, $bridge['line_cents']);
        self::assertSame([['source_id' => 'line:2', 'line' => null, 'amount_cents' => -50000]], $bridge['source_lines']);
        self::assertCount(1, NonprofitDppoClassificationBridge::priorPeriodWarnings($result));
        $this->expectException(TaxReturnException::class);
        (new NonprofitDppoClassificationBridge())->build(self::j6Result([self::receipt('line:3', -50000)]));
    }

    public function testCapitalEndowmentIsStoredOnlyWhenTrueAndOnlyForFund(): void
    {
        $fund = ['kind' => 'fund', 'source_line_id' => 1, 'asset_id' => null, 'provider_id' => null, 'revenue_tax_regime_id' => 2,
            'title' => 'Syntetický fond', 'purpose' => 'Syntetický účel', 'evidence' => 'Syntetický doklad', 'decision_authority' => 'Syntetický orgán',
            'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'activity_kind_ids' => [3], 'account_prefixes' => ['518']];
        self::assertSame(CapitalPolicy::normalize($fund), CapitalPolicy::normalize($fund + ['capital_endowment' => false]),
            'Bez příznaku se otisk existujících zdrojů nemění.');
        self::assertTrue(CapitalPolicy::normalize($fund + ['capital_endowment' => true])['capital_endowment']);
        $this->expectException(CapitalException::class);
        CapitalPolicy::normalize(['kind' => 'investment', 'asset_id' => 4, 'provider_id' => 5, 'capital_endowment' => true] + $fund);
    }

    /** @param list<array<string,mixed>> $rows @param list<array<string,mixed>> $mapped */
    private static function coverage(array $rows, array $mapped): array
    {
        $method = new \ReflectionMethod(NonprofitDppoStoredProof::class, 'lineCoverage');
        $data = ['nonprofit' => ['assessment' => ['result' => ['rows' => $rows]], 'bridge' => ['source_lines' => $mapped]]];
        return (array) $method->invoke(null, $data);
    }

    private static function receipt(string $id, int $amount): array
    {
        return ['id' => $id, 'kind' => 'receipt', 'amount_cents' => $amount, 'adjustment_cents' => 0, 'decision' => ['title' => 'gift'],
            'classification' => ['regime' => 'subject', 'method' => 'unbooked_addition', 'legal_basis' => 'zdp_23_3a_14']];
    }

    /** Přebytek vzniklý stornem zúčtování z fondu a jiný záporný osvobozený výnos mají na ř. 62 každý svou položku, storno jen jednou. */
    public function testReversalAndOtherNegativePartMoveToLine62Separately(): void
    {
        $exempt = ['regime' => 'exempt', 'method' => 'none', 'legal_basis' => 'zdp_19b_2b_1_3'];
        $result = ['accounting_result_cents' => -40000, 'excluded_revenue_cents' => -40000, 'assessed_result_cents' => 0] + self::j6Result([
            ['id' => 'line:7', 'kind' => 'revenue', 'amount_cents' => -30000, 'adjustment_cents' => 30000, 'classification' => $exempt,
                'fund_release' => ['mode' => 'manual', 'fund_line_id' => 8, 'prior_period_reversal' => true]],
            ['id' => 'line:9', 'kind' => 'revenue', 'amount_cents' => -10000, 'adjustment_cents' => 10000, 'classification' => $exempt],
        ]);
        $bridge = (new NonprofitDppoClassificationBridge())->build($result);
        self::assertSame([-40000, 0, 40000], [$bridge['line_cents'][10], $bridge['line_cents'][109], $bridge['line_cents'][62]]);
        self::assertSame([
            ['line' => 109, 'amount_cents' => 30000, 'text' => 'Storno zúčtování osvobozeného daru z fondu'],
            ['line' => 109, 'amount_cents' => 10000, 'text' => 'Ostatní záporné vyloučené příjmy z ř. 109'],
        ], $bridge['line62_items']);
    }

    /** Záporné storno zúčtování z dřívějšího roku povinnost nezakládá, kladné (storno protizápisu) ano. */
    public function testOnlyNegativePriorPeriodReleaseReversalIsNotTaxable(): void
    {
        $reversal = fn (int $amount): array => ['id' => 'line:5', 'kind' => 'revenue', 'amount_cents' => $amount, 'adjustment_cents' => 0,
            'fund_release' => ['mode' => 'manual', 'fund_line_id' => 6, 'prior_period_reversal' => true],
            'classification' => ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_23_3a_14_asset']];
        self::assertFalse(NonprofitDppoLegalRules::obligation('broad_vpp', [$reversal(-30000)], 0)['required']);
        self::assertTrue(NonprofitDppoLegalRules::obligation('broad_vpp', [$reversal(30000)], 0)['required']);
    }

    private static function release(string $id, int $amount): array
    {
        return ['id' => $id, 'kind' => 'revenue', 'amount_cents' => $amount, 'adjustment_cents' => -$amount,
            'classification' => ['regime' => 'subject', 'method' => 'already_taxed', 'legal_basis' => 'zdp_23_4d']];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function j6Result(array $rows): array
    {
        return ['ruleset' => NonprofitTaxRules::VERSION, 'scope' => 'classification_bridge_before_general_adjustments',
            'rows' => $rows, 'accounting_result_cents' => 0, 'excluded_revenue_cents' => 0, 'cost_addbacks_cents' => 0,
            'assessed_result_cents' => 0, 'external_adjustments' => []];
    }
}
