<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CostOrigins;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Tests\Support\J6CalculatorFactory;
use PHPUnit\Framework\TestCase;

/** Opravy nákladů, na které se čerpá, v novém posouzení: pravidla zadání jen odmítají, přepočet uloženého posouzení je nepoužije. */
final class J6CostCorrectionGuardTest extends TestCase
{
    private const EARLIER = 'k nákladu z jiného období';

    /** Oprava nákladu jiného období nesmí být ve fondu, na který se čerpá vazbou ani modulem fondů, ať zdroj náklad krátí, nebo ne. */
    public function testEarlierCorrectionIsRefusedOnlyInDrawnPool(): void
    {
        $earlier = [8 => ['document' => 'loni', 'linked' => true, 'earlier' => true, 'offset' => false]];
        foreach (['vazba' => [[[1, 2000, 2000]], []], 'osvobozené čerpání' => [[], [[1, 2000, 'exempt']]], 'zdaněné čerpání' => [[], [[1, 2000, 'taxed']]]] as $name => [$links, $releases]) {
            $input = $this->input([1 => [10000, 10000], 2 => [5000, 5000], 8 => [-3000, -3000]], $links, $releases, [[1, 8]]);
            $stored = $this->outcome($input, false, $earlier);
            self::assertIsArray($stored, $name . ': ' . json_encode($stored, JSON_UNESCAPED_UNICODE));
            $refused = $this->outcome($input, true, $earlier);
            self::assertIsString($refused, $name);
            self::assertStringContainsString(self::EARLIER, $refused, $name);
            self::assertSame($stored, $this->outcome($input, true, []), $name . ': o nenavázané opravě vazba nic neříká.');
            foreach ([[[8]], [[2, 8]]] as $pools) self::assertIsArray($this->outcome($this->input([1 => [10000, 10000], 2 => [5000, 5000], 8 => [-3000, -3000]], $links, $releases, $pools), true, $earlier), $name);
        }
        // Čerpání zrušené řízeným stornem fond nečerpá.
        $input = $this->input([1 => [10000, 10000], 2 => [5000, 5000], 8 => [-3000, -3000]], [[2, 1000, 1000]], [[1, 2000, 'exempt'], [1, -2000, 'exempt']], [[1, 8]]);
        self::assertIsArray($this->outcome($input, true, $earlier));
    }

    /**
     * Modul fondů krátí náklad a posouzení nemá financování: odmítne se oprava, která může patřit k hrazenému nákladu, ale jen když na tom základ
     * závisí i bez čerpání nad náklad (náklad uznatelný zčásti nebo činnost v ročním testu).
     */
    public function testCorrectionBesideCapitalNeedsPool(): void
    {
        $of = static fn (string $document, bool $offset = false): array => ['document' => $document, 'linked' => true, 'earlier' => false, 'offset' => $offset];
        $cost = static fn (int $line): array => ['document' => 'hrazený', 'linked' => false, 'earlier' => false, 'offset' => false];
        $partial = [1 => [100000, 60000], 8 => [-50000, -30000]];
        $full = [1 => [100000, 100000], 8 => [-50000, -50000]];
        $tested = [1 => [100000, 100000, 'nonbusiness_cost'], 8 => [-50000, -50000, 'nonbusiness_cost']];
        $exempt = [[1, 40000, 'exempt']];
        foreach ([
            'zčásti uznatelný, bez vazby' => [$partial, $exempt, [], false],
            'zčásti uznatelný, oprava téhož dokladu' => [$partial, $exempt, [1 => $cost(1), 8 => $of('hrazený')], false],
            'zčásti uznatelný, oprava jiného dokladu' => [$partial, $exempt, [1 => $cost(1), 8 => $of('jiný')], true],
            'zčásti uznatelný, kompenzace alokace' => [$partial, $exempt, [1 => $cost(1), 8 => $of('hrazený', true)], true],
            'plně uznatelný' => [$full, $exempt, [], true],
            'plně uznatelný, oprava téhož dokladu' => [$full, $exempt, [1 => $cost(1), 8 => $of('hrazený')], true],
            'roční test' => [$tested, $exempt, [], false],
            'roční test rozhoduje i o čerpání' => [$tested + [2 => [1000000, 1000000, 'nonbusiness_cost']], [[1, 40000, 'tested']], [], false],
            'zdaněné čerpání náklad nekrátí' => [$partial, [[1, 40000, 'taxed']], [], true],
            'čerpání stornované' => [$partial, [[1, 40000, 'exempt'], [1, -40000, 'exempt']], [], true],
            'oprava jiné činnosti' => [[8 => [-50000, -30000, 'cost', 2]] + $partial, $exempt, [], true],
        ] as $name => [$costs, $releases, $origins, $passes]) {
            $input = $this->input($costs, [], $releases, []);
            $stored = $this->outcome($input, false, $origins);
            self::assertIsArray($stored, $name . ': ' . json_encode($stored, JSON_UNESCAPED_UNICODE));
            $new = $this->outcome($input, true, $origins);
            if ($passes) self::assertSame($stored, $new, $name);
            else self::assertStringContainsString('není v žádném fondu nákladů', is_string($new) ? $new : 'prošlo', $name);
        }
        // Cesta z hlášky projde: oprava jiného nákladu patří do fondu jen z oprav (1 000 − 600 + 300).
        self::assertSame(70000, $this->outcome($this->input($partial, [], $exempt, [[8]]), true, [])['assessed_result_cents']);
    }

    /** @param array<int,array{document:?string,linked:bool,earlier:bool,offset:bool}> $origins řádek => původ, ostatní řádky bez vazby */
    private function outcome(array $input, bool $new, array $origins): array|string
    {
        $known = new class($origins) implements J6CostOrigins {
            public function __construct(private readonly array $origins) {}

            public function of(array $lineIds): array
            {
                $out = [];
                foreach ($lineIds as $line) $out[$line] = $this->origins[$line] ?? ['document' => 'doklad ' . $line, 'linked' => false, 'earlier' => false, 'offset' => false];

                return $out;
            }
        };
        try {
            return J6CalculatorFactory::legacy()->calculate($input[0], $input[1], $new, $known);
        } catch (NonprofitTaxAssessmentException $error) {
            return $error->getMessage();
        }
    }

    /**
     * @param array<int,array{0:int,1:int,2?:string,3?:int}> $costs řádek (1 až 9) => [částka, uznatelná část, titul, činnost]
     * @param list<array{int,int,int}> $links náklad, čerpání dotace, uznatelná část čerpání
     * @param list<array{int,int,string}> $releases čerpání modulu fondů: náklad, částka (záporná = řízené storno), exempt | taxed | tested
     * @param list<list<int>> $pools fondy nákladů, první člen je kotva
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private function input(array $costs, array $links, array $releases, array $pools): array
    {
        $source = static fn (int $line, string $kind, int $cents): array => ['id' => 'line:' . $line, 'line_id' => $line, 'kind' => $kind, 'amount_cents' => $cents,
            'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject', 'account_code' => '518'];
        $sources = [$source(10, 'revenue', 100000)];
        $decisions = ['line:10' => ['title' => 'rent', 'evidence' => 'Syntetický nájem']];
        foreach ($costs as $line => $cost) {
            $sources[] = ['activity_kind_id' => $cost[3] ?? 1] + $source($line, 'expense', $cost[0]);
            $decisions['line:' . $line] = ['title' => $cost[2] ?? 'cost', 'evidence' => 'Syntetický náklad', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $cost[1]];
        }
        $funding = [];
        foreach ($links as $index => [$cost, $cents, $part]) {
            $id = 20 + $index;
            $sources[] = $source($id, 'revenue', $cents);
            $decisions['line:' . $id] = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace', 'facts' => ['public_budget' => true]];
            $funding[] = ['source_id' => 'line:' . $id, 'cost_id' => 'line:' . $cost, 'amount_cents' => $cents, 'deductible_funded_cents' => $part, 'evidence' => 'Syntetické použití'];
        }
        foreach ($releases as $index => [$cost, $cents, $regime]) {
            $id = 40 + $index;
            $sources[] = $source($id, 'revenue', $cents) + ['fund_release' => ['mode' => 'capital', 'operation' => $cents < 0 ? 'reverse' : 'release',
                'receipt_line_id' => 60, 'cost_line_id' => $cost, 'capital_endowment' => false]];
            $decisions['line:' . $id] = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['receipt' => ['line_id' => 60]] + ($regime === 'exempt' ? ['claim_exemption' => true]
                : ['claim_exemption' => false, 'asset_purpose' => true, 'income_treatment' => $regime === 'taxed' ? 'separate_taxable_income' : 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad'])];
        }
        $id = static fn (int $line): string => 'line:' . $line;

        return [['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => $sources],
            ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], 'activities' => array_fill_keys([1, 2], ['evidence' => 'Syntetická činnost']), 'decisions' => $decisions, 'funding_sources' => [],
                'funding_costs' => array_map(static fn (array $pool): array => ['anchor' => $id($pool[0]), 'members' => array_map($id, $pool), 'evidence' => 'Syntetický fond'], $pools), 'funding' => $funding]];
    }
}
