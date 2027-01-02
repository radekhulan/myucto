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
    private const EXCEEDED = 'zůstává z hrazeného nákladu uznatelná vyšší část';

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
            'zčásti uznatelný, oprava téhož dokladu v jiné činnosti' => [[8 => [-50000, -30000, 'cost', 2]] + $partial, $exempt, [1 => $cost(1), 8 => $of('hrazený')], false],
            'oprava téhož dokladu v činnosti, kde má vlastní náklad' => [[2 => [70000, 70000, 'cost', 2], 8 => [-50000, -30000, 'cost', 2]] + $partial, $exempt, [1 => $cost(1), 8 => ['misplaced' => false] + $of('hrazený')], true],
            'storno dřívějšího zápisu téhož dokladu' => [$partial, $exempt, [1 => $cost(1), 8 => ['earlier' => true] + $of('hrazený')], true],
            'oprava jiné činnosti' => [[8 => [-50000, -30000, 'cost', 2]] + $partial, $exempt, [], true],
        ] as $name => [$costs, $releases, $origins, $passes]) {
            $input = $this->input($costs, [], $releases, []);
            $stored = $this->outcome($input, false, $origins);
            self::assertIsArray($stored, $name . ': ' . json_encode($stored, JSON_UNESCAPED_UNICODE));
            $new = $this->outcome($input, true, $origins);
            if ($passes) self::assertSame($stored, $new, $name);
            else self::assertStringContainsString(str_contains($name, 'v jiné činnosti') ? 'má ale jiný druh činnosti' : 'není v žádném fondu nákladů', is_string($new) ? $new : 'prošlo', $name);
        }
        // Cesta z hlášky projde: oprava jiného nákladu patří do fondu jen z oprav (1 000 − 600 + 300).
        self::assertSame(70000, $this->outcome($this->input($partial, [], $exempt, [[8]]), true, [])['assessed_result_cents']);
    }

    /**
     * Mez po hrazených dokladech: uznatelný zbytek dokladu po čerpání a opravách nesmí převýšit jeho nezaplacenou částku. Základ uvádí, kolik
     * vyjde po doplnění uznatelné části čerpání (nebo snížení uznatelné části nákladu); null = bez opravy zadání projde.
     */
    public function testDeductibleRestOfCorrectedDocumentIsLimited(): void
    {
        $linked = static fn (string $document): array => ['document' => $document, 'linked' => true, 'earlier' => false, 'offset' => false];
        $own = static fn (int ...$lines): array => array_fill_keys($lines, ['document' => 'A', 'linked' => false, 'earlier' => false, 'offset' => false]);
        $pair = [1 => [100000, 60000], 8 => [-50000, -30000]];
        $energy = $paid = [];
        for ($line = 1; $line <= 12; ++$line) [$energy[$line], $paid[]] = [[20000, 20000], [$line, 17500, 17500]];
        $energy[20] = [-30000, -30000];
        foreach ([
            // název => [náklady, vazby, čerpání modulu, fond, původ, odmítne, základ po zadání]
            'jediný náklad' => [$pair, [[1, 40000, 0]], [], [1, 8], [], true, null],
            'jediný náklad, správná část' => [$pair, [[1, 40000, 20000]], [], [1, 8], [], false, 90000],
            'cizí nehrazený náklad mez nezvyšuje' => [$pair + [2 => [50000, 0]], [[1, 40000, 0]], [], [1, 2, 8], [], true, null],
            'cizí nehrazený náklad, správná část' => [$pair + [2 => [50000, 0]], [[1, 40000, 20000]], [], [1, 2, 8], [], false, 90000],
            'čerpání modulu fondů' => [$pair, [[3, 1000, 1000]], [[1, 40000, 'exempt']], [1, 8], [], true, null],
            'čerpání modulu, snížená uznatelná část' => [[1 => [100000, 40000], 8 => [-50000, -30000]], [[3, 1000, 1000]], [[1, 40000, 'exempt']], [1, 8], [], false, 90000],
            'zdaněné čerpání modulu nekrátí' => [$pair, [[3, 1000, 1000]], [[1, 40000, 'taxed']], [1, 8], [], false, 110000],
            'druhý hrazený náklad neuznatelný' => [$pair + [2 => [100000, 0]], [[1, 40000, 0], [2, 10000, 0]], [], [1, 2, 8], [], true, null],
            'druhý hrazený náklad uznatelný zčásti' => [$pair + [2 => [100000, 60000]], [[1, 40000, 0], [2, 10000, 6000]], [], [1, 2, 8], [], true, null],
            'nejhorší je jen část opravy' => [[1 => [100000, 60000], 2 => [100000, 100000], 8 => [-90000, -60000]], [[1, 40000, 0]], [], [1, 2, 8], [], true, null],
            'oprava s vazbou na nehrazený náklad' => [$pair + [2 => [100000, 60000]], [[1, 40000, 0]], [], [1, 2, 8], [8 => $linked('doklad 2')], false, 10000],
            'oprava s vazbou na druhý hrazený náklad' => [$pair + [2 => [100000, 60000]], [[1, 40000, 0], [2, 10000, 0]], [], [1, 2, 8], [8 => $linked('doklad 2')], false, 10000],
            'haléř ze zaokrouhlení poměrných částí' => [[1 => [100001, 60001], 2 => [100001, 60001], 8 => [-40004, -24002]], [[1, 60004, 36002], [2, 60004, 36002]], [], [1, 2, 8], [], false, 76004],
            'dva haléře už ne' => [[1 => [100001, 60002], 2 => [100001, 60002], 8 => [-40004, -24002]], [[1, 60004, 36002], [2, 60004, 36002]], [], [1, 2, 8], [], true, null],
            'plně uznatelné doklady s vyúčtováním' => [$energy, $paid, [], [...range(1, 12), 20], [], false, 100000],
        ] as $name => [$costs, $links, $releases, $pool, $origins, $refused, $base]) {
            // Řádek 3 drží financování tam, kde na zkoumaný náklad čerpá jen modul fondů.
            if ($links === [[3, 1000, 1000]]) $costs[3] = [1000, 1000];
            $new = $this->outcome($this->input($costs, $links, $releases, [$pool]), true, $origins);
            if ($refused) self::assertStringContainsString(self::EXCEEDED, is_string($new) ? $new : 'prošlo', $name);
            else self::assertSame($base, is_array($new) ? $new['assessed_result_cents'] : $new, $name);
        }
        // Řádky jednoho dokladu se počítají spolu: nehrazený řádek téhož dokladu mez zvyšuje.
        self::assertIsArray($this->outcome($this->input($pair + [2 => [50000, 0]], [[1, 40000, 0]], [], [[1, 2, 8]]), true, $own(1, 2)));
        // Přepočet dřívějšího posouzení mez nepoužije.
        self::assertSame(70000, $this->outcome($this->input($pair + [2 => [50000, 0]], [[1, 40000, 0]], [], [[1, 2, 8]]), false, [])['assessed_result_cents']);
    }

    /** Čerpání nad náklad po opravě, které kryje jen cizí nehrazený náklad ve fondu, základ jen zvýší a projde; v ročním testu by mohlo změnit výsledek činnosti, proto se odmítne. */
    public function testOverdrawnCorrectedCostIsRefusedOnlyInAnnualTest(): void
    {
        $costs = static fn (string $title): array => [1 => [100000, 100000, $title], 2 => [50000, 0, $title], 8 => [-50000, -50000, $title]];
        self::assertSame(110000, $this->outcome($this->input($costs('cost'), [[1, 60000, 60000]], [], [[1, 2, 8]]), true, [])['assessed_result_cents']);
        $tested = $this->input($costs('nonbusiness_cost'), [[1, 60000, 60000]], [], [[1, 2, 8]]);
        self::assertIsArray($this->outcome($tested, false, []));
        $refused = $this->outcome($tested, true, []);
        self::assertStringContainsString('činnost je v ročním testu', is_string($refused) ? $refused : 'prošlo');
        self::assertIsArray($this->outcome($this->input($costs('nonbusiness_cost'), [[1, 50000, 50000]], [], [[1, 2, 8]]), true, []));
    }

    /**
     * Čerpání nad náklad po opravě by otočilo roční test: činnost má dar 300, náklad 500 s opravou −300 a další náklad 400. Dotace 500 místo nejvýš 200
     * dá činnosti zisk, dar se zdaní a náklad 500 jiné činnosti, který hradí, zůstane uznatelný celý. Základ je 700 místo správných 800.
     */
    public function testOverdrawnCorrectedCostCannotTurnAnnualTest(): void
    {
        $input = function (int $drawn): array {
            [$facts, $assessment] = $this->input([1 => [50000, 50000, 'nonbusiness_cost'], 2 => [40000, 40000, 'nonbusiness_cost'], 3 => [50000, 50000, 'cost', 2], 8 => [-30000, -30000, 'nonbusiness_cost']],
                [[1, $drawn, $drawn]], [], [[1, 2, 8]]);
            $facts['sources'][] = ['id' => 'line:30', 'line_id' => 30, 'kind' => 'revenue', 'amount_cents' => 30000, 'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject', 'account_code' => '682'];
            $assessment['decisions']['line:30'] = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false, 'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad']];
            $assessment['funding'][] = ['source_id' => 'line:30', 'cost_id' => 'line:3', 'amount_cents' => 30000, 'deductible_funded_cents' => 30000, 'evidence' => 'Syntetické použití daru'];

            return [$facts, $assessment];
        };
        $before = $this->outcome($input(50000), false, []);
        self::assertSame(70000, is_array($before) ? $before['assessed_result_cents'] : $before);
        $refused = $this->outcome($input(50000), true, []);
        self::assertStringContainsString('činnost je v ročním testu', is_string($refused) ? $refused : 'prošlo');
        $allowed = $this->outcome($input(20000), true, []);
        self::assertSame(80000, is_array($allowed) ? $allowed['assessed_result_cents'] : $allowed);
    }

    /**
     * Dar v ročním testu hradí náklad své činnosti (kruh). Čerpání nad náklad po opravě kruhu vezme jediné řešení, zadání proto odmítne už kontrola
     * kruhu; s čerpáním v mezích projde.
     */
    public function testOverdrawnCorrectedCostInCycleIsRefused(): void
    {
        $input = function (int $drawn): array {
            [$facts, $assessment] = $this->input([1 => [50000, 50000, 'nonbusiness_cost'], 2 => [30000, 30000, 'nonbusiness_cost'], 3 => [50000, 50000, 'nonbusiness_cost'], 8 => [-30000, -30000, 'nonbusiness_cost']],
                [[1, $drawn, $drawn]], [], [[1, 2, 8]]);
            $facts['sources'][] = ['id' => 'line:30', 'line_id' => 30, 'kind' => 'revenue', 'amount_cents' => 30000, 'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject', 'account_code' => '682'];
            $assessment['decisions']['line:30'] = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false, 'income_treatment' => 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad']];
            $assessment['funding'][] = ['source_id' => 'line:30', 'cost_id' => 'line:3', 'amount_cents' => 30000, 'deductible_funded_cents' => 30000, 'evidence' => 'Syntetické použití daru'];

            return [$facts, $assessment];
        };
        foreach ([false, true] as $new) {
            $refused = $this->outcome($input(50000), $new, []);
            self::assertStringContainsString('Kruhová závislost', is_string($refused) ? $refused : 'prošlo');
            $allowed = $this->outcome($input(20000), $new, []);
            self::assertSame(100000, is_array($allowed) ? $allowed['assessed_result_cents'] : $allowed);
        }
    }

    /**
     * Oprava bez vazby k více zčásti uznatelným fakturám: společný fond nutí krátit obě faktury, jako by oprava patřila celá ke každé.
     * Rady z hlášky projdou a vyšší daň nevynucují: s vazbou i po rozdělení na doklady stačí dohromady uznatelná část čerpání 200.
     */
    public function testAdviceForUnlinkedCorrectionOfMoreInvoicesCanBeFollowed(): void
    {
        $costs = [1 => [100000, 60000], 2 => [100000, 60000]];
        $links = static fn (int $first, int $second): array => [[1, 40000, $first], [2, 40000, $second]];
        $correction = [8 => [-50000, -30000]];
        $correct = 100000 - (2 * 60000 - 30000 - 20000);
        foreach ([[20000, 0], [0, 20000], [10000, 10000]] as [$first, $second]) {
            $refused = $this->outcome($this->input($costs + $correction, $links($first, $second), [], [[1, 2, 8]]), true, []);
            self::assertStringContainsString(self::EXCEEDED, is_string($refused) ? $refused : 'prošlo');
            self::assertStringContainsString('rozdělte na řádky podle dokladů', (string) $refused);
        }
        // Vazba na první fakturu.
        $linked = $this->outcome($this->input($costs + $correction, $links(20000, 0), [], [[1, 2, 8]]), true, [8 => ['document' => 'doklad 1', 'linked' => true, 'earlier' => false, 'offset' => false]]);
        self::assertSame($correct, is_array($linked) ? $linked['assessed_result_cents'] : $linked);
        // Rozdělení půl na půl, každá faktura se svou částí ve svém fondu.
        $split = $this->outcome($this->input($costs + [7 => [-25000, -15000], 8 => [-25000, -15000]], $links(10000, 10000), [], [[1, 7], [2, 8]]), true, []);
        self::assertSame($correct, is_array($split) ? $split['assessed_result_cents'] : $split);
    }

    /**
     * Náhodné malé fondy: co pravidla pustí, nemá nižší základ, než jaký nejméně vyjde při skutečném rozdělení opravy mezi doklady. Nejnižší přípustný základ
     * dokladu odečte nejvýš jeho uznatelnou část po opravě a u hrazeného nejvýš to, co z něj po opravě nezaplatily krátící zdroje. Nehrazený doklad mez neposuzuje.
     */
    public function testAcceptedPoolNeverGivesLowerBaseThanTrueSplit(): void
    {
        mt_srand(20270101);
        $accepted = $refused = $lowerBefore = 0;
        for ($round = 0; $round < 250; ++$round) {
            $costs = $links = $releases = $truth = $origins = [];
            $count = mt_rand(1, 3);
            for ($line = 1; $line <= $count; ++$line) {
                $amount = mt_rand(5, 10) * 10000;
                $deductible = [0, $amount, intdiv($amount * mt_rand(1, 9), 10)][mt_rand(0, 2)];
                $drawn = mt_rand(0, 3) === 0 ? 0 : intdiv($amount * mt_rand(1, 6), 10);
                $costs[$line] = [$amount, $deductible];
                $truth[$line] = [$amount - $drawn, $deductible];
                if ($drawn === 0) continue;
                if (mt_rand(0, 3) === 0) $releases[] = [$line, $drawn, 'exempt'];
                else $links[] = [$line, $drawn, mt_rand(0, 1) === 0 ? max(0, $drawn + $deductible - $amount) : mt_rand(max(0, $drawn + $deductible - $amount), min($drawn, $deductible))];
            }
            $costs[5] = [10000, 10000];
            $links[] = [5, 1000, 1000];
            for ($line = 7; $line <= 8; ++$line) {
                if ($line === 7 && mt_rand(0, 1) === 0) continue;
                // Oprava nejvýš 40 % nejmenšího dokladu, aby dvě opravy žádný doklad nepřevýšily; u dokladu neklesne uznatelná část pod nulu.
                $amount = mt_rand(1, 2) * 10000;
                $deductible = intdiv($amount * mt_rand(0, 10), 10);
                $costs[$line] = [-$amount, -$deductible];
                if (mt_rand(0, 2) === 0) {
                    $document = mt_rand(1, $count);
                    $origins[$line] = ['document' => 'doklad ' . $document, 'linked' => true, 'earlier' => false, 'offset' => false];
                    $truth[$document] = [$truth[$document][0] - $amount, $truth[$document][1] - $deductible];
                    continue;
                }
                $left = [$amount, $deductible];
                foreach (range(1, $count) as $document) {
                    $share = $document === $count ? $left : [0, 0];
                    if ($document !== $count) {
                        $tenths = mt_rand(0, 10);
                        $share = [min($left[0], intdiv($amount * $tenths, 10)), min($left[1], intdiv($deductible * $tenths, 10))];
                    }
                    $left = [$left[0] - $share[0], $left[1] - $share[1]];
                    $truth[$document] = [$truth[$document][0] - $share[0], $truth[$document][1] - $share[1]];
                }
            }
            // Zadání, ve kterém by oprava snížila uznatelnou část dokladu pod nulu, neodpovídá žádné skutečnosti.
            if (min(array_column($truth, 1)) < 0) continue;
            $lowest = 100000 - 9000;
            $funded = array_column([...$links, ...$releases], 0);
            foreach ($truth as $line => [$unpaid, $deductible]) $lowest -= in_array($line, $funded, true) ? max(0, min($unpaid, $deductible)) : $deductible;
            $input = $this->input($costs, $links, $releases, [array_values(array_diff(array_keys($costs), [5]))]);
            $before = $this->outcome($input, false, $origins);
            if (is_array($before) && $before['assessed_result_cents'] < $lowest) ++$lowerBefore;
            $new = $this->outcome($input, true, $origins);
            if (is_string($new)) {
                ++$refused;
                continue;
            }
            ++$accepted;
            self::assertGreaterThanOrEqual($lowest, $new['assessed_result_cents'], json_encode([$costs, $links, $releases, $truth, $origins]));
        }
        self::assertGreaterThan(30, $accepted);
        self::assertGreaterThan(30, $refused);
        self::assertGreaterThan(10, $lowerBefore, 'Bez mezí by některé z fondů základ snížily.');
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

            public function misplaced(array $lineIds): array
            {
                return array_values(array_filter($lineIds, fn (int $line): bool => $this->origins[$line]['misplaced'] ?? true));
            }
        };
        try {
            return J6CalculatorFactory::legacy()->calculate($input[0], $input[1], $new, $known);
        } catch (NonprofitTaxAssessmentException $error) {
            return $error->getMessage();
        }
    }

    /**
     * @param array<int,array{0:int,1:int,2?:string,3?:int}> $costs řádek (1 až 99) => [částka, uznatelná část, titul, činnost]
     * @param list<array{int,int,int}> $links náklad, čerpání dotace, uznatelná část čerpání
     * @param list<array{int,int,string}> $releases čerpání modulu fondů: náklad, částka (záporná = řízené storno), exempt | taxed | tested
     * @param list<list<int>> $pools fondy nákladů, první člen je kotva
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private function input(array $costs, array $links, array $releases, array $pools): array
    {
        $source = static fn (int $line, string $kind, int $cents): array => ['id' => 'line:' . $line, 'line_id' => $line, 'kind' => $kind, 'amount_cents' => $cents,
            'activity' => 'main', 'activity_kind_id' => 1, 'tax_regime' => 'subject', 'account_code' => '518'];
        $sources = [$source(100, 'revenue', 100000)];
        $decisions = ['line:100' => ['title' => 'rent', 'evidence' => 'Syntetický nájem']];
        foreach ($costs as $line => $cost) {
            $sources[] = ['activity_kind_id' => $cost[3] ?? 1] + $source($line, 'expense', $cost[0]);
            $decisions['line:' . $line] = ['title' => $cost[2] ?? 'cost', 'evidence' => 'Syntetický náklad', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => $cost[1]];
        }
        $funding = [];
        foreach ($links as $index => [$cost, $cents, $part]) {
            $id = 200 + $index;
            $sources[] = $source($id, 'revenue', $cents);
            $decisions['line:' . $id] = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace', 'facts' => ['public_budget' => true]];
            $funding[] = ['source_id' => 'line:' . $id, 'cost_id' => 'line:' . $cost, 'amount_cents' => $cents, 'deductible_funded_cents' => $part, 'evidence' => 'Syntetické použití'];
        }
        foreach ($releases as $index => [$cost, $cents, $regime]) {
            $id = 400 + $index;
            $sources[] = $source($id, 'revenue', $cents) + ['fund_release' => ['mode' => 'capital', 'operation' => $cents < 0 ? 'reverse' : 'release',
                'receipt_line_id' => 600, 'cost_line_id' => $cost, 'capital_endowment' => false]];
            $decisions['line:' . $id] = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['receipt' => ['line_id' => 600]] + ($regime === 'exempt' ? ['claim_exemption' => true]
                : ['claim_exemption' => false, 'asset_purpose' => true, 'income_treatment' => $regime === 'taxed' ? 'separate_taxable_income' : 'nonbusiness_activity', 'income_attribution_evidence' => 'Syntetický doklad'])];
        }
        $id = static fn (int $line): string => 'line:' . $line;

        return [['period' => ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], 'sources' => $sources],
            ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], 'activities' => array_fill_keys([1, 2], ['evidence' => 'Syntetická činnost']), 'decisions' => $decisions, 'funding_sources' => [],
                'funding_costs' => array_map(static fn (array $pool): array => ['anchor' => $id($pool[0]), 'members' => array_map($id, $pool), 'evidence' => 'Syntetický fond'], $pools), 'funding' => $funding]];
    }
}
