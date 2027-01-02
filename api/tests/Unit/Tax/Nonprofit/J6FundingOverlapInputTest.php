<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Součet uznatelných částí vazeb na náklad 1 000 (uznatelných 500, není-li uvedeno jinak) u nového posouzení. Horní mez se ověřuje jednou před ročním testem, dolní po něm:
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
     * Náklad 100 000, čerpání modulu fondů a dotace: co osvobozené zdroje zaplatily, nesmí zůstat uznatelné. Počítají se jen zdroje, které
     * podle výsledku ročního testu náklad krátí.
     *
     * @return array<string,array{list<array{string,int}>,list<array{int,int}>,?list<int>,?list<int>,3?:int}> zdroje, [čerpáno, uznatelná část]; chyba
     *     [součet, minimum, z modulu fondů] nebo null = projde, když činnost vyjde mimo předmět daně a když vyjde zdaněná; uznatelná část nákladu
     */
    public static function shortages(): array
    {
        $beside = static fn (string $release, int $drawn, int $grant, int $part): array => [[['grant', $grant], [$release, $drawn]], [[$grant, $part]]];

        return [
            'osvobozené čerpání a dotace zaplatily celý náklad' => [...$beside('exempt-release', 60000, 40000, 0), [0, 40000, 60000], [0, 40000, 60000]],
            'haléř pod mezí' => [...$beside('exempt-release', 60000, 40000, 39999), [39999, 40000, 60000], [39999, 40000, 60000]],
            'na mezi' => [...$beside('exempt-release', 60000, 40000, 40000), null, null],
            'čerpání uvnitř neuznatelné části, haléř pod mezí' => [...$beside('exempt-release', 20000, 60000, 29999), [29999, 30000, 20000], [29999, 30000, 20000]],
            'čerpání uvnitř neuznatelné části, na mezi' => [...$beside('exempt-release', 20000, 60000, 30000), null, null],
            'čerpání i dotace uvnitř neuznatelné části' => [...$beside('exempt-release', 20000, 30000, 0), null, null],
            'o čerpání rozhodne až test' => [...$beside('tested-release', 60000, 40000, 0), [0, 40000, 60000], null],
            'zdaněné čerpání náklad nekrátí' => [...$beside('taxed-release', 60000, 40000, 0), null, null],
            'obojí čerpání' => [[['grant', 40000], ['exempt-release', 30000], ['tested-release', 30000]], [[40000, 10000]], [10000, 40000, 60000], [10000, 20000, 30000]],
            'dar v testu se počítá, jen když krátí' => [[['grant', 20000], ['tested', 20000], ['exempt-release', 60000]], [[20000, 0], [20000, 20000]], [20000, 40000, 60000], [0, 20000, 60000]],
            'plně uznatelný náklad' => [...$beside('exempt-release', 60000, 30000, 0), [0, 30000, 60000], [0, 30000, 60000], 100000],
            'plně uznatelný náklad na mezi' => [...$beside('exempt-release', 60000, 30000, 30000), null, null, 100000],
            'neuznatelný náklad' => [...$beside('exempt-release', 60000, 40000, 0), null, null, 0],
            'přesně 100 % i se zdanitelným čerpáním: mez platí' => [[['grant', 30000], ['exempt-release', 60000], ['taxed-release', 10000]], [[30000, 29999]], [29999, 30000, 60000], [29999, 30000, 60000]],
            'haléř nad 100 % jen se zdanitelným čerpáním' => [[['grant', 30001], ['exempt-release', 60000], ['taxed-release', 10000]], [[30001, 0]], null, null],
            'haléř nad 100 % jen s darem, který test zdaní' => [[['grant', 30001], ['tested', 10000], ['exempt-release', 60000]], [[30001, 0], [10000, 0]], null, null],
            'přeplacený náklad odmítne až krytí při potvrzení' => [...$beside('exempt-release', 60000, 40001, 0), null, null],
        ];
    }

    #[DataProvider('shortages')]
    public function testPaidPartOfTheCostDoesNotStayDeductible(array $sources, array $links, ?array $out, ?array $taxed, int $deductible = 50000): void
    {
        foreach ([['expense', 'nonbusiness_cost', $out], ['revenue', 'nonbusiness', $taxed]] as [$kind, $title, $refused]) {
            [$snapshot, $assessment] = $this->input($sources, $links, $deductible, $kind, $title);
            $stored = self::outcome($snapshot, $assessment, false);
            self::assertIsArray($stored, 'Přepočet uloženého posouzení nejnižší součet neověřuje: ' . json_encode($stored, JSON_UNESCAPED_UNICODE));
            self::assertSame($refused === null ? $stored : 'line:1 ' . implode(' ', $refused) . ' min', self::outcome($snapshot, $assessment, true), $kind);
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

    /**
     * Součet se ověřuje u každého nákladu zvlášť i ve fondu, opravu (−300) ve fondu ale nebere v úvahu. Uznatelná část čerpání nad uznatelný náklad po
     * opravě základ jen zvýší; v ročním testu ji odmítne až kontrola opraveného nákladu ({@see J6CostCorrectionGuardTest}).
     */
    public function testPoolWithCorrectionIsNotLimitedAsAWhole(): void
    {
        foreach ([['cost', 40000, null], ['cost', 50001, 'line:1 50001 50000 0'], ['nonbusiness_cost', 40000, 'činnost je v ročním testu'], ['nonbusiness_cost', 50001, 'line:1 50001 50000 0']] as [$title, $sum, $refused]) {
            [$snapshot, $assessment] = $this->input([['grant', 30000], ['grant', $sum - 30000]], [[30000, 30000], [$sum - 30000, $sum - 30000]], 50000, 'revenue', 'nonbusiness');
            $snapshot['sources'][] = self::source(30, 'expense', -30000);
            [$assessment['decisions']['line:1'], $assessment['decisions']['line:30']] = [self::cost($title, 50000), self::cost($title, -30000)];
            $assessment['funding_costs'] = [['anchor' => 'line:1', 'members' => ['line:1', 'line:30'], 'evidence' => 'Syntetický fond']];
            $new = self::outcome($snapshot, $assessment, true);
            if ($refused === null) self::assertSame(self::outcome($snapshot, $assessment, false), $new);
            else self::assertStringContainsString($refused, is_string($new) ? $new : 'prošlo');
        }
    }

    /**
     * Náklad i čerpání modulu fondů 60 000 patří do téže činnosti a jejich výsledek testu závisí na zadané části dotace. S částí 0 vyjde činnost mimo
     * předmět daně a zaplacených 40 000 by zůstalo uznatelných. S vyšší částí nevyhoví žádný z obou výsledků testu a posouzení je na účetním.
     */
    public function testRaisedPartMayLeaveTheCycleWithoutSolution(): void
    {
        [$snapshot, $assessment] = $this->input([['grant', 40000], ['tested-release', 60000]], [[40000, 0]], 50000, 'expense', 'nonbusiness_cost');
        [$snapshot['sources'][1]['amount_cents'], $assessment['decisions']['line:2']['deductible_cents']] = [55000, 55000];
        self::assertSame('line:1 0 40000 60000 min', self::outcome($snapshot, $assessment, true));
        $assessment['funding'][0]['deductible_funded_cents'] = 40000;
        $raised = self::outcome($snapshot, $assessment, true);
        self::assertSame(self::outcome($snapshot, $assessment, false), $raised);
        self::assertStringStartsWith('Kruhová závislost', is_array($raised) ? 'vyřešeno' : $raised);
    }

    /** Oprava −30 000 ve fondu nákladů nejnižší součet nemění: počítá se z nákladu, na který se čerpá, ne z fondu jako celku. */
    public function testCorrectionInPoolDoesNotChangeTheMinimum(): void
    {
        foreach ([10000 => null, 9999 => 'line:1 9999 10000 60000 min'] as $part => $refused) {
            [$snapshot, $assessment] = $this->input([['grant', 10000], ['exempt-release', 60000]], [[10000, $part]], 100000, 'revenue', 'nonbusiness');
            $snapshot['sources'][] = self::source(30, 'expense', -30000);
            $assessment['decisions']['line:30'] = self::cost('nonbusiness_cost', -30000);
            $assessment['funding_costs'] = [['anchor' => 'line:1', 'members' => ['line:1', 'line:30'], 'evidence' => 'Syntetický fond']];
            self::assertSame($refused ?? self::outcome($snapshot, $assessment, false), self::outcome($snapshot, $assessment, true));
        }
    }

    /** Vratka dotace a vratka nákladu mimo fond se vedle financování dál zastaví, řízené storno čerpání modulu fondů ne. */
    public function testOnlyReversedCapitalReleasePassesOutsideThePool(): void
    {
        $release = ['mode' => 'capital', 'receipt_line_id' => 9, 'cost_line_id' => 1, 'capital_endowment' => false];
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => true, 'receipt' => ['line_id' => 9]]];
        $grant = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace', 'facts' => ['public_budget' => true]];
        $cases = ['vratka dotace' => ['revenue', [], $grant, false], 'vratka nákladu' => ['expense', [], self::cost('nonbusiness_cost', -10000), false],
            'řízené storno' => ['revenue', ['fund_release' => $release + ['operation' => 'reverse']], $gift, true],
            'záporné čerpání, které není storno' => ['revenue', ['fund_release' => $release + ['operation' => 'release']], $gift, false]];
        foreach ($cases as $name => [$kind, $extra, $decision, $passes]) {
            [$snapshot, $assessment] = $this->input([['grant', 20000], ['exempt-release', 20000], ['exempt-release', 10000]], [[20000, 20000]], 50000, 'revenue', 'nonbusiness');
            $snapshot['sources'][] = self::source(40, $kind, -10000) + $extra;
            $assessment['decisions']['line:40'] = $decision;
            $outcome = self::outcome($snapshot, $assessment, true);
            self::assertSame($passes, is_array($outcome), $name . ': ' . json_encode($outcome, JSON_UNESCAPED_UNICODE));
            if ($passes) self::assertSame(20000, array_column($outcome['rows'], 'fund_exempt_cents', 'id')['line:1'], 'Náklad krátí jen nestornovaná část čerpání.');
            else self::assertStringStartsWith('Vrácení zdroje nebo nákladu musí mít doloženou vazbu', (string) $outcome, $name);
        }
    }

    /**
     * Čerpání 70 000, jeho storno a nové čerpání 20 000 rozhodnuté ročním testem. Shodně posouzené storno čerpání vyrovná, výsledek i meze
     * počítají jen 20 000. Storno posouzené jinak než čerpání by nechalo základ daně i test s výnosem jen z jedné strany, proto se odmítne.
     */
    public function testReversedCapitalReleaseNeedsTheDecisionOfTheRelease(): void
    {
        $build = function (int $part, string $treatment, string $kind, string $title): array {
            [$snapshot, $assessment] = $this->input([['grant', 40000], ['tested-release', 70000], ['tested-release', 20000]], [[40000, $part]], 50000, $kind, $title);
            $reversal = $snapshot['sources'][3];
            self::assertSame(70000, $reversal['amount_cents']);
            $decision = $assessment['decisions'][$reversal['id']];
            $decision['facts']['income_treatment'] = $treatment;
            $snapshot['sources'][] = ['id' => 'line:50', 'line_id' => 50, 'amount_cents' => -70000, 'fund_release' => $reversal['fund_release'] + ['operation' => 'reverse']] + $reversal;
            $assessment['decisions']['line:50'] = $decision;
            return [$snapshot, $assessment];
        };
        self::assertSame('line:1 9999 10000 20000 min', self::outcome(...[...$build(9999, 'nonbusiness_activity', 'expense', 'nonbusiness_cost'), true]));
        $rows = self::outcome(...[...$build(10000, 'nonbusiness_activity', 'expense', 'nonbusiness_cost'), true]);
        self::assertSame(20000, array_column($rows['rows'], 'fund_exempt_cents', 'id')['line:1']);
        self::assertIsArray(self::outcome(...[...$build(0, 'nonbusiness_activity', 'revenue', 'nonbusiness'), true]), 'Zdaněné čerpání ani storno náklad nekrátí.');
        foreach ([['expense', 'nonbusiness_cost'], ['revenue', 'nonbusiness']] as [$kind, $title]) {
            self::assertSame(NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, self::outcome(...[...$build(40000, 'separate_taxable_income', $kind, $title), true]));
            self::assertIsArray(self::outcome(...[...$build(40000, 'separate_taxable_income', $kind, $title), false]), 'Přepočet uloženého posouzení shodu neověřuje.');
        }
        // Jiný titul se pozná z obou stran, i když jeden z řádků není dar ani dotace. Přepočet uloženého posouzení shodu neověřuje.
        foreach (['line:50', 'line:11'] as $changed) {
            [$snapshot, $assessment] = $build(40000, 'nonbusiness_activity', 'revenue', 'nonbusiness');
            $assessment['decisions'][$changed] = ['title' => 'nonbusiness', 'evidence' => 'Syntetický výnos'];
            self::assertSame(NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, self::outcome($snapshot, $assessment, true), $changed);
            self::assertNotSame(NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, self::outcome($snapshot, $assessment, false), $changed);
        }
    }

    /** Ze dvou čerpání téže částky s různým rozhodnutím podklad nepozná, které storno ruší: přijme se storno posouzené podle kteréhokoli z nich. */
    public function testReversalMayFollowEitherOfTwoEqualReleases(): void
    {
        foreach ([[11, null], [12, 30000]] as [$reversed, $funded]) {
            [$snapshot, $assessment] = $this->input([['grant', 20000], ['exempt-release', 30000], ['taxed-release', 30000]], [[20000, 20000]], 50000, 'revenue', 'nonbusiness');
            $release = $snapshot['sources'][$reversed - 8];
            $snapshot['sources'][] = ['id' => 'line:50', 'line_id' => 50, 'amount_cents' => -30000, 'fund_release' => $release['fund_release'] + ['operation' => 'reverse']] + $release;
            $assessment['decisions']['line:50'] = $assessment['decisions']['line:' . $reversed];
            $outcome = self::outcome($snapshot, $assessment, true);
            self::assertIsArray($outcome, json_encode($outcome, JSON_UNESCAPED_UNICODE));
            self::assertSame($funded, array_column($outcome['rows'], 'fund_exempt_cents', 'id')['line:1'] ?? null);
        }
    }

    /**
     * Bez financování: čerpání 70 000 rozhodl roční test mimo předmět daně, jeho storno je samostatný zdanitelný příjem. Základ by vyšel o 70 000 nižší,
     * nové posouzení to odmítne. Shodně posouzené storno projde se stejným výsledkem jako přepočet uloženého posouzení, i u dovybavení.
     */
    public function testReversedCapitalReleaseIsCheckedWithoutFunding(): void
    {
        foreach (['tested-release', 'taxed-release', 'exempt-release'] as $kind) foreach ([false, true] as $endowment) foreach ([['expense', 'nonbusiness_cost'], ['revenue', 'nonbusiness']] as [$other, $title]) {
            [$snapshot, $assessment] = $this->input([[$kind, 70000]], [], 50000, $other, $title);
            $snapshot['sources'][2]['fund_release']['capital_endowment'] = $endowment;
            $snapshot['sources'][] = ['id' => 'line:50', 'line_id' => 50, 'amount_cents' => -70000, 'fund_release' => $snapshot['sources'][2]['fund_release'] + ['operation' => 'reverse']] + $snapshot['sources'][2];
            $assessment['decisions']['line:50'] = $assessment['decisions']['line:10'];
            $stored = self::outcome($snapshot, $assessment, false);
            self::assertIsArray($stored, json_encode($stored, JSON_UNESCAPED_UNICODE));
            self::assertSame($stored, self::outcome($snapshot, $assessment, true), $kind . $title);
            if ($kind !== 'tested-release' || $other !== 'expense') continue;
            $assessment['decisions']['line:50']['facts']['income_treatment'] = 'separate_taxable_income';
            self::assertSame($stored['assessed_result_cents'] - 70000, self::outcome($snapshot, $assessment, false)['assessed_result_cents']);
            self::assertSame(NonprofitTaxAssessmentException::MSG_CAPITAL_REVERSAL, self::outcome($snapshot, $assessment, true));
        }
    }

    /**
     * Bez financování a bez kráceného nákladu (dovybavení úzkého VPP): přijetí 70 000 je v ročním testu téhož posouzení a jeho výsledek uvádí jen čerpání,
     * nebo jen storno. Obojí převezme týž výsledek testu, storno je tedy shodné a výsledek se neliší od přepočtu uloženého posouzení.
     */
    public function testReversalOfReceiptInAnnualTestMatchesWithoutFunding(): void
    {
        foreach (['line:10', 'line:50'] as $stated) {
            [$snapshot, $assessment] = $this->input([['tested-release', 70000]], [], 50000, 'expense', 'nonbusiness_cost');
            $snapshot['sources'][] = self::source(9, 'receipt', 70000);
            $assessment['decisions']['line:9'] = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false, 'asset_purpose' => false,
                'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad']];
            $snapshot['sources'][2]['fund_release']['capital_endowment'] = true;
            $snapshot['sources'][] = ['id' => 'line:50', 'line_id' => 50, 'amount_cents' => -70000, 'fund_release' => $snapshot['sources'][2]['fund_release'] + ['operation' => 'reverse']] + $snapshot['sources'][2];
            foreach (['line:10', 'line:50'] as $id) $assessment['decisions'][$id] = ['title' => 'gift', 'evidence' => 'Syntetický dar',
                'facts' => ['claim_exemption' => false, 'asset_purpose' => false, 'receipt' => ['line_id' => 9] + ($id === $stated ? ['regime' => 'out_of_scope'] : [])]];
            $stored = self::outcome($snapshot, $assessment, false);
            self::assertIsArray($stored, json_encode($stored, JSON_UNESCAPED_UNICODE));
            $rows = array_column($stored['rows'], null, 'id');
            self::assertSame(['out_of_scope', 'out_of_scope'], [$rows['line:10']['classification']['regime'], $rows['line:50']['classification']['regime']]);
            self::assertSame($stored, self::outcome($snapshot, $assessment, true), $stated);
        }
    }

    /** @return array<string,mixed>|string výsledek, nebo „náklad součet maximum z modulu“ u horní meze a „náklad součet minimum z modulu min“ u dolní, jinak hláška */
    private static function outcome(array $snapshot, array $assessment, bool $new): array|string
    {
        try {
            return J6CalculatorFactory::legacy()->calculate($snapshot, $assessment, $new);
        } catch (NonprofitTaxAssessmentException $error) {
            if (!isset($error->context['overlap_sum_cents'])) return $error->getMessage();
            $short = isset($error->context['overlap_min_cents']);
            self::assertSame(['nonprofit_tax_facts_incomplete', 'deductible_funded_cents', $short ? NonprofitTaxAssessmentException::MSG_OVERLAP_SHORT : NonprofitTaxAssessmentException::MSG_OVERLAP_COST],
                [$error->errorCode, $error->field, $error->getMessage()]);
            if ($short) return implode(' ', [$error->sourceId, ...array_values($error->context), 'min']);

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
