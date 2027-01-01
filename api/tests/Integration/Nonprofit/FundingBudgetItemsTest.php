<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaimMath;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Položky rozpočtu zdroje a jejich limity v uznatelné dotaci (#403). */
#[Group('integration')]
final class FundingBudgetItemsTest extends TestCase
{
    use FundingDimensionFixture;

    protected function setUp(): void
    {
        $this->openFixture();
    }

    protected function tearDown(): void
    {
        $this->closeFixture();
    }

    /** @param list<string> $prefixes */
    private static function item(string $title, array $prefixes, ?int $cents = null, string|int|null $percent = null): array
    {
        return ['title' => $title, 'account_prefixes' => $prefixes, 'limit_cents' => $cents, 'limit_percent' => $percent];
    }

    /** Uznatelná dotace zdroje s vazbami; dávka přehledu, přehled i detail dávají totéž. */
    private function linked(int $source): array
    {
        $totals = $this->detail($source)['totals'];
        self::assertSame($totals, $this->work->sourceTotals($this->supplier, $this->periods[2026], [$source])['sources'][0]['totals']);
        $overview = array_column($this->work->overview($this->supplier, $this->periods[2026])['sources'], null, 'id')[$source];
        self::assertSame([$totals, false], [$overview['totals'], $overview['costs_pending']]);
        self::assertArrayNotHasKey('dimension', $totals);
        return $totals['eligible'];
    }

    private function preview(int $source, array $override): array
    {
        return $this->work->preview($this->supplier, $this->periods[2026], $source, $this->input($override), $this->detail($source)['source']['row_version'], [], $this->actor);
    }

    private function update(int $source, array $override): array
    {
        return $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($override), $this->detail($source)['source']['row_version'], '', $this->actor)['source'];
    }

    /** Příklad z #403: materiál 21 000 s limitem 30 % z 60 000, hrazeno po limitech 47 000, k vrácení 13 000. */
    public function testWholeExample(): void
    {
        [, [$income]] = $this->post([['691', -60000]]);
        $this->bill([['501', 21000, ['A', 'S']], ['518', 29000, ['A', 'S']], ['518', 30000, ['A', 'T']]]);
        $base = ['budget_cents' => 6000000, 'max_share_percent' => '60'];
        $source = $this->grant(['A'], ['S'], $base + ['income_line_ids' => [$income]]);
        $without = $this->outcome($source);
        self::assertSame([4800000, 1200000, ['share']], [$without['eligible_cents'], $without['return_cents'], $without['decided_by']]);
        self::assertSame([], array_intersect(['items', 'limited_cents', 'outside_cents'], array_keys($without)));
        $this->update($source, $base + ['conditions' => $this->conditions(['A'], ['S']), 'budget_items' => [self::item('Synthetic material', ['501'], null, '30')]]);
        $result = $this->outcome($source);
        self::assertSame([5000000, 8000000, 4800000, 4700000, 4700000, 1300000, 0, ['funded'], true],
            [$result['claimed_cents'], $result['action_cents'], $result['share_cents'], $result['limited_cents'], $result['eligible_cents'], $result['return_cents'], $result['pay_cents'], $result['decided_by'], $result['final']]);
        self::assertSame([['title' => 'Synthetic material', 'account_prefixes' => ['501'], 'limit_cents' => 1800000, 'claimed_cents' => 2100000, 'counted_cents' => 1800000, 'remaining_cents' => 0, 'over_cents' => 300000]], $result['items']);
        self::assertSame(2900000, $result['outside_cents']);
        // Doloženo, zbývá i soupiska zůstávají před limity.
        $totals = $this->detail($source)['totals'];
        self::assertSame([5000000, 5000000, 1000000], [$totals['allocated_cents'], $totals['documented_cents'], $totals['remaining_cents']]);
        self::assertSame(50000.0, (float) $this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $source)['totals']['amount']);
    }

    /** Rozpad řádku mezi střediska a přeúčtování do jiné položky: dokladové částky se nemění, mění se jen součet po limitech. */
    public function testSplitLinesAndRepostedAccount(): void
    {
        [$invoice, $entry] = $this->bill([['501', 1000, ['A', 'S' => 0.6, 'T' => 0.4]]]);
        $source = $this->grant(['A'], ['S'], ['budget_items' => [self::item('M', ['501'], 50000), self::item('Q', ['518'], 55000)]]);
        self::assertSame([60000, 50000], [$this->outcome($source)['claimed_cents'], $this->outcome($source)['limited_cents']]);
        $this->reverse($entry, '2026-07-01');
        $this->attach($invoice, $this->post([['518', 1000, ['A', 'S' => 0.6, 'T' => 0.4]]], '2026-07-01')[0]);
        $result = $this->outcome($source);
        self::assertSame([60000, 55000, [0, 60000]], [$result['claimed_cents'], $result['limited_cents'], array_column($result['items'], 'claimed_cents')]);
    }

    /** @return array<string,array{0:?int,1:?string,2:int}> */
    public static function limits(): array
    {
        return ['částka je nižší' => [150000, '30', 150000], 'procento je nižší' => [250000, '20', 200001], 'jen částka' => [300000, null, 300000], 'jen procento, haléře dolů' => [null, '33.3333', 333334]];
    }

    /** Platí nižší z obou limitů, procento z přiznané dotace na haléře dolů. */
    #[DataProvider('limits')]
    public function testLowerLimitApplies(?int $cents, ?string $percent, int $expected): void
    {
        $this->bill([['501', 5000, ['A']]]);
        $source = $this->grant(['A'], [], ['budget_cents' => 1000005, 'budget_items' => [self::item('M', ['501'], $cents, $percent)]]);
        self::assertSame([$expected, $expected], [$this->outcome($source)['items'][0]['limit_cents'], $this->outcome($source)['eligible_cents']]);
    }

    /** Účet patří položce s nejdelším začátkem bez ohledu na pořadí; jedna položka sčítá všechny své účty. */
    public function testNestedPrefixes(): void
    {
        $items = [self::item('Služby', ['51', '502'], 10000), self::item('Doprava', ['5181'], 20000)];
        foreach ([$items, array_reverse($items)] as $order) {
            $result = FundingClaimMath::items(100000, $order, ['518' => 9000, '518100' => 25000, 502 => 4000, '549' => 700]);
            $rows = array_column($result['items'], null, 'title');
            self::assertSame([13000, 10000, 3000, 0], [$rows['Služby']['claimed_cents'], $rows['Služby']['counted_cents'], $rows['Služby']['over_cents'], $rows['Služby']['remaining_cents']]);
            self::assertSame([25000, 20000], [$rows['Doprava']['claimed_cents'], $rows['Doprava']['counted_cents']]);
            self::assertSame([700, 30700], [$result['outside_cents'], $result['limited_cents']]);
        }
    }

    /** Dobropis sníží hrazené v položce dřív, než se použije limit; záporný součet položky se započte celý. */
    public function testCreditNoteInsideAnItem(): void
    {
        [$invoice] = $this->bill([['501', 1000, ['A']], ['518', 500, ['A']]]);
        $source = $this->grant(['A'], [], ['budget_items' => [self::item('M', ['501'], 80000)]]);
        self::assertSame(130000, $this->outcome($source)['eligible_cents']);
        $this->note($invoice, [['501', -300, ['A']]]);
        self::assertSame([70000, 10000, 120000], [$this->outcome($source)['items'][0]['counted_cents'], $this->outcome($source)['items'][0]['remaining_cents'], $this->outcome($source)['eligible_cents']]);
        $this->note($invoice, [['501', -900, ['A']]]);
        $result = $this->outcome($source);
        self::assertSame(80000, $result['items'][0]['remaining_cents'], 'Zbývat nemůže víc než limit.');
        self::assertSame([-20000, -20000, 30000, 30000], [$result['items'][0]['claimed_cents'], $result['items'][0]['counted_cents'], $result['limited_cents'], $result['eligible_cents']]);
    }

    /** Nedořešený doklad v položce se počítá jako v „hrazeno“, výsledek ale není konečný; limit ho nevyřídí. */
    public function testUnresolvedDocumentInsideAnItem(): void
    {
        [$invoice] = $this->bill([['501', 1000, ['A']]]);
        $this->note($invoice, [['501', -300]]);
        $source = $this->grant(['A'], [], ['budget_items' => [self::item('M', ['501'], 60000)]]);
        $result = $this->outcome($source);
        self::assertSame([100000, 60000, false, null, ['unresolved_correction']], [$result['claimed_cents'], $result['eligible_cents'], $result['final'], $result['return_cents'], array_column($result['reasons'], 'code')]);
    }

    /** Zdroj s ručními vazbami má s položkami i uznatelnou dotaci; vazba ke kontrole nedovolí konečný výsledek. */
    public function testSourceWithLinks(): void
    {
        [, [$income]] = $this->post([['691', -5000]]);
        [$invoice, , [$material, $service]] = $this->bill([['501', 1000], ['518', 2000]]);
        $source = $this->plain(['budget_cents' => 500000, 'income_line_ids' => [$income], 'budget_items' => [self::item('M', ['501'], 60000, '50')]]);
        $this->allocate($source, $material, 900);
        $this->allocate($source, $service, 1500);
        $result = $this->linked($source);
        self::assertSame([240000, null, null, 210000, 210000, 290000, 0, ['funded'], true, []],
            [$result['claimed_cents'], $result['action_cents'], $result['share_cents'], $result['limited_cents'], $result['eligible_cents'], $result['return_cents'], $result['pay_cents'], $result['decided_by'], $result['final'], $result['reasons']]);
        self::assertSame([150000, 90000, 30000], [$result['outside_cents'], $result['items'][0]['claimed_cents'], $result['items'][0]['over_cents']]);
        $this->note($invoice, [['501', -100]]);
        $result = $this->linked($source);
        self::assertSame([210000, false, null], [$result['eligible_cents'], $result['final'], $result['return_cents']]);
        self::assertSame([['code' => 'cost_review', 'class' => 'blokuje', 'open' => true, 'count' => 2, 'cents' => 240000]], $result['reasons']);
    }

    /** Smazaný řádek vazby patří do položky podle účtu, ke kterému byla částka přiřazená. */
    public function testRemovedLineStaysInItsItem(): void
    {
        [, , [$line]] = $this->bill([['501', 1000]]);
        $source = $this->plain(['budget_items' => [self::item('M', ['501'], 60000)]]);
        $this->allocate($source, $line, 900);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE id = ?')->execute([$line]);
        $result = $this->linked($source);
        self::assertSame([90000, 60000, 0, ['cost_review']], [$result['items'][0]['claimed_cents'], $result['limited_cents'], $result['outside_cents'], array_column($result['reasons'], 'code')]);
        // Účet, který na smazaném řádku zbyl jako jediný, jde z osnovy odebrat; číslo zná historie vazby.
        $this->pdo->prepare('DELETE FROM chart_of_accounts WHERE id = ?')->execute([$this->accounts['501']]);
        self::assertSame($result, $this->linked($source));
    }

    /** Konflikt ruční částky z nabídky vrátí i volnou část řádku: co už zdroj z řádku hradí, v ní není. */
    public function testConflictReturnsFreePartOfTheLine(): void
    {
        [, , [$first, $second]] = $this->bill([['501', 600], ['501', 400]]);
        $source = $this->grant(['A']);
        $this->allocate($this->plain(), $second, 50);
        $input = ['amount_cents' => 60000, 'action_cents' => null, 'unresolved_cents' => 0, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0, 'reason' => null, 'expected_version' => null];
        $save = fn(int $line) => $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $line] + $input, $this->actor);
        $offer = fn(): array => array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $source, '', 1)['rows'], 'capacity_cents', 'id');
        self::assertSame([$first => 60000, $second => 35000], $offer());
        // Doklad, který žádný zdroj z dimenzí nečerpá: od řádku se odečte jen přiřazená částka.
        $this->expectError(fn() => $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $second, 'seen_claimed_cents' => 100] + $input, $this->actor), 'funding_work_version_conflict', ['line_capacity_cents' => 35000]);
        $this->dimensions($first, ['A']);
        self::assertSame([$second => 35000], $offer());
        $this->expectError(fn() => $save($first), 'funding_work_version_conflict', ['line_capacity_cents' => 0]);
        $this->expectError(fn() => $save($second), 'funding_work_version_conflict', ['line_capacity_cents' => 35000]);
    }

    /** Ruční částka patří účtu dokladu, ne řádku: volná část řádku ji neodečítá, konflikt proto vždy vrátí i ji samotnou. */
    public function testConflictReturnsManualAmountSavedMeanwhile(): void
    {
        [, , [$first, $second]] = $this->bill([['501', 600], ['501', 400]]);
        $source = $this->grant(['A']);
        $input = ['line_id' => $first, 'amount_cents' => 60000, 'action_cents' => null, 'unresolved_cents' => 0, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0, 'reason' => null, 'expected_version' => null];
        foreach ([[$first, 600, 40000], [$first, 300, 60000], [$second, 400, 60000]] as $i => [$line, $amount, $free]) {
            $this->exception($source, $line, $amount, version: $i ?: null);
            try {
                $this->work->saveException($this->supplier, $this->periods[2026], $source, $input, $this->actor);
                self::fail('Očekáván konflikt.');
            } catch (FundingWorkException $e) {
                self::assertSame(['funding_work_version_conflict', $free, $amount * 100, $amount * 100, $i + 1],
                    [$e->errorCode, $e->extra['line_capacity_cents'], $e->extra['current']['claimed_cents'], $e->extra['current']['exception']['amount_cents'], $e->extra['current']['exception']['row_version']]);
            }
        }
    }

    /** Náhled nového zdroje s položkami a výnosem ukáže totéž, co uložený zdroj. */
    public function testPreviewOfNewSourceMatchesCreatedOne(): void
    {
        $this->bill([['501', 1000, ['A']], ['518', 500, ['A']]]);
        $items = [self::item('M', ['501'], 60000)];
        foreach ([[[], null], [['A'], 110000]] as [$action, $eligible]) {
            [, [$income]] = $this->post([['691', -2000]]);
            $input = $this->input(['conditions' => $this->conditions($action), 'budget_items' => $items, 'income_line_ids' => [$income]]);
            $after = $this->work->preview($this->supplier, $this->periods[2026], null, $input, null, [], $this->actor)['after'];
            $saved = $this->work->create($this->supplier, $this->periods[2026], $input, $this->actor)['source'];
            self::assertSame($items, array_map(static fn(array $i): array => array_intersect_key($i, $items[0]), $saved['budget_items']));
            self::assertSame($this->detail($saved['id'])['totals'], $after);
            self::assertSame($eligible, $after['dimension']['eligible_cents'] ?? null);
            self::assertCount(1, ($after['dimension'] ?? $after['eligible'])['items']);
        }
    }

    /** Zdroj bez položek nemá v souhrnu nic navíc a uložení bez pole položky nemění. */
    public function testSourceWithoutItemsIsUnchanged(): void
    {
        [, , [$line]] = $this->bill([['501', 1000, ['A']], ['518', 500, ['B']]]);
        $grant = $this->grant(['B']);
        $plain = $this->plain();
        $this->allocate($plain, $line, 900);
        self::assertSame(['claimed_cents', 'action_cents', 'eligible_cents', 'share_cents', 'decided_by', 'exceeded_cents', 'return_cents', 'pay_cents', 'final', 'blocked', 'reasons'], array_keys($this->outcome($grant)));
        self::assertSame(['budget_cents', 'received_cents', 'allocated_cents', 'documented_cents', 'remaining_cents', 'review_count', 'review_cents', 'income_count', 'allocation_count'], array_keys($this->detail($plain)['totals']));
        $items = [self::item('M', ['501'], 60000)];
        self::assertSame($items, $this->update($plain, ['budget_items' => $items])['budget_items']);
        self::assertSame($items, $this->update($plain, ['title' => 'Renamed'])['budget_items'], 'Starší rozhraní položky neposílá.');
        self::assertSame([], $this->update($plain, ['budget_items' => []])['budget_items']);
        self::assertArrayNotHasKey('eligible', $this->detail($plain)['totals']);
        $audit = array_column($this->detail($plain)['history'], 'after');
        self::assertSame([false, true, true], array_map(static fn(array $after): bool => isset($after['budget_items']), array_slice($audit, 0, 3)));
    }

    /** Náhled dá totéž co uložení, u zdroje z dimenzí i s vazbami; sám nic neuloží. */
    public function testPreviewMatchesSavedItems(): void
    {
        [, , [$line]] = $this->bill([['501', 1000, ['A']], ['518', 500, ['A']]]);
        $plain = $this->plain();
        $this->allocate($plain, $line, 100);
        $grant = $this->grant(['A'], [], ['account_prefixes' => ['518']]);
        $items = ['budget_items' => [self::item('M', ['50'], 7000), self::item('Q', ['518'], null, '0.0001')]];
        foreach ([[$plain, [], 'eligible'], [$grant, ['conditions' => $this->conditions(['A'])], 'dimension']] as [$source, $base, $block]) {
            $preview = $this->preview($source, $base + $items);
            self::assertSame($this->detail($source)['totals'], $preview['before']);
            self::assertSame([], $this->detail($source)['source']['budget_items']);
            $this->update($source, $base + $items);
            self::assertSame($preview['after'], $this->detail($source)['totals']);
            self::assertCount(2, $preview['after'][$block]['items']);
        }
        // Vypnutí podmínek: ponechaná ruční částka se stane vazbou a položky ji v náhledu už počítají.
        $this->pdo->exec("UPDATE nonprofit_funding_work_allocations SET status = 'removed' WHERE supplier_id = {$this->supplier}");
        $this->exception($grant, $line, 90);
        $id = (int) $this->pdo->query("SELECT id FROM nonprofit_funding_work_exceptions WHERE supplier_id = {$this->supplier}")->fetchColumn();
        $off = ['conditions' => $this->conditions([])] + $items;
        $version = $this->detail($grant)['source']['row_version'];
        $preview = $this->work->preview($this->supplier, $this->periods[2026], $grant, $this->input($off), $version, [], $this->actor, [$id => 'keep']);
        self::assertSame([9000, 7000], [$preview['after']['eligible']['items'][0]['claimed_cents'], $preview['after']['eligible']['limited_cents']]);
        $this->work->update($this->supplier, $this->periods[2026], $grant, $this->input($off), $version, '', $this->actor, [], $preview['preview_hash'], [$id => 'keep']);
        self::assertSame($preview['after'], $this->detail($grant)['totals']);
    }

    /** Nejednoznačné a nedosažitelné položky se neuloží, ani když je takovými udělá jen změna způsobilých účtů. */
    public function testInvalidItemsAreRejected(): void
    {
        $valid = self::item('M', ['501'], 100);
        $nested = [self::item('M', ['501'], 100), self::item('N', ['501100'], 100)];
        foreach ([
            'Neplatný seznam položek rozpočtu.' => ['M', [1 => $valid], ['M'], [['other' => 1] + $valid], array_fill(0, 51, $valid), null],
            'Název položky rozpočtu je povinný' => [[['title' => ' '] + $valid], [['title' => str_repeat('x', 256)] + $valid]],
            'Položka rozpočtu musí mít aspoň jeden účet.' => [[self::item('M', [], 100)]],
            'Způsobilé účty musí být nákladové' => [[self::item('M', ['602'], 100)]],
            'Položka rozpočtu musí mít limit' => [[self::item('M', ['501'])]],
            'Limit položky rozpočtu musí být kladná' => [[self::item('M', ['501'], 0)], [self::item('M', ['501'], -1)]],
            'Limit položky rozpočtu v procentech' => [[self::item('M', ['501'], null, '0')], [self::item('M', ['501'], null, '100.0001')], [self::item('M', ['501'], null, 'x')]],
            'Stejný účet je ve více položkách rozpočtu: 501' => [[$valid, self::item('Q', ['518', '501'], 100)]],
        ] as $message => $cases) foreach ($cases as $items) $this->expectError(fn() => $this->plain(['budget_items' => $items]), 'funding_work_invalid', [], $message);
        $unreached = 'Žádný způsobilý účet zdroje nepatří do položky rozpočtu: ';
        foreach ([[['518'], [$valid], 'M'], [['501100'], $nested, 'M'], [['501100', '518'], $nested, 'M']] as [$accounts, $items, $title]) $this->expectError(fn() => $this->plain(['account_prefixes' => $accounts, 'budget_items' => $items]), 'funding_work_invalid', [], $unreached . $title);
        foreach ([[['501'], $nested], [['50'], $nested], [['501100', '501200'], $nested], [[], $nested], [['518', '501100'], [$valid]]] as [$accounts, $items]) self::assertSame($items, $this->detail($this->plain(['account_prefixes' => $accounts, 'budget_items' => $items]))['source']['budget_items']);
        $source = $this->plain(['budget_items' => [$valid]]);
        $this->expectError(fn() => $this->update($source, ['account_prefixes' => ['518']]), 'funding_work_invalid', [], $unreached . 'M');
        $this->setPeriodStatus(2026, 'closed');
        $this->expectError(fn() => $this->update($source, ['budget_items' => []]), 'funding_work_period_closed');
    }

    /** Položky nemění otisk nároků svým názvem ani pořadím, limitem ano; seznam nároků zůstává před limity. */
    public function testFingerprintFollowsLimits(): void
    {
        $this->bill([['501', 1000, ['A']], ['518', 500, ['A']]]);
        $base = ['conditions' => $this->conditions(['A'])];
        $source = $this->grant(['A'], [], ['budget_items' => [self::item('M', ['501'], 60000), self::item('Q', ['518'], 40000)]]);
        $claims = $this->c->get(FundingClaims::class);
        $print = fn(): string => $claims->fingerprints($this->supplier, ['id' => $this->periods[2026], 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], [$source])[$source];
        $before = $print();
        $this->update($source, $base + ['budget_items' => [self::item('Renamed', ['518'], 40000), self::item('M', ['501'], 60000)]]);
        self::assertSame($before, $print());
        $this->update($source, $base + ['budget_items' => [self::item('Q', ['518'], 40000), self::item('M', ['501'], 60001)]]);
        self::assertNotSame($before, $print());
        self::assertSame([150000, 100001], [$this->outcome($source)['claimed_cents'], $this->outcome($source)['eligible_cents']]);
    }
}
