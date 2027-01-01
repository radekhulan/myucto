<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Součet uznatelných částí vazeb na náklad 1 000 (uznatelných 500, není-li uvedeno jinak) u nového posouzení. Ověřuje se jednou před ročním testem:
 * přijaté zadání dá stejný výsledek jako bez ověření a přepočet uloženého posouzení se neptá.
 */
final class J6FundingOverlapInputTest extends TestCase
{
    /**
     * @return array<string,array{array<string,array{string,int,2?:int}>,array<int,array{int,int}>,?array{int,int,int},3?:int}> zdroje (druh, částka), vazby zdroj => [částka, část],
     *     [součet, maximum, z modulu fondů] nebo null = projde, uznatelná část nákladu
     */
    public static function inputs(): array
    {
        $grants = static fn (int $first, int $second): array => [['grant', $first], ['grant', $second]];

        return [
            'dvě dotace nad mezí' => [$grants(40000, 40000), [[40000, 40000], [40000, 10001]], [50001, 50000, 0]],
            'dvě dotace na mezi' => [$grants(40000, 40000), [[40000, 40000], [40000, 10000]], null],
            'zdaněný dar se nepočítá' => [[['grant', 40000], ['taxed', 40000]], [[40000, 40000], [40000, 40000]], null],
            'dar v ročním testu se počítá' => [[['grant', 40000], ['tested', 40000]], [[40000, 40000], [40000, 10001]], [50001, 50000, 0]],
            'celá uznatelná část připadá dotaci, daru v testu nula' => [[['grant', 50000], ['tested', 50000]], [[50000, 50000], [50000, 0]], null],
            'osvobozené čerpání modulu fondů nechá 400' => [[['grant', 25000], ['grant', 15100], ['exempt-release', 60000]], [[25000, 25000], [15100, 15100]], [50100, 50000, 10000]],
            'osvobozené čerpání na mezi' => [[['grant', 25000], ['grant', 15000], ['exempt-release', 60000]], [[25000, 25000], [15000, 15000]], null],
            'osvobozené čerpání neuznané části' => [[['grant', 25000], ['grant', 25100], ['exempt-release', 10000]], [[25000, 25000], [25100, 25100]], [50100, 50000, 0]],
            'čerpání podle testu nechá 400' => [[['grant', 25000], ['grant', 15100], ['tested-release', 60000]], [[25000, 25000], [15100, 15100]], [50100, 50000, 10000]],
            'čerpání podle testu na mezi' => [[['grant', 25000], ['grant', 15000], ['tested-release', 60000]], [[25000, 25000], [15000, 15000]], null],
            'zdaněné čerpání se nepočítá' => [[['grant', 25000], ['grant', 15100], ['taxed-release', 60000]], [[25000, 25000], [15100, 15100]], null],
            'obojí čerpání' => [[['grant', 20000], ['grant', 10100], ['exempt-release', 60000], ['tested-release', 10000]], [[20000, 20000], [10100, 10100]], [50100, 50000, 20000]],
            'plně uznatelný náklad a čerpání podle testu' => [[['grant', 50000], ['tested-release', 60000]], [[50000, 50000]], [110000, 100000, 60000], 100000],
            'plně uznatelný náklad beze zbytku' => [[['grant', 40000], ['tested-release', 60000]], [[40000, 40000]], null, 100000],
        ];
    }

    #[DataProvider('inputs')]
    public function testSumIsCheckedBeforeTheAnnualTest(array $sources, array $links, ?array $refused, int $deductible = 50000): void
    {
        // Tatáž mez platí, ať činnost vyjde mimo předmět daně (další náklad 50 000), nebo v něm (výnos 50 000).
        foreach ([['expense', 'nonbusiness_cost'], ['revenue', 'nonbusiness']] as [$kind, $title]) {
            [$snapshot, $assessment] = $this->input($sources, $links, $deductible, $kind, $title);
            $stored = self::outcome($snapshot, $assessment, false);
            $new = self::outcome($snapshot, $assessment, true);
            if ($refused === null) {
                self::assertIsArray($new, $kind . ': ' . json_encode($new, JSON_UNESCAPED_UNICODE));
                self::assertSame($stored, $new, $kind);
                continue;
            }
            self::assertSame('line:1 ' . implode(' ', $refused), $new, $kind);
            self::assertNotSame($new, $stored, 'Přepočet uloženého posouzení součet neověřuje.');
        }
    }

    /**
     * Náklad 100 000 (uznatelných 99 000) přeplacený čerpáním 60 000, o kterém rozhodne test, a dotací 45 000: rozsah vazby část pod 44 000 nedovolí a součet
     * ji dovolí nejvýš 40 000. Žádná část neprojde, pomůže jen nižší čerpaná částka; chyba to proto radí.
     */
    public function testOverpaidCostNeedsLowerDrawdownNotLowerPart(): void
    {
        foreach ([[45000, 44000, 'line:1 103000 99000 59000'], [45000, 40000, 'U částečně uznatelného nákladu musí být doložen překryv financované a uznatelné části.'], [40000, 40000, null]] as [$drawn, $part, $refused]) {
            [$snapshot, $assessment] = $this->input([['grant', $drawn], ['tested-release', 60000]], [[$drawn, $part]], 99000, 'revenue', 'nonbusiness');
            self::assertSame($refused ?? self::outcome($snapshot, $assessment, false), self::outcome($snapshot, $assessment, true));
        }
        self::assertStringContainsString('snižte čerpanou částku', NonprofitTaxAssessmentException::MSG_OVERLAP_COST);
    }

    /** Součet se ověřuje u každého nákladu zvlášť i ve fondu, opravu (−300) ve fondu ale nebere v úvahu: posouzení neví, ke kterému nákladu patří. */
    public function testPoolWithCorrectionIsNotLimitedAsAWhole(): void
    {
        foreach ([40000 => true, 50001 => false] as $sum => $accepted) {
            [$snapshot, $assessment] = $this->input([['grant', 30000], ['grant', $sum - 30000]], [[30000, 30000], [$sum - 30000, $sum - 30000]], 50000, 'revenue', 'nonbusiness');
            $snapshot['sources'][] = self::source(30, 'expense', -30000);
            $assessment['decisions']['line:30'] = self::cost('nonbusiness_cost', -30000);
            $assessment['funding_costs'] = [['anchor' => 'line:1', 'members' => ['line:1', 'line:30'], 'evidence' => 'Syntetický fond']];
            self::assertSame($accepted ? self::outcome($snapshot, $assessment, false) : 'line:1 50001 50000 0', self::outcome($snapshot, $assessment, true));
        }
    }

    /** @return array<string,mixed>|string výsledek, nebo „náklad součet maximum z modulu“ u chyby součtu, jinak hláška */
    private static function outcome(array $snapshot, array $assessment, bool $new): array|string
    {
        try {
            return J6CalculatorFactory::legacy()->calculate($snapshot, $assessment, $new);
        } catch (NonprofitTaxAssessmentException $error) {
            if (!isset($error->context['overlap_sum_cents'])) return $error->getMessage();
            self::assertSame(['nonprofit_tax_facts_incomplete', 'deductible_funded_cents', NonprofitTaxAssessmentException::MSG_OVERLAP_COST], [$error->errorCode, $error->field, $error->getMessage()]);

            return implode(' ', [$error->sourceId, $error->context['overlap_sum_cents'], $error->context['overlap_max_cents'], $error->context['overlap_capital_cents'] ?? 0]);
        }
    }

    /** @return array{array<string,mixed>,array<string,mixed>} */
    private function input(array $sources, array $links, int $deductible, string $otherKind, string $otherTitle): array
    {
        $snapshot = ['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => [self::source(1, 'expense', 100000), self::source(2, $otherKind, 5000000)]];
        $decisions = ['line:1' => self::cost('nonbusiness_cost', $deductible), 'line:2' => $otherKind === 'expense' ? self::cost($otherTitle, 5000000) : ['title' => $otherTitle, 'evidence' => 'Syntetický výnos']];
        $funding = [];
        foreach ($sources as $index => [$kind, $amount]) {
            $id = 10 + $index;
            $release = str_ends_with($kind, '-release');
            $snapshot['sources'][] = self::source($id, 'revenue', $amount) + ($release ? ['fund_release' => ['mode' => 'capital', 'receipt_line_id' => 9, 'cost_line_id' => 1, 'capital_endowment' => false]] : []);
            $exempt = str_starts_with($kind, 'exempt');
            $decisions['line:' . $id] = $kind === 'grant' ? ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace', 'facts' => ['public_budget' => true]]
                : ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ($exempt ? ['claim_exemption' => true] : ['claim_exemption' => false, 'asset_purpose' => $release,
                    'income_treatment' => str_starts_with($kind, 'taxed') ? 'separate_taxable_income' : 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad']) + ($release ? ['receipt' => ['line_id' => 9]] : [])];
            if (isset($links[$index])) $funding[] = ['source_id' => 'line:' . $id, 'cost_id' => 'line:1', 'amount_cents' => $links[$index][0], 'deductible_funded_cents' => $links[$index][1], 'evidence' => 'Syntetické použití'];
        }

        return [$snapshot, ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], 'activities' => [1 => ['evidence' => 'Syntetická činnost']], 'decisions' => $decisions,
            'funding_sources' => [], 'funding_costs' => [], 'funding' => $funding]];
    }

    private static function source(int $line, string $kind, int $amount): array
    {
        return ['id' => 'line:' . $line, 'line_id' => $line, 'kind' => $kind, 'amount_cents' => $amount, 'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject'];
    }

    private static function cost(string $title, int $deductible): array
    {
        return ['title' => $title, 'evidence' => 'Syntetický náklad', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $deductible];
    }
}
