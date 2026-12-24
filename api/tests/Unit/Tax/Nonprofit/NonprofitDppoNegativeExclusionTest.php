<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoLegalRules;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\TaxConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pokyny k DPPO: „Částky na řádcích 20 až 170 nemohou nabývat záporných hodnot.“ Záporný úhrn vyloučených příjmů
 * proto zvýší výsledek hospodaření na ř. 62 se zvláštní přílohou; základ daně se nemění.
 */
final class NonprofitDppoNegativeExclusionTest extends TestCase
{
    private const CLASSIFICATION = [
        100 => ['out_of_scope', 'none', 'zdp_18_2f_1'],
        101 => ['out_of_scope', 'none', 'zdp_18a_1b'],
        109 => ['exempt', 'none', 'zdp_19b_2b_1_3'],
        110 => ['exempt', 'none', 'zdp_19_1a_2'],
        120 => ['subject', 'final_withholding', 'zdp_36_5'],
        140 => ['subject', 'already_taxed', 'zdp_23_4d'],
    ];

    public static function lines(): array
    {
        return [[100], [101], [109], [110], [120]];
    }

    #[DataProvider('lines')]
    public function testNegativeExcludedIncomeMovesToLine62(int $line): void
    {
        $bridge = $this->bridge([[$line, -1900]]);
        self::assertSame([-1900, 0, 1900], [$bridge['line_cents'][10], $bridge['line_cents'][$line], $bridge['line_cents'][62] ?? null]);
        self::assertCount(1, $bridge['line62_items']);
        self::assertSame([$line, 1900], [$bridge['line62_items'][0]['line'], $bridge['line62_items'][0]['amount_cents']]);
        self::assertStringContainsString('ř. ' . $line, $bridge['line62_items'][0]['text']);

        $computed = $this->compute([[$line, -1900]]);
        $values = array_column($computed['lines'], 'value', 'line');
        self::assertSame([-19.0, 19.0, 19.0, 0.0, 0.0], [$values[10], $values[62], $values[70], $values[170], $values[200]]);
        self::assertSame([19.0], array_column($computed['manual_increase_items_line62'], 'amount'));
    }

    #[DataProvider('lines')]
    public function testPositiveAndNegativeAmountsOfOneLineAreNettedFirst(int $line): void
    {
        $positive = $this->bridge([[$line, 5000], [$line, -1900]]);
        self::assertSame(3100, $positive['line_cents'][$line]);
        self::assertArrayNotHasKey(62, $positive['line_cents']);
        self::assertArrayNotHasKey('line62_items', $positive);
        $negative = $this->bridge([[$line, 1900], [$line, -5000]]);
        self::assertSame([0, 3100], [$negative['line_cents'][$line], $negative['line_cents'][62]]);
    }

    /** @return array<string, array{list<array{0:int,1:int,2?:bool}>, float, float}> řádky, ř. 62 a ř. 200 (zdanitelný výnos 1 000 Kč) */
    public static function roundings(): array
    {
        return [
            'jen storna na dvou řádcích' => [[[101, -40, true], [109, -40, true]], 1.0, 1000.0],
            'jen jiné na dvou řádcích' => [[[101, -40], [110, -40]], 1.0, 1000.0],
            'storna a jiný na třetím řádku' => [[[101, -40, true], [109, -40, true], [120, -1900]], 20.0, 1000.0],
            'storno a jiný na témže řádku' => [[[109, -40, true], [109, -40]], 1.0, 1000.0],
            'poloviny koruny' => [[[101, -150, true], [109, -150]], 3.0, 1000.0],
            'čtyři řádky po 0,40 Kč' => [[[101, -40], [109, -40], [110, -40], [120, -40]], 2.0, 1000.0],
            'součet pod půl koruny' => [[[120, -40]], 0.0, 1000.0],
        ];
    }

    /** Ř. 62 se zaokrouhlí jednou z přesného součtu všech přesunutých částek, ne po řádcích ani po složkách. */
    #[DataProvider('roundings')]
    public function testLine62IsRoundedOnceFromExactSum(array $rows, float $line62, float $line200): void
    {
        $computed = $this->compute([[0, 100000], ...$rows]);
        $values = array_column($computed['lines'], 'value', 'line');
        self::assertSame([$line62, $line200], [$values[62], $values[200]]);
        self::assertSame($values[200], $values[10] + $values[70] - $values[170]);
        self::assertSame($line62, (float) array_sum(array_column($computed['manual_increase_items_line62'], 'amount')));
        foreach ([100, 101, 109, 110, 120] as $line) self::assertSame(0.0, $values[$line] ?? 0.0);
    }

    /** Přiznání jen se storny fondu zůstává v podobě před přesunem jiných částek: otisk mostu i příloha bez haléřů. */
    public function testReversalsAloneStayUnchanged(): void
    {
        $rows = [[0, 100000], [101, -40, true], [109, -40, true]];
        self::assertSame('121448a4f0bd1f2d92194b39d3e3a1aaffa835e5462615b8b3da6247c9480d46', NonprofitTaxRules::hash($this->bridge($rows)));
        self::assertSame([['line' => 101, 'text' => NonprofitDppoClassificationBridge::REVERSAL_TEXTS[101], 'amount' => 0.0],
            ['line' => 109, 'text' => NonprofitDppoClassificationBridge::REVERSAL_TEXTS[109], 'amount' => 1.0]],
            $this->compute($rows)['manual_increase_items_line62']);
    }

    /** Koruna ze zaokrouhlení může přejít přes tisícikorunu a změnit daň, varování proto neslibuje stejnou daň bez podmínky. */
    public function testMovedLineMayChangeTaxByRounding(): void
    {
        $rows = [[0, 100000000], [101, -140], [120, -140]];
        self::assertSame([209790.0, 210000.0], [(float) $this->compute($rows, NonprofitDppoClassificationBridge::MOVED_LINES)['tax'], (float) $this->compute($rows)['tax']]);
        self::assertStringContainsString('Vyjde-li daň i ztráta stejně', DppoReturnCalculator::NEGATIVE_LINE_STORED);
        self::assertStringContainsString('Vyjdou-li jinak', DppoReturnCalculator::NEGATIVE_LINE_STORED);
    }

    /** Každý řádek pod půl koruny byl dřív nula, součet jich ale dá i 2 Kč: rozdíl proti staršímu přiznání není omezen na 1 Kč. */
    public function testMovedLinesMayDifferByMoreThanOneCrown(): void
    {
        $rows = [[0, 100000], [101, -40], [109, -40], [110, -40], [120, -40]];
        $line200 = fn (array $keep): float => (float) array_column($this->compute($rows, $keep)['lines'], 'value', 'line')[200];
        self::assertSame([998.0, 1000.0], [$line200(NonprofitDppoClassificationBridge::MOVED_LINES), $line200([])]);
    }

    /** Má-li částka haléře, příloha ukáže přesné složky (0,40 + 0,40 + 19,00 = 19,80 → ř. 62 = 20). */
    public function testAppendixShowsExactAmountsWhenRounded(): void
    {
        $exact = static fn (array $computed): array => array_column($computed['manual_increase_items_line62'], 'exact_cents');
        self::assertSame([40, 40, 1900], $exact($this->compute([[101, -40, true], [109, -40, true], [120, -1900]])));
        self::assertSame([], $exact($this->compute([[101, -100, true], [120, -1900]])));
        self::assertSame([], $this->compute([[120, -40]])['manual_increase_items_line62']);
    }

    public function testLine62SourceNamesItsOrigin(): void
    {
        $source = static fn (array $computed): string => array_column($computed['lines'], 'source', 'line')[62];
        $compute = function (array $rows, int $manual): array {
            $data = $this->data($rows);
            if ($manual > 0) $data['nonprofit']['adjustments'] = [['line' => 62, 'amount_cents' => $manual, 'proof' => ['kind' => 'synthetic']]];
            $data['nonprofit'] = NonprofitDppoComputation::seal($data['nonprofit']);
            return (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear(2026));
        };
        self::assertSame('ruční vstupy (mimo paušál dopravy)', $source($compute([[120, 1900]], 0)));
        self::assertSame('daňové posouzení neziskovky', $source($compute([[120, -1900]], 0)));
        self::assertSame('ruční vstupy', $source($compute([[120, 1900]], 500)));
        self::assertSame('daňové posouzení neziskovky + ruční vstupy', $source($compute([[120, -1900]], 500)));
    }

    /** Podání i varování se řídí částkou v přiznání: −0,40 Kč je v něm nula. */
    public function testOnlyReportedNegativeAmountBlocksFiling(): void
    {
        foreach ([[-40, false], [-50, true], [-1900, true]] as [$amount, $reported]) {
            $bridge = $this->data([[120, $amount]], NonprofitDppoClassificationBridge::MOVED_LINES)['nonprofit']['bridge'];
            self::assertSame([120], NonprofitDppoClassificationBridge::negativeLines($bridge));
            self::assertSame($reported, NonprofitDppoClassificationBridge::reportsNegativeLine(['bridge' => $bridge]), (string) $amount);
        }
    }

    /** Otisk mostu bez záporného řádku se nemění (hodnota ze stavu před přesunem na ř. 62). */
    public function testBridgeWithoutNegativeLineKeepsItsHash(): void
    {
        $bridge = $this->bridge([[100, 100], [101, 200], [109, 300], [110, 400], [120, 500], [140, 600]]);
        self::assertSame(['line_cents', 'source_lines', 'external_adjustments', 'scope', 'general_adjustments_included', 'appendix_items'], array_keys($bridge));
        self::assertSame([10 => 2100, 40 => 0, 100 => 100, 101 => 200, 109 => 300, 110 => 400, 120 => 500, 140 => 600], $bridge['line_cents']);
        self::assertSame('b439d28b8b5e08fcbafd40e92577b3427e7983d2697235388f3547600f4e0c17', NonprofitTaxRules::hash($bridge));
    }

    /** Podoba uložených přiznání se nesmí změnit: otisky jsou z kódu, který částku na ř. 62 ještě nepřesouval. */
    public function testStoredFormWithNegativeLineKeepsItsHash(): void
    {
        $hash = fn (array $rows): string => NonprofitTaxRules::hash($this->data($rows, NonprofitDppoClassificationBridge::MOVED_LINES)['nonprofit']['bridge']);
        self::assertSame('e10b9587481482aa7824113a983b848e547839c43b9860abb4ed1d87e64674ec', $hash([[120, -1900]]));
        self::assertSame('37518c414d52e4f66918264bd8423335e2fb93e3a4e47672b1e2eaa83a365a06', $hash([[109, -40, true], [109, -40], [101, 200]]));
    }

    /** Přiznání finalizované se záporným řádkem zůstane čitelné a beze změny; nové sestavení už řádek přesune. */
    public function testStoredReturnWithNegativeLineStaysReadable(): void
    {
        $values = array_column($this->compute([[120, -1900]], NonprofitDppoClassificationBridge::MOVED_LINES)['lines'], 'value', 'line');
        self::assertSame([-19.0, 0.0, 0.0], [$values[120], $values[62], $values[200]]);
    }

    public function testStoredBridgeWithForgedNegativeLineIsRefused(): void
    {
        $data = $this->data([[120, -1900]], NonprofitDppoClassificationBridge::MOVED_LINES);
        $data['nonprofit']['bridge']['line_cents'][120] = -2000;
        $data['nonprofit'] = NonprofitDppoComputation::seal($data['nonprofit']);
        $this->expectException(TaxReturnException::class);
        (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear(2026));
    }

    /** Letošní dobropis k nákladu, který byl loni neuznaný: ř. 40 nesmí být záporný, základ sníží ř. 162 s přílohou. */
    public function testNegativeNonDeductibleCostMovesToLine162(): void
    {
        $rows = [[0, 100000], [40, -1900]];
        $bridge = $this->bridge($rows);
        self::assertSame([0, 1900], [$bridge['line_cents'][40], $bridge['line_cents'][162]]);
        $computed = $this->compute($rows);
        $values = array_column($computed['lines'], 'value', 'line');
        self::assertSame([1019.0, 0.0, 0.0, 19.0, 19.0, 1000.0], [$values[10], $values[40], $values[70], $values[162], $values[170], $values[200]]);
        self::assertSame('daňové posouzení neziskovky', array_column($computed['lines'], 'source', 'line')[162]);
        self::assertSame([['line' => 162, 'text' => NonprofitDppoClassificationBridge::NEGATIVE_COST_TEXT, 'amount' => 19.0]], $computed['manual_items_line_appendix']);
        self::assertSame([], $computed['table_a'] ?? []);

        $netted = $this->bridge([[0, 100000], [40, -1900], [40, 5000]]);
        self::assertSame(3100, $netted['line_cents'][40]);
        self::assertArrayNotHasKey(162, $netted['line_cents']);
        self::assertArrayNotHasKey('appendix_items', $netted);
    }

    /** Přiznání finalizované se záporným ř. 40 zůstane čitelné, i když jiné záporné řádky už měl most přesunuté. */
    public function testStoredReturnWithNegativeCostLineStaysReadable(): void
    {
        $rows = [[0, 100000], [40, -1900], [120, -500]];
        foreach ([[[40], [-19.0, 0.0, 5.0, 0.0]], [NonprofitDppoClassificationBridge::MOVED_LINES, [-19.0, -5.0, 0.0, 0.0]]] as [$keep, $expected]) {
            $data = $this->data($rows, $keep);
            self::assertTrue(NonprofitDppoClassificationBridge::reportsNegativeLine($data['nonprofit']));
            $values = array_column((new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear(2026))['lines'], 'value', 'line');
            self::assertSame([...$expected, 1000.0], [$values[40], $values[120] ?? 0.0, $values[62], $values[162], $values[200]]);
        }
        $data['nonprofit']['bridge']['line_cents'][40] = -2000;
        $data['nonprofit'] = NonprofitDppoComputation::seal($data['nonprofit']);
        $this->expectException(TaxReturnException::class);
        (new DppoReturnCalculator())->compute($data, [], TaxConstants::forYear(2026));
    }

    /** Průkazná úprava téhož řádku může zápornou částku mostu převýšit: v přiznání pak řádek 40 záporný není. */
    public function testDocumentedAdjustmentMayOutweighNegativeCostLine(): void
    {
        $context = $this->data([[0, 100000], [40, -1900]], [40])['nonprofit'];
        self::assertTrue(NonprofitDppoClassificationBridge::reportsNegativeLine($context));
        $context['adjustments'] = [['line' => 40, 'amount_cents' => 10000]];
        self::assertFalse(NonprofitDppoClassificationBridge::reportsNegativeLine($context));
    }

    #[DataProvider('refusedLines')]
    public function testNegativeFundLineIsStillRefused(int $line, array $rows): void
    {
        try {
            $this->bridge($rows);
            self::fail('Záporný řádek ' . $line . ' prošel.');
        } catch (TaxReturnException $error) {
            self::assertSame('nonprofit_dppo_bridge_invalid', $error->errorCode);
            self::assertStringContainsString('řádku ' . $line . '.', $error->getMessage());
        }
    }

    public static function refusedLines(): array
    {
        return ['ř. 30' => [30, [[30, -1900]]], 'ř. 140' => [140, [[140, -1900]]]];
    }

    /** @param list<array{0:int,1:int,2?:bool}> $rows řádek přiznání (0 = zdanitelný výnos), částka v haléřích a příznak storna zúčtování fondu z dřívějška */
    private function j6Result(array $rows): array
    {
        $out = [];
        $sum = 0;
        $taxable = 0;
        $addbacks = 0;
        foreach ($rows as $index => $row) {
            [$line, $amount] = $row;
            if ($line === 30) {
                $out[] = ['id' => 'receipt:' . ($index + 1), 'kind' => 'receipt', 'amount_cents' => $amount, 'adjustment_cents' => 0,
                    'classification' => ['regime' => 'subject', 'method' => 'unbooked_addition', 'legal_basis' => 'zdp_23_3a_14']];
                continue;
            }
            if ($line === 40) {
                $out[] = ['id' => 'line:' . ($index + 1), 'kind' => 'expense', 'amount_cents' => $amount, 'deductible_cents' => 0, 'adjustment_cents' => $amount,
                    'classification' => ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_25_1i']];
                $sum -= $amount;
                $addbacks += $amount;
                continue;
            }
            if ($line === 0) {
                $out[] = ['id' => 'line:' . ($index + 1), 'kind' => 'revenue', 'amount_cents' => $amount, 'adjustment_cents' => 0,
                    'classification' => ['regime' => 'subject', 'method' => 'return', 'legal_basis' => 'zdp_18_1']];
                $sum += $amount;
                $taxable += $amount;
                continue;
            }
            [$regime, $method, $basis] = self::CLASSIFICATION[$line];
            $out[] = ['id' => 'line:' . ($index + 1), 'kind' => 'revenue', 'amount_cents' => $amount, 'adjustment_cents' => -$amount,
                'classification' => ['regime' => $regime, 'method' => $method, 'legal_basis' => $basis]]
                + (($row[2] ?? false) ? ['fund_release' => ['mode' => 'manual', 'fund_line_id' => 90, 'prior_period_reversal' => true]] : []);
            $sum += $amount;
        }
        return ['profile' => 'narrow_vpp', 'ruleset' => NonprofitTaxRules::VERSION, 'scope' => 'classification_bridge_before_general_adjustments',
            'rows' => $out, 'accounting_result_cents' => $sum, 'excluded_revenue_cents' => $sum + $addbacks - $taxable, 'cost_addbacks_cents' => $addbacks,
            'assessed_result_cents' => $taxable, 'external_adjustments' => []];
    }

    private function bridge(array $rows): array
    {
        return (new NonprofitDppoClassificationBridge())->build($this->j6Result($rows));
    }

    /** @param list<int> $stored řádky, které most v uložené podobě ještě nepřesouval */
    private function data(array $rows, array $stored = []): array
    {
        $result = $this->j6Result($rows);
        $bridge = (new NonprofitDppoClassificationBridge())->build($result, [], $stored);
        $profile = NonprofitDppoLegalRules::profile(['kind' => 'narrow_vpp', 'entity_type' => 'association', 'main_activity_nonbusiness' => true,
            'evidence' => 'Synthetic legal deed', 'legal_basis' => 'zdp_17a']);
        return ['accounting_decree' => '504', 'vh' => $result['accounting_result_cents'] / 100, 'non_deductible_costs' => 0.0,
            'depreciation' => ['tax' => 0.0, 'accounting' => 0.0],
            'period' => ['id' => 1, 'fiscal_year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'],
            'nonprofit' => NonprofitDppoComputation::seal(['schema' => NonprofitDppoLegalRules::VERSION,
                'legal_profile' => ['id' => 1, 'record_hash' => str_repeat('a', 64), 'profile' => $profile],
                'assessment' => ['id' => 1, 'result' => $result, 'input_hash' => str_repeat('b', 64)], 'bridge' => $bridge,
                'elections_hash' => NonprofitTaxRules::hash([]), 'adjustments' => [], 'unused_reduction_addback_kc' => 0])];
    }

    private function compute(array $rows, array $stored = []): array
    {
        return (new DppoReturnCalculator())->compute($this->data($rows, $stored), [], TaxConstants::forYear(2026));
    }
}
