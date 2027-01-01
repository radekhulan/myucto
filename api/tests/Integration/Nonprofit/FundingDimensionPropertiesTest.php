<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Tests\Support\FundingDimensionFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Obecné podmínky rozdělení nákladu mezi zdroje z dimenzí (#403, V1 až V5) na náhodně skládaných dokladech: faktury se slevou, dobropisem
 * a přeúčtováním, interní doklady, storna a storna storen. Očekávání se počítá z řádků plánu, ne z výpočtu, který se zkouší.
 */
#[Group('integration')]
final class FundingDimensionPropertiesTest extends TestCase
{
    use FundingDimensionFixture;

    private const ACCOUNTS = ['501', '502', '518', '549'];

    /** Zdroje, které se nepřekrývají a dohromady pokryjí všechny hodnoty a účty: název => [akce, středisko, účty]. */
    private const SPLITS = [
        'akce' => ['A' => [['A'], [], []], 'B' => [['B'], [], []]],
        'akce a středisko' => ['AS' => [['A'], ['S'], []], 'AT' => [['A'], ['T'], []], 'BS' => [['B'], ['S'], []], 'BT' => [['B'], ['T'], []]],
        'akce a účty' => ['A50' => [['A'], [], ['501', '502']], 'A5x' => [['A'], [], ['518', '549']], 'B1' => [['B'], [], ['501', '518']], 'B2' => [['B'], [], ['502', '549']]],
    ];

    protected function setUp(): void
    {
        $this->openFixture();
    }

    protected function tearDown(): void
    {
        $this->closeFixture();
    }

    /** V1 a druhá půlka V3: nepřekrývající se zdroje dají dohromady čistou částku každého dokladu a přečerpání nehlásí. */
    #[TestWith(['akce', 1])]
    #[TestWith(['akce', 2])]
    #[TestWith(['akce a středisko', 3])]
    #[TestWith(['akce a středisko', 4])]
    #[TestWith(['akce a účty', 5])]
    #[TestWith(['akce a účty', 6])]
    public function testDisjointSourcesAddUpToNetCosts(string $split, int $seed): void
    {
        $plan = self::plan($seed);
        $expected = $this->build($plan);
        $sources = $this->sources(self::SPLITS[$split]);
        $claims = $this->read($sources);
        $docs = array_combine(array_keys($expected), $plan);
        foreach ($expected as $key => $cents) {
            self::assertSame($cents, array_sum(array_map(array_sum(...), $claims['cents'][$key] ?? [])), $key . ' ' . json_encode($docs[$key]));
        }
        self::assertSame([], $claims['overclaimed']);
    }

    /** Překryv zdrojů, ručních částek a vazeb na řádky dá totéž co vyzkoušení všech skupin zdrojů: hlásí se právě to, co se nevejde, a volno řádku je přesné. */
    public function testOverlapsMatchEveryGroupOfSources(): void
    {
        $this->sources(['A' => [['A'], [], []]]);
        $engine = $this->claims();
        $overlaps = new \ReflectionMethod($engine, 'overlaps');
        $meets = [];
        foreach (range(1, 5) as $a) foreach (range(1, 5) as $b) $meets["$a/$b"] = true;
        (new \ReflectionProperty($engine, 'matched'))->setValue($engine, $meets);
        mt_srand(403);
        $seen = [0, 0];
        for ($round = 0; $round < 20000; ++$round) {
            $count = mt_rand(1, 5);
            $lines = $spread = $claims = [];
            foreach (range(1, mt_rand(1, 5)) as $line) {
                $on = array_values(array_filter(range(1, $count), static fn(): bool => mt_rand(0, 1) === 1));
                $cents = mt_rand(1, 6);
                $lines[$line] = [$on, $cents, mt_rand(0, 2) === 0 ? mt_rand(1, $cents) : 0];
                $spread[$line] = [array_combine($on, array_map(static fn(int $id): array => [$id, $cents], $on)), $cents, [], $lines[$line][2]];
            }
            foreach (range(1, $count) as $id) $claims[$id] = ['claimed_cents' => mt_rand(0, 8)];
            $free = array_map(static fn(array $line): int => $line[1] - $line[2], $lines);
            $fits = true;
            for ($mask = 1; $mask < 1 << $count; ++$mask) {
                $ids = array_filter(range(1, $count), static fn(int $id): bool => ($mask >> $id - 1 & 1) === 1);
                $mine = array_filter($lines, static fn(array $line): bool => array_intersect($line[0], $ids) !== []);
                $room = array_sum(array_column($mine, 1)) - array_sum(array_column($mine, 2)) - array_sum(array_map(static fn(int $id): int => $claims[$id]['claimed_cents'], $ids));
                $fits = $fits && $room >= 0;
                foreach ($mine as $line => $_) $free[$line] = min($free[$line], $room);
            }
            [$reported, , $offered] = $overlaps->invoke($engine, $claims, $spread, 0);
            // Zdroj, který sám nárokuje víc, než na kolik dosáhne, hlídá jeho vlastní strop; tady jde o společný nárok a vazby.
            if (array_any($claims, static fn(array $row, int $id): bool => $row['claimed_cents'] > array_sum(array_map(static fn(array $line): int => in_array($id, $line[0], true) ? $line[1] : 0, $lines)))) continue;
            ++$seen[(int) $fits];
            $case = json_encode([$lines, $claims, $reported, $offered]);
            self::assertSame($fits, $reported === [], $case);
            if ($fits) self::assertSame($free, $offered, $case);
        }
        self::assertGreaterThan(1000, min($seen));
    }

    /** V2: čísla účtů, pořadí řádků ani pořadí zdrojů o nároku nerozhodují. */
    #[TestWith(['akce', 1])]
    #[TestWith(['akce', 2])]
    #[TestWith(['akce a středisko', 3])]
    #[TestWith(['akce a středisko', 4])]
    #[TestWith(['akce a účty', 5])]
    #[TestWith(['akce a účty', 6])]
    public function testOrderDoesNotMatter(string $split, int $seed): void
    {
        $plan = self::plan($seed);
        $results = [];
        foreach ([[self::ACCOUNTS, false], [['518', '549', '501', '502'], true], [['549', '518', '502', '501'], false]] as [$codes, $reversed]) {
            $this->closeFixture();
            $this->openFixture();
            $codes = array_combine(self::ACCOUNTS, $codes);
            $keys = array_flip(array_keys($this->build($plan, $codes, $reversed)));
            $sources = array_map(static fn(array $source): array => [$source[0], $source[1], array_map(static fn(string $code): string => $codes[$code], $source[2])], self::SPLITS[$split]);
            $claims = $this->read($this->sources($sources, $reversed))['cents'];
            $result = [];
            foreach ($claims as $key => $rows) foreach ($rows as $source => $accounts) $result[$keys[$key]][$source] = array_sum($accounts);
            foreach ($result as &$rows) {
                $rows = array_filter($rows);
                ksort($rows);
            }
            unset($rows);
            ksort($result);
            $results[] = array_filter($result);
        }
        self::assertNotSame([], $results[0]);
        self::assertSame($results[0], $results[1]);
        self::assertSame($results[0], $results[2]);
    }

    /** Slevu faktury na účtu, který žádný ze zdrojů nemá, neodečte žádný z nich, oba ji ale ukážou. */
    public function testDiscountOutsideAccountsIsPointedOutToBothSources(): void
    {
        $this->post([['501', 100, ['A']], ['518', 100, ['A']], ['549', -50, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $sources = $this->sources(['nižší' => [['A'], [], ['501']], 'vyšší' => [['A'], [], ['518']]]);
        self::assertSame(['nižší' => 10000, 'vyšší' => 10000], array_map(array_sum(...), array_values($this->read($sources)['cents'])[0]));
        foreach (array_keys($sources) as $source) self::assertSame(['discount_elsewhere' => 50], $this->reasonCents($source));
    }

    /** V3: vedle zdroje A stojí zdroj A i B. Na každém dokladu, kde má A kladný nárok, se překryv hlásí u obou; ruční nula ho odstraní. */
    #[TestWith([7])]
    #[TestWith([8])]
    #[TestWith([9])]
    public function testOverlapIsAlwaysReported(int $seed): void
    {
        $this->build(self::plan($seed));
        $sources = $this->sources(['A' => [['A'], [], []], 'oba' => [['A', 'B'], [], []]]);
        $claims = $this->read($sources);
        $hit = 0;
        foreach ($claims['cents'] as $key => $rows) {
            if (array_sum($rows['A'] ?? []) <= 0) continue;
            self::assertSame(['A', 'oba'], $claims['overclaimed'][$key] ?? [], $key);
            ++$hit;
        }
        self::assertGreaterThan(10, $hit);
    }

    /** V4: přeúčtování beze změny nic nezmění a doklad se svým stornem dá nulu. */
    public function testNeutralPostingsChangeNothing(): void
    {
        $plan = self::plan(10);
        $this->build($plan);
        $sources = $this->sources(self::SPLITS['akce a účty']);
        $before = $this->read($sources)['cents'];
        foreach (self::ACCOUNTS as $account) $this->internal($this->post([[$account, 750, ['A', 'S']], [$account, -750, ['A', 'S']]], '2026-12-01')[0]);
        $entries = $this->pdo->query("SELECT doc_id, MIN(entry_id) FROM journal_document_postings WHERE supplier_id = {$this->supplier} AND doc_type = 'purchase_invoice' GROUP BY doc_id")->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertNotSame([], $entries);
        foreach (array_keys($entries) as $invoice) $this->attach((int) $invoice, $this->post([['518', 750, ['B', 'T']], ['518', -750, ['B', 'T']]], '2026-12-01')[0]);
        self::assertEquals($before, $this->read($sources)['cents']);

        [$entry] = $this->post([['518', 1000, ['A', 'S']], ['501', -300, ['B', 'T']], ['502', 40, ['A', 'T']]], '2026-12-02');
        $key = 'internal_document:' . $this->internal($entry);
        self::assertSame(74000, array_sum(array_map(array_sum(...), $this->read($sources)['cents'][$key])));
        $this->reverse($entry, '2026-12-03');
        self::assertEquals($before, $this->read($sources)['cents']);
    }

    /** V5: přesun z B na A interním dokladem zvedne A a sníží B o tutéž částku, ať přesouvá celý náklad, část, nebo mění i účet. */
    #[TestWith(['518', '518'])]
    #[TestWith(['518', '501'])]
    #[TestWith(['501', '549'])]
    public function testMoveChangesBothSourcesByTheSameAmount(string $from, string $to): void
    {
        $this->build(self::plan(11));
        $sources = $this->sources(self::SPLITS['akce']);
        $sum = function () use ($sources): array {
            $out = ['A' => 0, 'B' => 0];
            foreach ($this->read($sources)['cents'] as $rows) foreach ($rows as $source => $accounts) $out[$source] += array_sum($accounts);
            return $out;
        };
        foreach ([100000, 33333, 1] as $cents) {
            $before = $sum();
            $this->internal($this->post([[$to, $cents / 100, ['A', 'S']], [$from, -$cents / 100, ['B', 'S']]], '2026-12-05')[0]);
            self::assertSame(['A' => $before['A'] + $cents, 'B' => $before['B'] - $cents], $sum());
        }
    }

    /**
     * Plán dokladů: `lines` první zápis, `more` další zápisy téhož dokladu, `note` dobropis, `reversals` počet storen za sebou.
     * Každý řádek má akci i středisko.
     *
     * @return list<array{invoice:bool,lines:list<array{0:string,1:int,2:string,3:string}>,more:list<array{0:string,1:int,2:string,3:string}>,note:list<array{0:string,1:int,2:string,3:string}>,reversals:int}>
     */
    private static function plan(int $seed): array
    {
        mt_srand($seed * 7919);
        $pick = static fn(array $from): mixed => $from[mt_rand(0, count($from) - 1)];
        $line = static fn(int $cents): array => [$pick(self::ACCOUNTS), $cents, $pick(['A', 'A1', 'B']), $pick(['S', 'T'])];
        $sum = static fn(array $lines): int => array_sum(array_column($lines, 1));
        $plan = [];
        for ($i = 0; $i < 60; ++$i) {
            $doc = ['invoice' => $i % 3 > 0, 'lines' => [], 'more' => [], 'note' => [], 'reversals' => 0];
            for ($n = mt_rand(1, 4); $n > 0; --$n) $doc['lines'][] = $line(mt_rand(1, 90000));
            // Sleva v dokladu, u interního dokladu přesun části nákladu.
            if ($i % 4 === 0) $doc['lines'][] = $line(-mt_rand(1, 60000));
            if ($i % 5 === 0) {
                $cents = mt_rand(1, 90000);
                $doc['more'] = [$line($cents), $line(-$cents)];
            }
            $total = $sum([...$doc['lines'], ...$doc['more']]);
            if ($doc['invoice'] && $i % 2 === 0 && $total > 10) {
                $cents = mt_rand(1, $total);
                $first = mt_rand(0, $cents);
                $doc['note'] = [$line(-$first), $line($first - $cents)];
            } elseif ($i % 7 === 0) {
                $doc['reversals'] = mt_rand(1, 3);
            }
            $plan[] = $doc;
        }
        return $plan;
    }

    /** Zaúčtuje plán. @param ?array<string,string> $codes záměna čísel účtů @return array<string,int> klíč dokladu => čistá částka v haléřích */
    private function build(array $plan, ?array $codes = null, bool $reversed = false): array
    {
        $lines = static function (array $rows) use ($codes, $reversed): array {
            $rows = array_map(static fn(array $row): array => [$codes[$row[0]] ?? $row[0], $row[1] / 100, [$row[2], $row[3]]], array_values(array_filter($rows, static fn(array $row): bool => $row[1] !== 0)));
            return $reversed ? array_reverse($rows) : $rows;
        };
        $out = [];
        foreach ($plan as $doc) {
            $sum = array_sum(array_column([...$doc['lines'], ...$doc['note']], 1));
            if ($doc['invoice']) {
                $invoice = $this->invoice();
                [$entry] = $this->post($lines($doc['lines']), '2026-06-01', ['purchase_invoice', $invoice]);
                $this->attach($invoice, $entry);
                if ($doc['more'] !== []) $this->attach($invoice, $this->post($lines($doc['more']), '2026-06-02')[0]);
                if ($lines($doc['note']) !== []) $this->post($lines($doc['note']), '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
                $key = "purchase_invoice:$invoice";
            } else {
                [$entry] = $this->post($lines([...$doc['lines'], ...$doc['more']]));
                $key = 'internal_document:' . $this->internal($entry);
            }
            for ($n = 0, $last = $entry; $n < $doc['reversals']; ++$n) $last = $this->reverse($last, '2026-08-0' . ($n + 1));
            // Storno ruší první zápis; přeúčtování druhým zápisem dává dohromady nulu.
            $out[$key] = $doc['reversals'] % 2 === 1 ? 0 : $sum;
        }
        return $out;
    }

    /** @param array<string,array{0:list<string>,1:list<string>,2:list<string>}> $split @return array<int,string> zdroj => název */
    private function sources(array $split, bool $reversed = false): array
    {
        $out = [];
        foreach ($reversed ? array_reverse($split, true) : $split as $name => [$action, $center, $accounts]) $out[$this->grant([...$action, ...$center], [], ['account_prefixes' => $accounts, 'action_account_prefixes' => $accounts])] = $name;
        return $out;
    }

    /** @param array<int,string> $sources @return array{cents:array<string,array<string,array<int,int>>>,overclaimed:array<string,list<string>>} doklad => zdroj => účet => haléře */
    private function read(array $sources): array
    {
        $cents = $overclaimed = [];
        foreach ($this->claims()->claims(array_keys($sources)) as $claim) {
            $name = $sources[$claim['source_id']];
            if ($claim['claimed_cents'] !== 0) $cents[$claim['document_key']][$name][$claim['account_id']] = $claim['claimed_cents'];
            if (isset($claim['reasons']['overclaimed'])) $overclaimed[$claim['document_key']][$name] = $name;
        }
        foreach ($overclaimed as &$names) {
            sort($names);
        }
        unset($names);
        ksort($cents);
        return ['cents' => $cents, 'overclaimed' => $overclaimed];
    }
}
