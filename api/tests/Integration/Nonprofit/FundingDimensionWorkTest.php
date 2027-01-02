<?php
declare(strict_types=1);
namespace MyInvoice\Tests\Integration\Nonprofit;

use MyInvoice\Action\Nonprofit\FundingWorkAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Accounting\AccountingPeriodDeletion;
use MyInvoice\Service\Accounting\AccountingPeriodDeletionException;
use MyInvoice\Service\Accounting\ChartAccountUsage;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Reports\DimensionProfitService;
use MyInvoice\Service\Accounting\Reports\TrialBalanceService;
use MyInvoice\Service\Anonymization\AnonymizationPolicy;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentListService;
use MyInvoice\Service\Nonprofit\Funding\FundingDocumentPackageSource;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingDimensionClaims;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;
use MyInvoice\Service\Sample\SampleDimensionPurger;
use MyInvoice\Service\System\GlobalSeedTables;
use MyInvoice\Tests\Support\FundingDimensionFixture;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Zápisy, dimenze, rozhraní pro J6 a shoda obou cest výpočtu u zdrojů z dimenzí (#403), řádky A17, A20, A22 až A28, A32 a A36. */
#[Group('integration')]
final class FundingDimensionWorkTest extends TestCase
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

    /** A17 (R7): ruční vazba jiného zdroje se musí vejít vedle nároku z dimenzí, a to i při zvýšení a po dobropisu. */
    public function testManualLinkRespectsClaimsFromDimensions(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 10000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        [$grant, $plain] = [$this->grant(), $this->plain()];
        $this->expectError(fn() => $this->allocate($plain, $line, 6000), 'funding_work_capacity_exceeded', ['capacity_cents' => 0, 'source_ids' => [$grant]]);
        self::assertSame(0, $this->detail($plain)['totals']['allocation_count']);
        $this->exception($grant, $line, 4000);
        $this->allocate($plain, $line, 5000);
        $allocation = $this->detail($plain)['allocations'][0];
        $this->expectError(fn() => $this->work->updateAllocation($this->supplier, $this->periods[2026], $allocation['id'], 600001, null, $allocation['row_version'], $this->actor), 'funding_work_capacity_exceeded', ['capacity_cents' => 600000]);
        $this->work->updateAllocation($this->supplier, $this->periods[2026], $allocation['id'], 600000, null, $allocation['row_version'], $this->actor);
        $exception = $this->group($grant)['exception'];
        $this->expectError(fn() => $this->exception($grant, $line, 4000.01, '', $exception['row_version']), 'funding_work_capacity_exceeded', ['capacity_cents' => 400000, 'source_ids' => []]);
        $history = fn(): int => (int) $this->pdo->query("SELECT COUNT(*) FROM nonprofit_funding_work_history WHERE source_id = $grant")->fetchColumn();
        $before = $history();
        $this->exception($grant, $line, 4000, $exception['reason'], $exception['row_version']);
        self::assertSame([[], $exception, $before], [$this->reasons($grant), $this->group($grant)['exception'], $history()], 'Uložení beze změny nic nezapíše.');
        $this->expectError(fn() => $this->allocate($grant, $line, 1), 'funding_work_source_dimensions');

        // Volná část po dobropisu bez dimenze je menší než částka řádku.
        $other = $this->invoice();
        [, [$second]] = $this->post([['501', 100, ['A' => 0.5, 'B' => 0.5]]], '2026-06-01', ['purchase_invoice', $other]);
        $this->post([['501', -20]], '2026-07-01', ['purchase_invoice', $this->invoice($other)]);
        $this->expectError(fn() => $this->allocate($plain, $second, 31), 'funding_work_capacity_exceeded', ['capacity_cents' => 3000]);
        $this->allocate($plain, $second, 30);
    }

    /** A20: náklady akce souhlasí s obratem 5xx v předvaze filtrované na tutéž hodnotu; rozdíly mají pojmenovaný důvod. */
    public function testActionCostsMatchTheFilteredTrialBalance(): void
    {
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A' => 0.3, 'B' => 0.7]], ['501', 200.55, ['A1']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -100, ['A' => 0.3, 'B' => 0.7]]], '2026-07-01', ['purchase_invoice', $this->invoice($invoice)]);
        [$entry] = $this->post([['518', 40, ['A']]]);
        $this->reverse($entry, '2026-08-01');
        $this->post([['502', -15, ['A']]]);
        $source = $this->grant();
        $report = function (): int {
            $filter = $this->c->get(DimensionService::class)->filters($this->supplier, [$this->values['A']]);
            $rows = $this->c->get(TrialBalanceService::class)->build($this->supplier, $this->periods[2026], null, null, true, false, $filter)['rows'];
            return array_sum(array_map(static fn(array $row): int => str_starts_with($row['account_code'], '5') ? (int) round(($row['turnover_md'] - $row['turnover_d']) * 100) : 0, $rows));
        };
        self::assertSame(45555, $report());
        self::assertSame($report(), $this->outcome($source)['action_cents']);
        // Výsledovka po dimenzi: řádek hodnoty i s podřízenými.
        $profit = $this->c->get(DimensionProfitService::class)->build($this->supplier, $this->types['akce'], '2026-01-01', '2026-12-31', [$this->supplier]);
        $row = array_values(array_filter($profit['rows'], fn(array $row): bool => ($row['value_id'] ?? null) === $this->values['A']))[0];
        self::assertSame(-45555, (int) round($row['total']['result'] * 100));
        // Dobropis bez dimenze nevidí předvaha ani náklady akce, zdroj ho má k dořešení.
        $second = $this->invoice();
        $this->post([['549', 100, ['A']]], '2026-06-01', ['purchase_invoice', $second]);
        $this->post([['549', -30]], '2026-07-01', ['purchase_invoice', $this->invoice($second)]);
        self::assertSame([0, 30], [$report() - $this->outcome($source)['action_cents'], $this->reasonCents($source)['unresolved_correction']]);
        $this->pdo->exec("UPDATE purchase_invoices SET parent_purchase_invoice_id = NULL WHERE parent_purchase_invoice_id = $second");
        self::assertSame(0, $report() - $this->outcome($source)['action_cents']);
        // Náklad mimo platnost zdroje.
        $short = $this->grant(['A'], [], ['valid_from' => '2026-02-01']);
        $this->post([['501', 70, ['A']]], '2026-01-15');
        self::assertSame([0, 7000], [$report() - $this->outcome($source)['action_cents'], $report() - $this->outcome($short)['action_cents']]);
        $this->work->cancel($this->supplier, $this->periods[2026], $short, 1, 'Synthetic', $this->actor);
        // Ruční částka nad díl z dimenzí je i nákladem akce.
        [, [$line]] = $this->post([['518', 100, ['A' => 0.5, 'B' => 0.5]]]);
        $this->exception($source, $line, 80);
        self::assertSame(-3000, $report() - $this->outcome($source)['action_cents']);
        // Uzávěrkový zápis nečte předvaha před uzávěrkou, J6 ani Granty.
        $this->post([['501', 25, ['A']]], '2026-12-31', ['closing', null]);
        self::assertSame(-3000, $report() - $this->outcome($source)['action_cents']);
    }

    /** Nabídka nákladů pro zdroj s vazbami ukazuje jen částku, kterou půjde i uložit. */
    public function testCostOfferRespectsClaimsFromDimensions(): void
    {
        [, [$line, $free]] = $this->post([['518', 10000, ['A']], ['501', 300]]);
        [$grant, $plain] = [$this->grant(), $this->plain()];
        $offer = fn(): array => array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1)['rows'], 'capacity_cents', 'id');
        $capacity = fn(): int => $this->work->costLineAllocations($this->supplier, $this->periods[2026], $line)['capacity_cents'];
        self::assertSame([[$free => 30000], 0], [$offer(), $capacity()]);
        $this->exception($grant, $line, 4000);
        self::assertSame([[$line => 600000, $free => 30000], 600000], [$offer(), $capacity()]);
        $this->allocate($plain, $line, 6000);
        self::assertSame(0, $capacity());
    }

    /** „Doloženo“ nese jen doklady bez blokujícího důvodu, stejně jako soupiska; hrazeno se tím nemění. */
    public function testDocumentedCostsLeaveOutDocumentsToReview(): void
    {
        $this->post([['518', 500, ['A']]]);
        $invoice = $this->invoice();
        $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -300, []]], '2026-06-20', ['purchase_invoice', $this->invoice($invoice)]);
        $source = $this->grant();
        self::assertSame(['unresolved_correction'], $this->reasons($source));
        $list = $this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $source);
        $totals = $this->detail($source)['totals'];
        self::assertSame([150000, 50000, 500.0, 1000.0], [$totals['allocated_cents'], $totals['documented_cents'], $list['totals']['amount'], $list['totals']['review']]);
    }

    /** Nabídka nese, co zdroj z dokladu už hradí: dosavadní a volná částka dohromady jdou uložit a hrazené neklesne. */
    public function testOfferedLineCarriesWhatTheSourceAlreadyPays(): void
    {
        [, [$paid, $free]] = $this->post([['518', 1000, ['A']], ['518', 500, []]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $source = $this->grant();
        $offer = fn(): array => array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $source, '', 1)['rows'], null, 'id')[$free];
        $row = $offer();
        self::assertSame([50000, ['net_cents' => 150000, 'dimension_cents' => 100000, 'claimed_cents' => 100000, 'action_cents' => 100000, 'available_cents' => 150000, 'unresolved_cents' => 0, 'exception' => null]], [$row['capacity_cents'], $row['manual']]);
        $this->exception($source, $free, ($row['manual']['claimed_cents'] + $row['capacity_cents'] - 10000) / 100);
        self::assertSame(140000, $this->outcome($source)['claimed_cents']);
        $now = $offer()['manual'];
        self::assertSame([140000, 1], [$now['claimed_cents'], $now['exception']['row_version']]);
        // Konflikt vrátí aktuální podklady, doklad se nemusí hledat po stránkách detailu.
        try {
            $this->exception($source, $paid, 1200);
            self::fail('Čekal se konflikt verze.');
        } catch (\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException $e) {
            self::assertSame(['funding_work_version_conflict', $now], [$e->errorCode, $e->extra['current']]);
        }
        self::assertArrayNotHasKey('manual', array_column($this->work->costCandidates($this->supplier, $this->periods[2026], $this->plain(), '', 1)['rows'], null, 'id')[$free]);
    }

    /** Změní-li se po otevření okna hrazená částka nebo jen náklady akce, uložení vrátí konflikt a nic nepřepíše. */
    public function testManualAmountDoesNotOverwriteAmountsTheUserDidNotSee(): void
    {
        [, [, $half, $rest]] = $this->post([['518', 1000, ['A', 'S']], ['518', 500, []], ['518', 800, []]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $source = $this->grant(['A'], ['S']);
        $save = fn(int $amount, array $seen): array => $this->work->saveException($this->supplier, $this->periods[2026], $source, ['line_id' => $half, 'amount_cents' => $amount, 'reason' => 'Synthetic', 'seen_net_cents' => 230000, ...$seen], $this->actor);
        $this->expectError(fn() => $save(150000, []), 'funding_work_invalid');
        foreach ([[], ['seen_action_cents' => null], ['seen_action_cents' => '100000']] as $wrong) $this->expectError(fn() => $save(0, ['seen_claimed_cents' => 100000] + $wrong), 'funding_work_invalid');
        $this->expectError(fn() => $save(0, ['seen_claimed_cents' => 100001, 'seen_action_cents' => 100000]), 'funding_work_version_conflict');

        // Jen náklad dokladu, hrazená částka ani náklady akce se nezměnily.
        $both = ['seen_claimed_cents' => 100000, 'seen_action_cents' => 100000];
        foreach ([null, '230000'] as $wrong) $this->expectError(fn() => $save(0, ['seen_net_cents' => $wrong] + $both), 'funding_work_invalid');
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount = ? WHERE id = ?')->execute([700, $half]);
        $this->expectError(fn() => $save(0, $both), 'funding_work_version_conflict');
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount = ? WHERE id = ?')->execute([500, $half]);

        // Jen náklady akce.
        $this->dimensions($rest, ['A']);
        $this->expectError(fn() => $save(150000, ['seen_claimed_cents' => 100000, 'seen_action_cents' => 100000]), 'funding_work_version_conflict');
        // I hrazená částka: 1 500 proti skutečným 1 800.
        $this->dimensions($rest, ['A', 'S']);
        foreach ([150000, 0] as $amount) $this->expectError(fn() => $save($amount, ['seen_claimed_cents' => 100000, 'seen_action_cents' => 180000]), 'funding_work_version_conflict');
        self::assertSame([180000, 180000], [$this->outcome($source)['claimed_cents'], $this->outcome($source)['action_cents']]);

        $save(0, ['seen_claimed_cents' => 180000, 'seen_action_cents' => 180000]);
        self::assertSame(0, $this->outcome($source)['claimed_cents']);
    }

    /** Řádky vyčerpané zdrojem z dimenzí nabídku nezaplní: volný náklad za nimi je vidět na první stránce. */
    public function testCostOfferSkipsExhaustedLines(): void
    {
        $free = [];
        for ($i = 0; $i < 3; ++$i) $free[] = $this->post([['501', 5, ['B']]], '2026-02-01')[1][0];
        $this->post(array_fill(0, 510, ['518', 10, ['A']]), '2026-01-15');
        for ($i = 0; $i < 52; ++$i) $free[] = $this->post([['501', 5, ['B']]], '2026-12-01')[1][0];
        $this->post(array_fill(0, 510, ['518', 10, ['A']]), '2026-12-31');
        $this->grant();
        $plain = $this->plain();
        $part = fn(?string $after): array => $this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', 1, $after);
        $first = $part(null);
        $second = $part($first['next']);
        self::assertSame([50, true, '2026-12-01', 5, false, null, null], [count($first['rows']), $first['more'], $first['searched_to'], count($second['rows']), $second['more'], $second['next'], $second['searched_to']]);
        self::assertEqualsCanonicalizing($free, array_column([...$first['rows'], ...$second['rows']], 'id'));
        foreach (['x', '2026-02-30:1:1', '2026-01-01:1', '2026-01-01:0:1', '2026-01-01:1:-1', '2026-01-01:1:1:1'] as $invalid) $this->expectError(fn() => $part($invalid), 'funding_work_invalid');
    }

    /** Jeden požadavek přečte omezený počet řádků; části dají dohromady totéž co celá nabídka a změna dat mezi nimi nic nezdvojí. */
    public function testCostOfferContinuesWhereItStopped(): void
    {
        $free = $this->post([['501', 5, ['B']]], '2026-02-01')[1];
        $used = $this->post(array_merge(...array_fill(0, 2100, [['518', 10, ['A']], ['501', 10, ['A']]])), '2026-03-01')[1];
        $this->pdo->prepare('UPDATE journal_entry_lines SET pair_no = 5000 - line_no WHERE id BETWEEN ? AND ?')->execute([min($used), max($used)]);
        array_push($free, ...$this->post(array_fill(0, 50, ['501', 5, ['B']]), '2026-04-01')[1]);
        $grant = $this->grant();
        $plain = $this->plain();
        $part = fn(?string $after, string $search = ''): array => $this->work->costCandidates($this->supplier, $this->periods[2026], $plain, $search, 1, $after);
        $all = function (?string $after = null) use ($part): array {
            for ($ids = []; ; $after = $found['next']) {
                $found = $part($after);
                array_push($ids, ...array_column($found['rows'], 'id'));
                if ($found['next'] === null) return $ids;
            }
        };
        $first = $part(null);
        self::assertSame([1, true, '2026-03-01'], [count($first['rows']), $first['more'], $first['searched_to']]);
        self::assertSame($free, $all());
        // Plná stránka, za kterou už nic není, další část nenabízí.
        $april = $this->work->costCandidates($this->supplier, $this->periods[2026], $this->plain(['valid_from' => '2026-04-01', 'valid_to' => '2026-04-30']), '', 1);
        self::assertSame([50, false, null], [count($april['rows']), $april['more'], $april['next']]);
        // Zápis přidaný před pozicí už přeskočí, zápis za ní přijde jednou a nic se nezdvojí.
        $this->post([['501', 5, ['B']]], '2026-01-10');
        $later = $this->post([['501', 5, ['B']]], '2026-03-15')[1];
        self::assertSame([...$later, ...array_slice($free, 1)], $all($first['next']));
        // Prázdná část s pokračováním není konec nabídky.
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE line_id = ?')->execute([$free[0]]);
        $this->pdo->prepare("UPDATE journal_entries SET posted_at = NULL WHERE id = (SELECT entry_id FROM journal_entry_lines WHERE id = ?)")->execute([$free[0]]);
        $this->pdo->exec("UPDATE journal_entries SET posted_at = NULL WHERE supplier_id = {$this->supplier} AND entry_date = '2026-01-10'");
        $empty = $part(null);
        self::assertSame([[], true, '2026-03-01'], [$empty['rows'], $empty['more'], $empty['searched_to']]);
        self::assertSame([[], false, null], array_values(array_intersect_key($part(null, 'Synthetic nothing'), ['rows' => 0, 'more' => 0, 'next' => 0])));
        // Bez zdrojů z dimenzí se stránkuje jako dřív a pozice se nevrací.
        $this->pdo->prepare("UPDATE nonprofit_funding_work_sources SET status = 'cancelled' WHERE id = ?")->execute([$grant]);
        $page = fn(int $number): array => $this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', $number);
        self::assertSame([array_slice($used, 0, 50), array_slice($used, 50, 50), true, null], [array_column($page(1)['rows'], 'id'), array_column($page(2)['rows'], 'id'), $page(1)['more'], $page(1)['next']]);
    }

    /** Náhled počítá výsledek dvakrát a nesmí po tu dobu zamknout účetní období. */
    public function testPreviewDoesNotLockThePeriod(): void
    {
        $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $locks = [];
        $record = static function (string $sql) use (&$locks): bool {
            if (preg_match('/accounting_periods.*(FOR UPDATE|LOCK IN SHARE MODE)/s', $sql) === 1) $locks[] = $sql;
            return false;
        };
        $this->withBrokenQueries($record, function () use ($source): void {
            $this->work->preview($this->supplier, $this->periods[2026], $source, array_diff_key($this->input(['conditions' => $this->conditions(['B'])]), ['income_line_ids' => 0]), 1, [], $this->actor);
        });
        self::assertSame([], $locks);
        $this->withBrokenQueries($record, fn() => $this->grant(['B']));
        self::assertCount(1, $locks, 'Uložení období zamyká.');
    }

    /** Každá změna zdroje, po které ruční částka ztratí účinek, se na ni zeptá; ostatní se neptají. */
    public function testEveryChangeThatDropsAManualAmountAsks(): void
    {
        [, [$line]] = $this->post([['518', 1000, ['A']]], '2026-06-01');
        $base = ['conditions' => $this->conditions(['A']), 'account_prefixes' => ['518', '501']];
        $source = $this->grant(['A'], [], $base);
        $this->exception($source, $line, 700);
        $id = $this->group($source)['exception']['id'];
        $changes = [
            'akce i hrazeno' => [['conditions' => $this->conditions(['B'])], true],
            'jen hrazeno' => [['conditions' => $this->conditions(['A'], ['A1'])], true],
            'účty zdroje' => [['account_prefixes' => ['501']], true],
            'začátek platnosti' => [['valid_from' => '2026-07-01'], true],
            'konec platnosti' => [['valid_to' => '2026-05-31'], true],
            'účty akce' => [['action_account_prefixes' => ['501']], false],
            'širší podmínka' => [['conditions' => $this->conditions(['A', 'B'])], false],
            'širší účty' => [['account_prefixes' => []], false],
            'název' => [['title' => 'Synthetic rename'], false],
        ];
        $version = $this->detail($source)['source']['row_version'];
        foreach ($changes as $name => [$change, $asks]) {
            $preview = $this->work->preview($this->supplier, $this->periods[2026], $source, $this->input($change + $base), $version, [], $this->actor);
            self::assertSame($asks ? [$id] : [], array_column($preview['exceptions'], 'exception_id'), $name);
            if ($asks) $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($change + $base), $version, '', $this->actor, [], $preview['preview_hash']), 'funding_work_review_exceptions', ['exception_ids' => [$id]]);
        }
        self::assertSame(70000, $this->outcome($source)['claimed_cents']);
    }

    /** Souhrn každého zdroje se rovná dávce všech i stránce dokladů také u faktur s více zápisy, rozpady a ručními částkami, na které zdroj nedosáhne. */
    public function testSummaryMatchesBatchOnDocumentsWithManyEntries(): void
    {
        mt_srand(403);
        // První zápis patří jednomu zdroji, další jsou rozpady, na které často nedosáhne.
        $plain = [['A'], ['B'], ['S'], []];
        $splits = [[], ['C'], ['A' => 0.6, 'B' => 0.4], ['B' => 0.6, 'C' => 0.4, 'S' => 0.5, 'T' => 0.5], ['B' => 0.6, 'C' => 0.4, 'S' => 0.5, 'T' => 0.5], ['B' => 0.3, 'C' => 0.7, 'S' => 0.8, 'T' => 0.2]];
        $this->value('akce', 'C');
        $sources = [$this->grant(['A']), $this->grant(['B']), $this->grant(['S']), $this->grant(['A', 'B']), $this->grant(['T'])];
        $manual = 0;
        for ($i = 0; $i < 80; ++$i) {
            $invoice = $this->invoice();
            $lines = [];
            for ($n = mt_rand(2, 3); $n > 0; --$n) {
                [$entry, $ids] = $this->post(array_map(static fn(): array => ['518', mt_rand(1, 9) * 100, $lines === [] ? $plain[array_rand($plain)] : $splits[array_rand($splits)]], range(1, mt_rand(1, 2))), '2026-06-0' . $n, $lines === [] ? ['purchase_invoice', $invoice] : ['manual', null]);
                if ($lines !== []) $this->attach($invoice, $entry);
                $lines = [...$lines, ...$ids];
            }
            foreach ($sources as $source) if (mt_rand(0, 2) === 0) try {
                $this->exception($source, $lines[0], mt_rand(1, 6) * 100);
                ++$manual;
            } catch (\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException) {
            }
        }
        self::assertGreaterThan(20, $manual);
        $claims = $this->claims();
        $all = $claims->totals($sources, $index);
        self::assertGreaterThan(5, array_sum(array_map(static fn(array $row): int => $row['reasons']['overclaimed']['count'] ?? 0, $all)));
        foreach ($sources as $source) {
            self::assertEquals($all[$source], $claims->totals([$source])[$source]);
            $paged = array_sum(array_map(static fn(array $row): int => $row['reasons']['overclaimed'] ?? 0, $claims->page($source, $index[$source])));
            self::assertSame($all[$source]['reasons']['overclaimed']['cents'] ?? 0, $paged);
        }
    }

    /** Na ruční částku mimo podmínku zdroje se změna, která nic neubere, neptá; neptá se ani po dřívějším „ponechat“. */
    public function testManualAmountOutsideTheSourceIsNotAskedAgain(): void
    {
        [, [$line]] = $this->post([['518', 1000, ['B']]], '2026-06-01');
        $source = $this->grant(['A']);
        $this->exception($source, $line, 500);
        $asks = fn(array $change): array => array_column($this->work->preview($this->supplier, $this->periods[2026], $source, $this->input($change + ['conditions' => $this->conditions(['A'])]),
            $this->detail($source)['source']['row_version'], [], $this->actor)['exceptions'], 'after_cents');
        self::assertSame([], $asks(['action_account_prefixes' => ['518']]));
        self::assertSame([0], $asks(['valid_to' => '2026-05-31']), 'Pokles se ptá i mimo podmínku.');
    }

    /** Ptá se i na ruční částku, kterou změna jen sníží, a ukáže, kolik se započítá před ní a po ní. */
    public function testPartlyLostManualAmountAsks(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 600, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->attach($invoice, $this->post([['518', 400, ['A']]], '2026-09-01')[0]);
        $source = $this->grant(['A'], [], ['max_share_percent' => '60']);
        $this->exception($source, $line, 500, action: 900);
        $ask = function (string $until) use ($source): array {
            $input = $this->input(['conditions' => $this->conditions(['A']), 'max_share_percent' => '60', 'valid_to' => $until]);
            return array_map(static fn(array $row): array => [$row['before_cents'], $row['after_cents'], $row['action_before_cents'], $row['action_after_cents']],
                $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $this->detail($source)['source']['row_version'], [], $this->actor)['exceptions']);
        };
        self::assertSame([[50000, 50000, 90000, 60000]], $ask('2026-06-30'), 'Ubude jen z ručních nákladů akce.');
        $this->exception($source, $line, 900, version: 1);
        self::assertSame([[90000, 60000, 100000, 60000]], $ask('2026-06-30'));
        self::assertSame([], $ask('2026-09-30'));
        $input = $this->input(['conditions' => $this->conditions(['A']), 'max_share_percent' => '60', 'valid_to' => '2026-06-30']);
        $version = $this->detail($source)['source']['row_version'];
        $id = $this->group($source)['exception']['id'];
        $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version, '', $this->actor), 'funding_work_review_exceptions', ['exception_ids' => [$id]]);
        $hash = $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version, [], $this->actor, [$id => 'keep'])['preview_hash'];
        $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version, '', $this->actor, [], $hash, [$id => 'keep']);
        self::assertSame(60000, $this->outcome($source)['claimed_cents']);
    }

    /** Zmizí-li mezi náhledem a uložením všechny vazby, starý otisk neprojde, i když už není o čem rozhodovat. */
    public function testStalePreviewIsRejectedEvenWithoutLinks(): void
    {
        [, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->plain();
        $this->allocate($source, $line, 50);
        $input = $this->input(['conditions' => $this->conditions(['A'])]);
        $version = fn(): int => $this->detail($source)['source']['row_version'];
        $hash = $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version(), [], $this->actor)['preview_hash'];
        $link = $this->detail($source)['allocations'][0];
        $this->work->removeAllocation($this->supplier, $this->periods[2026], $link['id'], $link['row_version'], 'Synthetic', $this->actor);
        $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version(), '', $this->actor, [], $hash), 'funding_work_version_conflict');
        $hash = $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version(), [], $this->actor)['preview_hash'];
        $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version(), '', $this->actor, [], $hash);
        self::assertSame(10000, $this->outcome($source)['claimed_cents']);
    }

    /** Podmínky se vypínají jen výslovně: chybějící nebo prázdná role je chyba, ne prázdný seznam. */
    public function testIncompleteConditionsAreRejected(): void
    {
        $source = $this->grant(['A']);
        foreach ([['conditions' => ['funded' => []]], ['conditions' => ['action' => null, 'funded' => []]], ['conditions' => []], ['action_account_prefixes' => null]] as $override) {
            $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($override), 1, '', $this->actor), 'funding_work_invalid');
        }
        self::assertSame(1, $this->detail($source)['source']['row_version']);
    }

    /** Změna zdroje, po které nedosáhne na doklad s ruční částkou: náhled ji vypíše a uložení čeká na rozhodnutí o každé. */
    public function testChangedConditionsAskAboutManualAmounts(): void
    {
        [, [$a]] = $this->post([['518', 1000, ['A']]]);
        [, [$also]] = $this->post([['518', 500, ['A']]]);
        [, [$both]] = $this->post([['518', 600, ['A' => 0.5, 'B' => 0.5]]]);
        $source = $this->grant(['A']);
        foreach ([[$a, 700], [$also, 200], [$both, 100]] as [$line, $amount]) $this->exception($source, $line, $amount);
        $input = $this->input(['conditions' => $this->conditions(['B'])]);
        $version = fn(): int => $this->detail($source)['source']['row_version'];
        $preview = fn(array $decisions, ?array $with = null): array => $this->work->preview($this->supplier, $this->periods[2026], $source, $with ?? $input, $version(), [], $this->actor, $decisions);
        $update = fn(array $decisions, ?string $hash = null, ?array $with = null): array => $this->work->update($this->supplier, $this->periods[2026], $source, $with ?? $input, $version(), 'Synthetic change', $this->actor, [], $hash, $decisions);
        self::assertSame([], $preview([], $this->input(['conditions' => $this->conditions(['A']), 'title' => 'Synthetic rename']))['exceptions'], 'Jiná úprava zdroje se na nic neptá.');
        $open = $preview([]);
        self::assertSame([[70000, null, '518'], [20000, null, '518']], array_map(static fn(array $row): array => [$row['amount_cents'], $row['decision'], $row['account_code']], $open['exceptions']));
        $ids = array_column($open['exceptions'], 'exception_id');
        $this->expectError(fn() => $update([], $open['preview_hash']), 'funding_work_review_exceptions', ['exception_ids' => $ids]);
        $decisions = [$ids[0] => 'keep', $ids[1] => 'remove'];
        $this->expectError(fn() => $update($decisions + [PHP_INT_MAX => 'keep']), 'funding_work_review_exceptions');
        $this->expectError(fn() => $update($decisions, $open['preview_hash']), 'funding_work_version_conflict');
        $stale = $preview($decisions)['preview_hash'];
        $this->exception($source, $a, 650, version: 1);
        $this->expectError(fn() => $update($decisions, $stale), 'funding_work_version_conflict');
        self::assertSame(95000, $this->outcome($source)['claimed_cents']);
        $expected = $preview($decisions);
        $saved = $update($decisions, $expected['preview_hash']);
        self::assertSame($expected['after'], $this->detail($source)['totals']);
        self::assertSame(75000, $this->outcome($source)['claimed_cents']);
        self::assertSame(['exception_removed', 'source_updated'], array_slice(array_column($saved['history'], 'action'), 0, 2));
        self::assertSame(3, $update([], null, $this->input(['title' => 'Synthetic rename', 'conditions' => $this->conditions(['B'])]))['source']['row_version'], 'Ponechaná částka se při jiné úpravě znovu neřeší.');
        $parse = new \ReflectionMethod(FundingWorkAction::class, 'decisions');
        self::assertSame([5 => 'keep'], $parse->invoke($this->c->get(FundingWorkAction::class), ['review_exceptions' => [['exception_id' => 5, 'decision' => 'keep']]], 'review_exceptions', 'exception_id'));
    }

    /** A22, A36 (R6, R36): zapnutí podmínek nahradí vazby; shodné se odeberou, odlišné se stanou ruční částkou, náhled souhlasí s uložením. */
    public function testTurningConditionsOnConvertsLinks(): void
    {
        $invoice = $this->invoice();
        [, [$first, $second]] = $this->post([['518', 60, ['A']], ['518', 40, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        [, [$partial]] = $this->post([['501', 500, ['A']]]);
        [$dead, [$reversed]] = $this->post([['502', 70, ['A']]]);
        [, [$credited]] = $this->post([['549', 90, ['A']]], '2026-06-01', ['purchase_invoice', $noted = $this->invoice()]);
        $source = $this->plain();
        foreach ([[$first, 60], [$second, 40], [$partial, 200], [$reversed, 70], [$credited, 80]] as [$line, $amount]) $this->allocate($source, $line, $amount);
        $this->reverse($dead, '2026-07-01');
        $this->post([['549', -5, ['A']]], '2026-07-01', ['purchase_invoice', $this->invoice($noted)]);

        $links = array_column($this->detail($source)['allocations'], null, 'linked_line_id');
        $input = $this->input(['conditions' => $this->conditions(['A'])]);
        $version = fn(): int => $this->detail($source)['source']['row_version'];
        $preview = fn(array $decisions): array => $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version(), $decisions, $this->actor);
        $update = fn(array $decisions, ?string $hash = null): array => $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version(), 'Synthetic switch', $this->actor, $decisions, $hash);
        $undecided = $preview([]);
        self::assertSame([[$first, 'matches'], [$second, 'matches'], [$partial, 'exception'], [$reversed, 'undecided'], [$credited, 'undecided']],
            array_map(static fn(array $row): array => [array_search($row['allocation_id'], array_map(static fn(array $l): int => $l['id'], $links), true), $row['outcome']], $undecided['links']));
        $this->expectError(fn() => $update([]), 'funding_work_review_links', ['allocation_ids' => [$links[$reversed]['id'], $links[$credited]['id']]]);
        self::assertCount(5, $this->detail($source)['allocations'], 'Náhled ani odmítnuté uložení nic nezmění.');
        $this->expectError(fn() => $update([$links[$reversed]['id'] => 'keep', $links[$credited]['id'] => 'keep']), 'funding_work_review_links');
        $decisions = [$links[$reversed]['id'] => 'remove', $links[$credited]['id'] => 'keep'];
        $this->expectError(fn() => $update($decisions + [PHP_INT_MAX => 'remove']), 'funding_work_review_links');
        $fine = array_values(array_diff(array_column($links, 'id'), [$links[$reversed]['id'], $links[$credited]['id']]))[0];
        $this->expectError(fn() => $update($decisions + [$fine => 'remove']), 'funding_work_review_links', ['allocation_ids' => [$fine]]);
        $parse = new \ReflectionMethod(FundingWorkAction::class, 'decisions');
        $this->expectError(fn() => $parse->invoke($this->c->get(FundingWorkAction::class), ['review_links' => 'x'], 'review_links', 'allocation_id'), 'funding_work_invalid');
        // Uloží se jen to, co uživatel viděl: bez náhledu, po změně vazby ani po změně dokladu uložení neprojde.
        $stale = $preview($decisions)['preview_hash'];
        $this->expectError(fn() => $update($decisions), 'funding_work_version_conflict');
        $this->pdo->prepare('UPDATE nonprofit_funding_work_allocations SET amount_cents = 30000 WHERE id = ?')->execute([$links[$partial]['id']]);
        $this->expectError(fn() => $update($decisions, $stale), 'funding_work_version_conflict');
        $this->pdo->prepare('UPDATE nonprofit_funding_work_allocations SET amount_cents = 20000 WHERE id = ?')->execute([$links[$partial]['id']]);
        $move = $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id = ? WHERE line_id = ?');
        $move->execute([$this->values['B'], $partial]);
        $this->expectError(fn() => $update($decisions, $stale), 'funding_work_version_conflict');
        $move->execute([$this->values['A'], $partial]);
        self::assertCount(5, $this->detail($source)['allocations']);
        $expected = $preview($decisions);
        $saved = $update($decisions, $expected['preview_hash']);
        self::assertTrue($saved['costs_pending']);
        self::assertSame($expected['after'], $this->detail($source)['totals']);
        self::assertSame(38000, $this->outcome($source)['claimed_cents']);
        self::assertSame([[], [20000, 8000]], [$saved['allocations'], array_values(array_filter(array_map(static fn(array $g): ?int => $g['exception']['amount_cents'] ?? null, $this->detail($source)['groups'])))]);
        self::assertSame(['exception_created', 'exception_created', ...array_fill(0, 5, 'allocation_removed'), 'source_updated'], array_slice(array_column($saved['history'], 'action'), 0, 8));

        // R28: vypnutí podmínek čeká na rozhodnutí o ručních částkách, zrušení zdroje na jejich zrušení; úprava bez polí dimenzí podmínky nechá.
        $off = ['conditions' => ['action' => [], 'funded' => []]];
        $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($off), $version(), '', $this->actor), 'funding_work_review_exceptions');
        $this->expectError(fn() => $this->work->cancel($this->supplier, $this->periods[2026], $source, $version(), 'x', $this->actor), 'funding_work_source_has_exceptions');
        $this->work->update($this->supplier, $this->periods[2026], $source, $this->input(['title' => 'Synthetic rename', 'budget_cents' => 100]), $version(), '', $this->actor);
        self::assertSame([38000, 37900, 0], [$this->outcome($source)['claimed_cents'], $this->outcome($source)['exceeded_cents'], $this->detail($source)['totals']['remaining_cents']]);
        foreach ($this->detail($source)['groups'] as $group) if ($group['exception'] !== null) $this->remove($group['exception']);
        $detail = $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($off), $version(), '', $this->actor);
        self::assertArrayNotHasKey('dimension', $detail['totals']);
        self::assertSame([0, []], [$detail['totals']['allocated_cents'], $detail['groups']]);
    }

    /** Vypnutí podmínek: ruční částka s jediným řádkem nákladu jde převést na vazbu, ostatní jen zrušit; náhled dá totéž co uložení. */
    public function testSwitchingConditionsOffDecidesManualAmounts(): void
    {
        [, [$clear]] = $this->post([['518', 1000, ['A']]], '2026-06-01');
        [, [$first]] = $this->post([['518', 300, ['A']], ['518', 200, ['A']]], '2026-06-02');
        [, [$zero]] = $this->post([['501', 400, ['A']]], '2026-06-03');
        [, [$shared]] = $this->post([['501', 500, ['A', 'S']]], '2026-06-04');
        $source = $this->grant();
        foreach ([[$clear, 700], [$first, 100], [$zero, 0], [$shared, 200]] as [$line, $amount]) $this->exception($source, $line, $amount, 'Synthetic ' . $amount);
        $other = $this->grant(['S']);
        $this->exception($other, $shared, 400);
        $plain = $this->plain();
        $this->allocate($plain, $clear, 300);
        $input = $this->input(['conditions' => ['action' => [], 'funded' => []], 'budget_cents' => 80000]);
        $version = $this->detail($source)['source']['row_version'];
        $preview = fn(array $decisions): array => $this->work->preview($this->supplier, $this->periods[2026], $source, $input, $version, [], $this->actor, $decisions);
        $update = fn(array $decisions, ?string $hash = null): array => $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version, '', $this->actor, [], $hash, $decisions);
        $open = $preview([]);
        $ids = array_column($open['exceptions'], 'exception_id', 'reason');
        self::assertSame(['Synthetic 700' => null, 'Synthetic 100' => 'no_line', 'Synthetic 0' => 'zero', 'Synthetic 200' => 'capacity'], array_column($open['exceptions'], 'keep_blocked', 'reason'));
        self::assertSame([70000, 0], [$open['exceptions'][0]['before_cents'], $open['exceptions'][0]['after_cents']]);
        $this->expectError(fn() => $update([]), 'funding_work_review_exceptions', ['exception_ids' => array_values($ids)]);
        $decisions = array_fill_keys($ids, 'remove');
        $this->expectError(fn() => $preview([$ids['Synthetic 200'] => 'keep'] + $decisions), 'funding_work_review_exceptions', ['exception_ids' => [$ids['Synthetic 200']]]);
        $decisions[$ids['Synthetic 700']] = 'keep';
        $this->expectError(fn() => $update($decisions, $open['preview_hash']), 'funding_work_version_conflict');
        $expected = $preview($decisions);
        $saved = $update($decisions, $expected['preview_hash']);
        self::assertSame($expected['after'], $this->detail($source)['totals']);
        self::assertSame([[70000, 'Synthetic 700', $clear]], array_map(static fn(array $link): array => [$link['amount_cents'], $link['note'], $link['line_id']], $saved['allocations']));
        self::assertSame([10000, 1, []], [$saved['totals']['remaining_cents'], $saved['totals']['allocation_count'], $saved['groups']]);
        self::assertSame(['allocation_created', ...array_fill(0, 4, 'exception_removed'), 'source_updated'], array_slice(array_column($saved['history'], 'action'), 0, 6));
        self::assertSame([40000, []], [$this->outcome($other)['claimed_cents'], $this->reasons($other)]);
    }

    /** Příklad z manuálu: oprava mzdy je vlastní zápis bez vazby na původní, po konci platnosti ji zdroj nevidí a opraví se ruční částkou. */
    public function testPayrollCorrectedAfterValidityNeedsManualAmount(): void
    {
        [, [$wage]] = $this->post([['518', 30000, ['A']]], '2026-06-30');
        $this->post([['518', -2000, ['A']]], '2026-07-31');
        $source = $this->grant(['A'], [], ['valid_to' => '2026-06-30']);
        self::assertSame([3000000, []], [$this->outcome($source)['claimed_cents'], $this->reasons($source)]);
        $this->exception($source, $wage, 28000, 'Synthetic correction');
        self::assertSame([2800000, []], [$this->outcome($source)['claimed_cents'], $this->reasons($source)]);
    }

    /** Detail u překryvu jmenuje zdroje, se kterými se o náklad přetahuje: z dimenzí, s ruční částkou i s vazbou; cizí doklad ne. */
    public function testOverlapNamesTheOtherSources(): void
    {
        [, [$line, $free]] = $this->post([['518', 1000, ['A', 'S']], ['518', 50]], '2026-06-01');
        [, [$linked]] = $this->post([['501', 100, ['B']]], '2026-06-02');
        $names = fn(int $source): array => array_map(static fn(array $group): array => array_column($group['overlap_sources'], 'title'), $this->detail($source)['groups']);
        $a = $this->grant(['A'], [], ['title' => 'Synthetic A']);
        $s = $this->grant(['S'], [], ['title' => 'Synthetic S']);
        self::assertSame([[['Synthetic S']], [['Synthetic A']]], [$names($a), $names($s)]);
        $this->exception($a, $line, 300);
        self::assertSame([[['Synthetic S']], [['Synthetic A']]], [$names($a), $names($s)], 'Ruční částka: zdroje z nejmenšího řezu.');
        $plain = $this->plain(['title' => 'Synthetic plain']);
        $this->allocate($plain, $free, 50);
        $this->exception($s, $line, 700);
        self::assertSame([[[]], [[]]], [$names($a), $names($s)], 'Vejdou se.');
        $this->allocate($plain, $linked, 100);
        $b = $this->grant(['B'], [], ['title' => 'Synthetic B']);
        self::assertSame([['Synthetic plain']], $names($b));
        self::assertSame(['id', 'title'], array_keys($this->detail($b)['groups'][0]['overlap_sources'][0]));
        self::assertArrayNotHasKey('overlap', $this->detail($b)['groups'][0]);
        self::assertSame(['document_no', 'description', 'source_type', 'source_id'], array_keys($this->detail($b)['groups'][0]['entry']));
    }

    /** Pravidla vstupu: podíl nebo rozpočet, podíl jen s podmínkou akce, hodnota patří typu a firmě. */
    public function testInvalidConditionsAreRejected(): void
    {
        $foreign = $this->createIsolatedSupplier($this->pdo, $this->supplier);
        $this->pdo->prepare('INSERT INTO dimension_types(supplier_id, code, name) VALUES (?, ?, ?)')->execute([$foreign, 'syn_foreign', 'Synthetic foreign']);
        $type = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_id, code, name) VALUES (?, ?, ?, ?)')->execute([$type, $foreign, 'X', 'Synthetic X']);
        $value = (int) $this->pdo->lastInsertId();
        $action = $this->conditions(['A']);
        foreach ([
            ['conditions' => $this->conditions([], ['A'])],
            ['max_share_percent' => 50],
            ['action_budget_cents' => 200000000],
            ['conditions' => $action, 'max_share_percent' => 50, 'action_budget_cents' => 200000000],
            ['conditions' => $action, 'action_budget_cents' => 99999999],
            ['conditions' => $action, 'max_share_percent' => 0],
            ['conditions' => $action, 'max_share_percent' => 100.0001],
            ['conditions' => $action, 'max_share_percent' => '33.33333'],
            ['conditions' => $action, 'action_account_prefixes' => ['60']],
            ['conditions' => ['action' => [['type_id' => $type, 'value_id' => $value]], 'funded' => []]],
            ['conditions' => ['action' => [['type_id' => $this->types['stredisko'], 'value_id' => $this->values['A']]], 'funded' => []]],
            ['conditions' => ['action' => [['type_id' => 1, 'value_id' => 999999999]]]],
            ['conditions' => ['other' => []]],
            ['conditions' => 'A'],
        ] as $override) $this->expectError(fn() => $this->plain($override), 'funding_work_invalid');
        self::assertSame('33.3333', $this->detail($this->grant(['A'], [], ['max_share_percent' => 33.3333]))['source']['max_share_percent']);
        $this->expectError(fn() => $this->plain(['conditions' => null]), 'funding_work_invalid');
    }

    /** A23 (R18): použitá hodnota ani typ nejde smazat, archivace nic nemění, přesun ano a odchod ze skupiny označí jen svůj zdroj. */
    public function testDimensionChangesAffectOnlyTheirSource(): void
    {
        $dimensions = $this->c->get(DimensionService::class);
        $repository = $this->c->get(DimensionRepository::class);
        $this->value('akce', 'C');
        $unused = $this->grant(['C']);
        self::assertTrue($repository->valueInUse($this->values['C']));
        self::assertTrue($repository->typeInUse($this->types['akce']));
        foreach ([fn() => $dimensions->deleteValue($this->supplier, $this->values['C']), fn() => $dimensions->deleteType($this->supplier, $this->types['akce'])] as $delete) {
            try {
                $delete();
            } catch (DimensionException) {
            }
        }
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM dimension_values WHERE id = ?');
        $q->execute([$this->values['C']]);
        self::assertSame(1, (int) $q->fetchColumn());

        $this->post([['518', 100, ['A1']], ['501', 30, ['B']]]);
        $source = $this->grant();
        $this->pdo->prepare('UPDATE dimension_values SET is_active = 0 WHERE id IN (?, ?)')->execute([$this->values['A'], $this->values['A1']]);
        self::assertSame([100, 100], $this->sums($source));
        $this->pdo->prepare('UPDATE dimension_values SET parent_id = ? WHERE id = ?')->execute([$this->values['B'], $this->values['A1']]);
        self::assertSame([0, 0], $this->sums($source));

        $group = $repository->createGroup('Synthetic group');
        $repository->setSupplierGroup($this->supplier, $group);
        $this->pdo->prepare('INSERT INTO dimension_types(supplier_group_id, code, name) VALUES (?, ?, ?)')->execute([$group, 'syn_group', 'Synthetic group type']);
        $type = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO dimension_values(type_id, supplier_group_id, code, name) VALUES (?, ?, ?, ?)')->execute([$type, $group, 'G', 'Synthetic G']);
        $shared = $this->plain(['conditions' => ['action' => [['type_id' => $type, 'value_id' => (int) $this->pdo->lastInsertId()]], 'funded' => []]]);
        self::assertSame([], $this->reasons($shared));
        $repository->setSupplierGroup($this->supplier, null);
        self::assertSame([['value_unavailable'], []], [$this->reasons($shared), $this->reasons($unused)]);
        // Název zdroje s nedostupnou hodnotou jde upravit dál.
        $detail = $this->work->update($this->supplier, $this->periods[2026], $shared, $this->input(['title' => 'Synthetic rename']), 1, '', $this->actor);
        self::assertSame('Synthetic rename', $detail['source']['title']);
    }

    /** A24: ukázková data se s použitou hodnotou neodeberou, období se zdrojem nejde smazat a klon nezná žádný nový sloupec bez pravidla. */
    public function testSampleDataPeriodDeletionAndCloneRules(): void
    {
        $this->grant(['A1']);
        $this->pdo->prepare("INSERT INTO sample_data_entries(supplier_id, entity_type, entity_id) VALUES (?, 'dimension_value', ?)")->execute([$this->supplier, $this->values['A1']]);
        try {
            $this->c->get(SampleDimensionPurger::class)->purge($this->supplier);
            self::fail('Hodnotu použitou v podmínce zdroje nejde odebrat s ukázkovými daty.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('nonprofit_funding_work_conditions', $e->getMessage());
        }
        $dependencies = (new \ReflectionClass(AccountingPeriodDeletion::class))->getConstants();
        self::assertStringContainsString('nonprofit_funding_work_sources', json_encode($dependencies));
        $this->work->create($this->supplier, $this->periods[2027], $this->input(['valid_from' => '2027-01-01', 'valid_to' => '2027-12-31', 'conditions' => $this->conditions(['A'])]), $this->actor);
        try {
            $this->c->get(AccountingPeriodDeletion::class)->delete($this->supplier, $this->periods[2027], (int) $this->pdo->query("SELECT row_version FROM accounting_periods WHERE id = {$this->periods[2027]}")->fetchColumn());
            self::fail('Období se zdrojem nejde smazat.');
        } catch (AccountingPeriodDeletionException $e) {
            self::assertContains('nonprofit_funding_work_sources', $e->extra['tables'] ?? [], $e->getMessage());
        }
        $policy = json_encode((new \ReflectionClass(AnonymizationPolicy::class))->getConstants(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        self::assertStringContainsString('"nonprofit_funding_work_exceptions":{"doc_type":"keep","reason":"text"}', $policy);
        $seeds = json_encode((new \ReflectionClass(GlobalSeedTables::class))->getConstants(), JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach (['conditions', 'exceptions'] as $table) self::assertStringContainsString('nonprofit_funding_work_' . $table, $seeds);
    }

    /** Nová ruční částka po zrušené má vyšší verzi, okno otevřené nad zrušenou ji proto nepřepíše. Platí i pro částky převzaté z ručních vazeb. */
    public function testNewManualAmountContinuesTheVersionOfTheRemovedOne(): void
    {
        [, [$line]] = $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
        $source = $this->grant();
        $current = fn(): array => array_values(array_filter(array_column($this->detail($source)['groups'], 'exception')))[0];
        $this->exception($source, $line, 400);
        $old = $current();
        $this->work->removeException($this->supplier, $this->periods[2026], $old['id'], $old['row_version'], 'Synthetic', $this->actor);
        $this->exception($source, $line, 400);
        $new = $current();
        self::assertGreaterThan($old['row_version'], $new['row_version']);
        $this->expectError(fn() => $this->exception($source, $line, 300, version: $old['row_version']), 'funding_work_version_conflict');
        $this->exception($source, $line, 300, version: $new['row_version']);
        self::assertSame(30000, $current()['amount_cents']);

        $exception = $current();
        $this->work->removeException($this->supplier, $this->periods[2026], $exception['id'], $exception['row_version'], 'Synthetic', $this->actor);
        $q = $this->pdo->prepare('SELECT doc_type, doc_id, account_id, 20000 amount_cents FROM nonprofit_funding_work_exceptions WHERE id = ?');
        $q->execute([$exception['id']]);
        (new \ReflectionMethod($this->work, 'insertExceptions'))->invoke($this->work, $this->supplier, $source, $q->fetchAll(\PDO::FETCH_ASSOC), $this->actor);
        self::assertSame(20000, $current()['amount_cents']);
        self::assertGreaterThan($exception['row_version'], $current()['row_version']);
    }

    /** A25: zápis jen s právem a z přihlášené relace, cizí firma nic neuvidí, uzavřené období drží data. */
    public function testPermissionsForeignCompanyAndClosedPeriod(): void
    {
        [, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $body = ['line_id' => $line, 'amount_cents' => 5000, 'seen_net_cents' => 10000, 'seen_claimed_cents' => 10000, 'seen_action_cents' => 10000, 'reason' => 'Synthetic'];
        $count = fn(): int => (int) $this->pdo->query("SELECT COUNT(*) FROM nonprofit_funding_work_exceptions WHERE supplier_id = {$this->supplier}")->fetchColumn();
        $action = $this->c->get(FundingWorkAction::class);
        $call = function (string $method, array $body, array $permissions, string $auth = 'session', ?int $supplier = null, array $args = []) use ($action, $source): int {
            $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/accounting/periods/1/funding-work')->withParsedBody($body)->withQueryParams($body)
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier ?? $this->supplier)->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'staff'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)->withAttribute('auth.effective_role', new EffectiveRole(91, 'Synthetic role', 'staff', true, $permissions));
            return $action->$method($request, (new ResponseFactory())->createResponse(), $args + ['id' => (string) $this->periods[2026], 'sid' => (string) $source, 'xid' => '1'])->getStatusCode();
        };
        $foreign = $this->createIsolatedSupplier($this->pdo, $this->supplier);
        foreach (['saveException', 'removeException', 'preview'] as $method) {
            self::assertSame(403, $call($method, $body, ['accounting' => 1]), $method);
            self::assertSame(403, $call($method, $body, ['accounting' => 2], 'bearer'), $method);
        }
        self::assertSame(404, $call('saveException', $body, ['accounting' => 2], 'session', $foreign));
        self::assertSame(404, $call('removeException', ['expected_version' => 1, 'reason' => 'Synthetic'], ['accounting' => 2], 'session', $foreign));
        self::assertSame(404, $call('preview', ['source_id' => $source, 'expected_version' => 1] + $this->input(), ['accounting' => 2], 'session', $foreign));
        self::assertSame(403, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 0]));
        self::assertSame(200, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 1]));
        self::assertSame(404, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 1], 'session', $foreign));
        foreach (['', 'x', '1,', '-1', '0', "1\n", ['1']] as $sources) self::assertSame(422, $call('sourceTotals', ['sources' => $sources], ['accounting' => 1]));
        self::assertSame(422, $call('saveException', ['amount_cents' => -1] + $body, ['accounting' => 2]));
        self::assertSame(422, $call('saveException', ['action_cents' => 4999] + $body, ['accounting' => 2]), 'Náklady akce pod hrazenou částkou.');
        self::assertSame(422, $call('saveException', ['later_cents' => 1] + $body, ['accounting' => 2]));
        self::assertSame(422, $call('saveException', ['document_key' => 'x', 'account_id' => 1, 'amount_cents' => 1, 'seen_net_cents' => 0, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0], ['accounting' => 2]));
        self::assertSame(404, $call('saveException', ['document_key' => 'entry:999999999', 'account_id' => 1, 'amount_cents' => 1, 'seen_net_cents' => 0, 'seen_claimed_cents' => 0, 'seen_action_cents' => 0], ['accounting' => 2]));
        self::assertSame(0, $count());
        self::assertSame(200, $call('saveException', $body, ['accounting' => 2]));
        self::assertSame(200, $call('preview', $this->input(), ['accounting' => 2]));
        self::assertSame(422, $call('preview', ['source_id' => 'x'] + $this->input(), ['accounting' => 2]));
        $exception = $this->group($source)['exception'];
        $this->setPeriodStatus(2026, 'closed');
        self::assertSame(409, $call('saveException', ['expected_version' => 1] + $body, ['accounting' => 2]));
        self::assertSame(409, $call('removeException', ['expected_version' => 1, 'reason' => 'x'], ['accounting' => 2], 'session', null, ['xid' => (string) $exception['id']]));
        self::assertSame(409, $call('preview', $this->input(), ['accounting' => 2]));
        self::assertSame([1, 5000], [$count(), $this->group($source)['exception']['amount_cents']]);
        $map = new RoutePermissionMap();
        foreach ([['POST', 'sources/preview'], ['PUT', 'sources/1/exceptions'], ['POST', 'exceptions/1/remove']] as [$method, $path]) {
            $rule = $map->match($method, '/api/accounting/periods/1/funding-work/' . $path);
            self::assertSame(['accounting', 2], [$rule?->key, $rule?->minimum->value], $path);
        }
    }

    /** Náklady akce se rovnají Výsledovce po dimenzi i předvaze s filtrem, a to i se stornem, přeúčtováním, dobropisem, rozpadem a alokací, v obou letech. */
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    #[TestWith([5])]
    public function testActionCostsEqualTheProfitStatementOnRandomData(int $seed): void
    {
        $this->randomLedger($seed);
        foreach ([2026, 2027] as $year) {
            $period = $this->periods[$year];
            $profit = $this->c->get(DimensionProfitService::class)->build($this->supplier, $this->types['akce'], "$year-01-01", "$year-12-31", [$this->supplier]);
            foreach ([['A'], ['A1'], ['B'], ['A', 'S'], ['B', 'T']] as $values) {
                $filter = $this->c->get(DimensionService::class)->filters($this->supplier, array_map(fn(string $code): int => $this->values[$code], $values));
                $rows = $this->c->get(TrialBalanceService::class)->build($this->supplier, $period, null, null, true, false, $filter)['rows'];
                $sum = static fn(array $prefixes): int => array_sum(array_map(static fn(array $row): int => array_any($prefixes, static fn(string $prefix): bool => str_starts_with($row['account_code'], $prefix)) ? (int) round(($row['turnover_md'] - $row['turnover_d']) * 100) : 0, $rows));
                $expected = $sum(['5']);
                $source = $this->work->create($this->supplier, $period, $this->input(['valid_from' => "$year-01-01", 'valid_to' => "$year-12-31", 'conditions' => $this->conditions($values)]), $this->actor)['source']['id'];
                $totals = $this->work->detail($this->supplier, $period, $source)['totals']['dimension'];
                self::assertNotSame(0, $expected);
                // Rozpad na dvou osách zaokrouhluje předvaha i nároky po řádcích stejně.
                self::assertSame([$expected, $expected], [$totals['action_cents'], $totals['claimed_cents']], $year . ' ' . implode('+', $values));
                // Účty akce užší než způsobilé: hrazený náklad mimo ně akci nezvýší.
                $narrow = array_slice(['501', '502', '518', '549'], mt_rand(0, 2), mt_rand(1, 2));
                $source = $this->work->create($this->supplier, $period, $this->input(['valid_from' => "$year-01-01", 'valid_to' => "$year-12-31", 'conditions' => $this->conditions($values), 'action_account_prefixes' => $narrow]), $this->actor)['source']['id'];
                $totals = $this->work->detail($this->supplier, $period, $source)['totals']['dimension'];
                self::assertSame([$sum($narrow), $expected], [$totals['action_cents'], $totals['claimed_cents']], $year . ' ' . implode('+', $values) . ' ' . implode(',', $narrow));
                if (count($values) === 1) {
                    $row = array_values(array_filter($profit['rows'], fn(array $row): bool => ($row['value_id'] ?? null) === $this->values[$values[0]]))[0];
                    self::assertSame(-$expected, (int) round($row['total']['result'] * 100), "Výsledovka $year $values[0]");
                }
            }
        }
    }

    /** Dávka zdrojů dá totéž co všechny zdroje najednou, hledání zápisů žádný nevynechá a převzetí do J6 sedí na součty. */
    #[TestWith([1, true])]
    #[TestWith([2, true])]
    #[TestWith([3, false])]
    #[TestWith([4, false])]
    #[TestWith([5, false])]
    public function testBatchesMatchAllSourcesOnRandomData(int $seed, bool $overlap): void
    {
        ['costs' => $costs, 'textual' => $textual, 'zero' => $zero] = $this->randomLedger($seed);
        $plain = $this->plain();
        foreach (array_slice($costs, 0, 6) as $line) $this->allocate($plain, $line, 0.01);
        $sources = [];
        $conditions = $overlap ? [[['A'], []], [['A'], ['A1']], [['B'], ['T']], [['A', 'S'], []], [['A', 'B'], []]] : [[['A'], ['S']], [['A'], ['T']], [['B'], ['S']], [['B'], ['T']]];
        foreach ($conditions as $i => [$action, $funded]) {
            $sources[] = $this->grant($action, $funded, ['valid_from' => $i === 2 ? '2026-04-10' : '2026-01-01', 'valid_to' => $i === 3 ? '2026-08-20' : '2026-12-31', 'action_account_prefixes' => $i === 1 ? ['518'] : array_slice(['501', '502', '518', '549'], mt_rand(0, 3), mt_rand(0, 3)), 'account_prefixes' => match ($i) { 0 => ['50', '518'], 3 => ['501', '549'], default => [] }]);
        }
        foreach (array_slice($costs, 6, 4) as $line) {
            $q = $this->pdo->prepare('SELECT ROUND(amount * 40) FROM journal_entry_lines WHERE id = ?');
            $q->execute([$line]);
            try {
                $this->exception($sources[0], $line, (int) $q->fetchColumn() / 100);
            } catch (\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException) {
            }
        }
        // Ruční částky a vazby i u faktur s více zápisy, na které každý zdroj nedosáhne.
        $q = $this->pdo->prepare("SELECT l.id, ROUND(l.amount * 40) FROM journal_entry_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN chart_of_accounts a ON a.id = l.account_id
            WHERE e.supplier_id = ? AND e.period_id = ? AND e.source_type = 'purchase_invoice' AND a.account_code LIKE '5%' AND l.side = 'debit' ORDER BY l.id LIMIT 90");
        $q->execute([$this->supplier, $this->periods[2026]]);
        $manual = 0;
        foreach ($q->fetchAll(\PDO::FETCH_NUM) as $i => [$line, $cents]) {
            try {
                if ($i % 3 === 0) $this->allocate($plain, (int) $line, 0.01);
                else $this->exception($sources[$i % count($sources)], (int) $line, $cents / 100, version: null, action: $cents / 100);
                ++$manual;
            } catch (\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException) {
            }
        }
        self::assertGreaterThan(8, $manual);
        // „Doloženo“ přehledu i detailu = „K doložení“ soupisky, zbytek hrazeného je v ní „Ke kontrole“.
        $review = 0;
        foreach ($this->work->sourceTotals($this->supplier, $this->periods[2026], $sources)['sources'] as ['id' => $id, 'totals' => $row]) {
            $list = $this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $id)['totals'];
            self::assertSame([$row['documented_cents'], $row['allocated_cents'] - $row['documented_cents']], [(int) round($list['amount'] * 100), (int) round($list['review'] * 100)]);
            self::assertSame($row, $this->detail($id)['totals']);
            $review += abs($row['allocated_cents'] - $row['documented_cents']);
        }
        self::assertGreaterThan(0, $review);
        $claims = $this->claims();
        // Hledání zápisů nesmí žádný vynechat: náklad by chyběl bez hlášení. Středisko jen textem a rozpad s nulovým dílem jsou v datech.
        $filters = (new \ReflectionProperty(FundingDimensionClaims::class, 'filters'))->getValue($claims);
        [$reached, $stream] = array_map(static fn(string $name): \ReflectionMethod => new \ReflectionMethod(FundingDimensionClaims::class, $name), ['reached', 'stream']);
        $hits = [];
        foreach ([...array_map(static fn(int $key): array => [$key], array_keys($filters)), array_keys($filters)] as $some) {
            $expected = array_keys(iterator_to_array($stream->invoke($claims, null, $some)));
            $actual = array_keys($reached->invoke($claims, $some));
            sort($actual);
            self::assertSame($expected, $actual);
            self::assertNotSame([], $actual);
            if (count($some) === 1) foreach ([$textual, $zero] as $entry) $hits[$entry] = ($hits[$entry] ?? 0) + (int) in_array($entry, $actual, true);
        }
        // Textové středisko trefí i filtr se střediskem, rozpad filtr obou svých hodnot.
        self::assertGreaterThanOrEqual(2, min($hits));
        $expected = $claims->totals($sources, $all);
        self::assertGreaterThan(0, $expected[$sources[0]]['claimed_cents']);
        foreach ([1, 2, 3] as $size) foreach (array_chunk($sources, $size) as $batch) {
            self::assertEquals(array_intersect_key($expected, array_flip($batch)), $claims->totals($batch, $index));
            foreach ($batch as $source) self::assertSame($all[$source], $index[$source]);
        }
        // Souhrn a stránka skupin čtou doklady různou cestou a musí dát totéž.
        foreach ($sources as $source) {
            $paged = ['claimed_cents' => 0, 'action_cents' => 0, 'reasons' => []];
            foreach ($claims->page($source, $all[$source]) as $row) {
                $paged['claimed_cents'] += $row['claimed_cents'];
                $paged['action_cents'] += $row['action_cents'];
                foreach ($row['reasons'] as $code => $cents) $paged['reasons'][$code] = ($paged['reasons'][$code] ?? 0) + $cents;
            }
            self::assertEquals(['claimed_cents' => $expected[$source]['claimed_cents'], 'action_cents' => $expected[$source]['action_cents'], 'reasons' => array_map(static fn(array $reason): int => $reason['cents'], $expected[$source]['reasons'])], $paged);
        }
        $sums = $reasons = [];
        foreach ($claims->claims($sources) as $claim) {
            $sum = &$sums[$claim['source_id']];
            foreach (['claimed_cents', 'action_cents'] as $field) $sum[$field] = ($sum[$field] ?? 0) + $claim[$field];
            unset($sum);
            foreach ($claim['reasons'] as $code => $cents) $reasons[$claim['source_id']][$code] = ($reasons[$claim['source_id']][$code] ?? 0) + $cents;
            self::assertSame($claim['dimension_cents'], array_sum(array_column($claim['lines'], 'funded_share_cents')), $claim['key']);
        }
        foreach ($sources as $source) {
            self::assertSame(['claimed_cents' => $expected[$source]['claimed_cents'], 'action_cents' => $expected[$source]['action_cents']], $sums[$source]);
            self::assertEquals(array_map(static fn(array $reason): int => $reason['cents'], $expected[$source]['reasons']), $reasons[$source] ?? []);
            // Stránka detailu dočítá doklady znovu podle klíčů.
            self::assertSame($expected[$source]['claimed_cents'], array_sum(array_column($claims->page($source, $all[$source]), 'claimed_cents')));
        }
    }

    /** Náhodné doklady všech druhů. @return array{costs:list<int>,textual:int,zero:int} samostatné náklady, zápis se střediskem jen v textu a rozpad s nulovým dílem */
    private function randomLedger(int $seed): array
    {
        mt_srand($seed * 7919);
        $pick = static fn(array $from): mixed => $from[mt_rand(0, count($from) - 1)];
        $dimensions = [[], ['A'], ['A1'], ['B'], ['A', 'S'], ['B', 'T'], ['A' => 0.5, 'B' => 0.5], ['A1' => 0.35, 'B' => 0.65, 'S'], ['A' => 0.25, 'B' => 0.75, 'S' => 0.5, 'T' => 0.5]];
        $date = static fn(int $from = 1, int $year = 2026): string => sprintf('%d-%02d-%02d', $year, mt_rand($from, 12), mt_rand(1, 28));
        $lines = static function (int $sign = 1) use ($pick, $dimensions): array {
            $out = [];
            for ($i = mt_rand(1, 3); $i > 0; --$i) $out[] = [$pick(['501', '502', '518', '549']), $sign * mt_rand(1, 90000) / 100, $pick($dimensions)];
            return $out;
        };
        $costs = [];
        // Každý druh aspoň dvakrát, zbytek náhodně.
        $kinds = [...range(0, 13), ...range(0, 13), 14, 15, 14, 15];
        for ($i = 0; $i < 64; ++$i) {
            $kind = $kinds[$i] ?? mt_rand(0, 15);
            $invoice = $kind < 6 || $kind > 9 ? $this->invoice() : null;
            [$entry, $ids] = $this->post($lines(), $when = $date(), $invoice === null ? $pick([['manual', null], ['cash', 5000000 + $i]]) : ['purchase_invoice', $invoice]);
            $later = static fn(): string => mt_rand(0, 4) === 0 ? $date(1, 2027) : max($when, $date(6));
            if ($kind === 0) $this->post($lines(-1), $later(), ['purchase_invoice', $this->invoice($invoice)]);
            elseif ($kind === 1) {
                $this->reverse($entry, $later());
                if (mt_rand(0, 1)) $this->post($lines(), '2026-12-29', ['purchase_invoice', $invoice]);
            } elseif ($kind === 2) {
                [$second] = $this->post($lines(), $date());
                $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$this->supplier, $invoice, $second]);
            } elseif ($kind === 6) $this->post($lines(-1), $date(), $pick([['manual', null], ['purchase_invoice', $this->invoice()]]));
            elseif ($kind === 7) $this->internal($entry);
            elseif ($kind === 8) $this->reverse($entry, $later());
            elseif ($kind === 10) {
                // Oprava pod měkkým zámkem: storno, odpojení a nové zaúčtování.
                $this->reverse($entry, $later());
                $this->detach($entry);
                $this->post($lines(), '2026-12-29', ['purchase_invoice', $invoice]);
            } elseif ($kind === 11) {
                // Společná alokace, většinou zrušená, v témže nebo v dalším období.
                [, [$shared]] = $this->post([['518', mt_rand(1000, 90000) / 100, $pick([['A'], ['A', 'S'], ['B', 'T']])]], $when, ['purchase_invoice', $this->invoice()]);
                $batch = $this->share([$shared], '2026-12-30');
                if ($i !== 11) $this->unshare($batch, $i === 25 || mt_rand(0, 1) ? '2027-01-20' : '2026-12-31');
            } elseif ($kind === 12) $this->post([['501', -mt_rand(1, 5000) / 100, $pick($dimensions)]], $later(), ['purchase_invoice', $this->invoice($invoice)]);
            elseif ($kind === 13) {
                $chain = $entry;
                for ($step = mt_rand(2, 4); $step > 0; --$step) $chain = $this->reverse($chain, $step === 1 ? $later() : max($when, '2026-12-28'));
            }
            elseif ($kind > 13) {
                // Přeúčtování na jinou hodnotu nebo účet: samostatným interním dokladem, nebo druhým zápisem faktury s dobropisem.
                $amount = mt_rand(100, 90000) / 100;
                [$move] = $this->post([[$pick(['501', '518']), $amount, $pick($dimensions)], [$pick(['501', '518']), -$amount, $pick($dimensions)]], $when);
                if ($kind === 14) $this->internal($move);
                if ($kind === 15) {
                    $this->pdo->prepare("INSERT INTO journal_document_postings(supplier_id, doc_type, doc_id, entry_id) VALUES (?, 'purchase_invoice', ?, ?)")->execute([$this->supplier, $invoice, $move]);
                    $this->post($lines(-1), $later(), ['purchase_invoice', $this->invoice($invoice)]);
                }
            } else $costs[] = $ids[0];
        }
        $this->pdo->prepare("INSERT INTO cost_centers(supplier_id, code, name) VALUES (?, 'S', 'Synthetic S')")->execute([$this->supplier]);
        $this->pdo->prepare('UPDATE dimension_values SET cost_center_id = ? WHERE id = ?')->execute([(int) $this->pdo->lastInsertId(), $this->values['S']]);
        $this->pdo->prepare("UPDATE dimension_types SET kind = 'cost_center' WHERE id = ?")->execute([$this->types['stredisko']]);
        [$textual, [$line]] = $this->post([['518', 40, ['A']]]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET cost_center = 'S' WHERE id = ?")->execute([$line]);
        [$zero] = $this->post([['501', 0.01, ['A' => 0.9, 'B' => 0.1, 'S']]]);
        return ['costs' => $costs, 'textual' => $textual, 'zero' => $zero];
    }

    /** A27 (P1 až P9): seznam pro J6 má stálý tvar i otisk, nese i zdroj s vazbami a neotevírá transakci. */
    public function testHandoverListAndFingerprint(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 100, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        [, [$other]] = $this->post([['501', 40]]);
        [, [$income]] = $this->post([['691', -100]]);
        $grant = $this->grant(['A'], [], ['income_line_ids' => [$income]]);
        $plain = $this->plain();
        $this->allocate($plain, $other, 40);
        $service = $this->c->get(FundingClaims::class);
        $period = ['id' => $this->periods[2026], 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'];
        $list = $service->handover($this->supplier, $period, [$plain, $grant]);
        $cancelled = $this->plain();
        $this->work->cancel($this->supplier, $period['id'], $cancelled, 1, 'Synthetic', $this->actor);
        foreach ([$cancelled, $grant + 100000] as $missing) $this->expectError(fn() => $service->fingerprints($this->supplier, $period, [$plain, $missing]), 'funding_work_not_found');
        self::assertSame([$grant => true, $plain => false], array_replace([$grant => null, $plain => null], array_column($list['sources'], 'dimension_based', 'id')));
        self::assertSame([['line_id' => $income, 'signed_cents' => 10000, 'date' => '2026-06-01', 'state' => 'ok', 'reason' => null]], $list['sources'][$grant]['incomes']);
        $claims = array_column(iterator_to_array($list['claims'], false), null, 'source_id');
        self::assertSame(["purchase_invoice:$invoice", 10000, 'dimension', [[$line, 10000]]], [$claims[$grant]['document_key'], $claims[$grant]['claimed_cents'], $claims[$grant]['origin'],
            array_map(static fn(array $l): array => [$l['line_id'], $l['funded_share_cents']], $claims[$grant]['lines'])]);
        self::assertSame([4000, 'link', [[$other, 4000]]], [$claims[$plain]['claimed_cents'], $claims[$plain]['origin'], array_map(static fn(array $l): array => [$l['line_id'], $l['assigned_cents']], $claims[$plain]['lines'])]);
        $missing = array_diff(['key', 'document_key', 'account_id', 'net_cents', 'claimed_cents', 'origin', 'reasons', 'lines', 'later_cents', 'later_lines'], array_keys($claims[$plain]), array_keys($claims[$grant]));
        self::assertSame([], $missing);

        // Vazba na interní doklad a na dobropis má stejný klíč dokladu jako zdroj z dimenzí, zrušený náklad brání převzetí.
        [$entry, [$linked]] = $this->post([['549', 30, ['A']]]);
        $internal = $this->internal($entry);
        $this->exception($grant, $linked, 0);
        $this->allocate($plain, $linked, 30);
        $claims = [];
        foreach ($service->handover($this->supplier, $period, [$plain, $grant])['claims'] as $claim) $claims[$claim['source_id']][] = $claim;
        self::assertContains("internal_document:$internal", array_column($claims[$plain], 'document_key'));
        $this->reverse($entry, '2026-08-01');
        $stale = array_values(array_filter(iterator_to_array($service->handover($this->supplier, $period, [$plain])['claims'], false), static fn(array $claim): bool => $claim['reasons'] !== []));
        self::assertSame([['blocks' => true, 'open' => true]], array_values(FundingClaims::rules($stale[0]['reasons'])));

        $print = fn(): array => $service->fingerprints($this->supplier, $period, [$grant, $plain]);
        $before = $print();
        $version = $this->detail($grant)['source']['row_version'];
        $this->work->update($this->supplier, $period['id'], $grant, $this->input(['title' => 'Synthetic rename', 'contract_ref' => 'SYN-2']), $version, '', $this->actor);
        self::assertSame($before, $print());
        $this->post([['518', -30]], '2027-02-01', ['purchase_invoice', $this->invoice($invoice)]);
        $later = $print();
        self::assertNotSame($before[$grant], $later[$grant], 'Pozdější oprava mění důvod, i když částka zůstává.');
        self::assertSame($before[$plain], $later[$plain]);
        $claim = iterator_to_array($this->claims()->claims([$grant]), false)[0];
        self::assertSame([-3000, [-3000]], [$claim['later_cents'], array_column($claim['later_lines'], 'signed_cents')]);
        [, [$small]] = $this->post([['502', 10, ['A']]]);
        $before = $print()[$grant];
        $this->exception($grant, $small, 10, action: 10);
        self::assertNotSame($before, $manual = $print()[$grant], 'Ruční částka mění otisk i při stejném výsledku.');
        // Přeúčtování na jiné řádky nemění částky, ale řádky nároku ano.
        $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id = $line")->fetchColumn();
        $totals = $this->detail($grant)['totals'];
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        $this->lines($entry, [['518', 100, ['A']]]);
        self::assertSame($totals, $this->detail($grant)['totals']);
        self::assertNotSame($manual, $print()[$grant]);
    }

    /** A21: soupiska i vstup balíčku zdroje z dimenzí mají součet „hrazeno ze zdroje“, i po ruční částce a dobropisu; pozdější oprava ho nemění. */
    public function testDocumentListAndPackageSumToClaimedCosts(): void
    {
        $invoice = $this->invoice();
        [, [$line]] = $this->post([['518', 1000, ['A' => 0.6, 'B' => 0.4]], ['501', 50, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->post([['518', -100, ['A' => 0.6, 'B' => 0.4]]], '2026-06-20', ['purchase_invoice', $this->invoice($invoice)]);
        [, [$manual]] = $this->post([['502', 300, ['A']]]);
        $this->post([['549', -20, ['A']]], '2026-07-02');
        $source = $this->grant();
        $this->exception($source, $manual, 200);
        $selection = ['basis' => FundingDocumentPackageSource::WORK, 'period_id' => $this->periods[2026], 'source_id' => $source];
        $lists = fn(): array => [$this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $source), $this->c->get(FundingDocumentPackageSource::class)->documentList($this->supplier, $selection, null, 100)];
        $check = function (float $amount, float $review) use ($lists, $source): array {
            foreach ($lists() as $list) {
                self::assertSame([$amount, $review], [$list['totals']['amount'], $list['totals']['review']]);
                self::assertEqualsWithDelta($this->outcome($source)['claimed_cents'] / 100, $amount + $review, 0.001);
                self::assertSame($amount + $review, $list['funding']['drawdown']);
                self::assertSame((int) round($amount * 100), $this->detail($source)['totals']['documented_cents']);
            }
            return $list;
        };
        $list = $check(770.0, 0.0);
        self::assertSame('vazby v pořádku', $list['funding']['status']);
        self::assertEqualsCanonicalizing([590.0, 0.0, 200.0, -20.0], array_map(static fn(array $d): float => (float) $d['amount'], $list['documents']));
        $note = array_values(array_filter($list['documents'], static fn(array $d): bool => (float) $d['amount'] === 0.0))[0];
        self::assertContains('Dobropis je už odečtený v částce své faktury', $note['checks']);

        // Překročený nárok se sčítá zvlášť.
        $other = $this->grant();
        self::assertContains('overclaimed', $this->reasons($source));
        $list = $check(-20.0, 790.0);
        self::assertSame('některé vazby vyžadují kontrolu', $list['funding']['status']);
        $this->work->cancel($this->supplier, $this->periods[2026], $other, 1, 'Synthetic', $this->actor);

        // Pozdější oprava jen upozorní.
        $this->post([['501', -50, ['A']]], '2027-02-01', ['purchase_invoice', $this->invoice($invoice)]);
        $check(770.0, 0.0);
        self::assertSame(-50, $this->reasonCents($source)['later_correction']);
        self::assertTrue($this->outcome($source)['final']);
    }

    /** A21, R29: v soupisce, balíčku i seznamu pro J6 je doklad jednou, i po odpojení zápisu, dobropisu na jiném účtu a zrušené alokaci. */
    public function testDocumentListKeepsWholeDocuments(): void
    {
        $source = $this->grant();
        $selection = ['basis' => FundingDocumentPackageSource::WORK, 'period_id' => $this->periods[2026], 'source_id' => $source];
        $period = ['id' => $this->periods[2026], 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'];
        $check = function (array $expected) use ($source, $selection, $period): array {
            foreach ([$this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $source), $this->c->get(FundingDocumentPackageSource::class)->documentList($this->supplier, $selection, null, 100)] as $list) {
                self::assertEqualsCanonicalizing($expected, array_map(static fn(array $d): float => (float) $d['amount'], $list['documents']));
                self::assertNotContains('Doklad má storno nebo opravu, která není mezi vazbami zdroje', array_merge(...array_column($list['documents'], 'checks')));
            }
            $claims = array_column(iterator_to_array($this->c->get(FundingClaims::class)->handover($this->supplier, $period, [$source])['claims'], false), 'claimed_cents');
            self::assertEquals(array_sum($expected), array_sum($claims) / 100);
            return $list;
        };
        // Doklad po opravě pod měkkým zámkem.
        $invoice = $this->invoice();
        [$old] = $this->post([['518', 1000, ['A']]], '2026-06-01', ['purchase_invoice', $invoice]);
        $this->reverse($old, '2026-06-20');
        $this->detach($old);
        $this->post([['518', 900, ['A']]], '2026-06-21', ['purchase_invoice', $invoice]);
        $list = $check([900.0]);
        self::assertSame(['purchase_invoice', $invoice], [$list['documents'][0]['doc_kind'], (int) $list['documents'][0]['doc_id']]);
        // Dobropis na jiném nákladovém účtu snižuje fakturu a v soupisce je s nulou.
        $second = $this->invoice();
        $this->post([['518', 500, ['A']]], '2026-06-02', ['purchase_invoice', $second]);
        $this->post([['501', -100, ['A']]], '2026-06-25', ['purchase_invoice', $this->invoice($second)]);
        $check([900.0, 400.0, 0.0]);
        // Alokace zrušená až v dalším období.
        [, [$line]] = $this->post([['518', 70, ['A']]], '2026-05-01', ['purchase_invoice', $this->invoice()]);
        $this->unshare($this->share([$line], '2026-06-30'), '2027-02-10');
        // Alokace i její zrušení mají uvnitř akce součet nula, náklad se nemění v žádném roce a soupiska nemá na co upozornit.
        $list = $check([900.0, 400.0, 0.0, 70.0]);
        // Pozdější oprava do soupisky nepatří, částka se nemění.
        $before = count($list['documents']);
        $this->post([['502', -30, ['A']]], '2027-02-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertCount($before, $check([900.0, 400.0, 0.0, 70.0])['documents']);
    }

    /** Zapnutí podmínek uvolní všechny vazby zdroje: historie se vejde do meze parametrů a počet dotazů neroste s počtem dokladů. */
    public function testConversionOfManyLinksIsBatched(): void
    {
        $queries = [];
        foreach (['A' => 10, 'B' => 100] as $value => $size) {
            $source = $this->plain();
            for ($i = 0; $i < $size; ++$i) {
                [, [$line]] = $this->post([['518', 10, [$value]]], '2026-06-01', ['purchase_invoice', $this->invoice()]);
                $this->allocate($source, $line, 5);
            }
            $count = fn(): int => array_sum(array_column($this->pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_insert', 'Com_update')")->fetchAll(\PDO::FETCH_ASSOC), 'Value'));
            $input = $this->input(['conditions' => $this->conditions([$value])]);
            $hash = $this->work->preview($this->supplier, $this->periods[2026], $source, $input, 1, [], $this->actor)['preview_hash'];
            $before = $count();
            $this->work->update($this->supplier, $this->periods[2026], $source, $input, 1, 'Synthetic', $this->actor, [], $hash);
            $queries[] = $count() - $before;
            self::assertSame($size * 500, $this->outcome($source)['claimed_cents']);
            foreach ($this->pdo->query("SELECT id, row_version FROM nonprofit_funding_work_exceptions WHERE source_id = $source")->fetchAll(\PDO::FETCH_ASSOC) as $row) $this->remove(array_map(intval(...), $row));
            $this->work->cancel($this->supplier, $this->periods[2026], $source, 2, 'Synthetic', $this->actor);
        }
        self::assertLessThanOrEqual($queries[0], $queries[1]);
        $events = array_fill(0, 7000, ['source_updated', null, null, null, null]);
        (new \ReflectionMethod(FundingWorkService::class, 'history'))->invoke($this->work, $this->supplier, $source, $events, null, $this->actor);
        self::assertGreaterThanOrEqual(7000, (int) $this->pdo->query("SELECT COUNT(*) FROM nonprofit_funding_work_history WHERE source_id = $source")->fetchColumn());
    }

    /** Účet s ruční částkou je používaný: osnova ho nenabídne ke smazání a databáze smazání nepustí. */
    public function testAccountWithManualAmountIsInUse(): void
    {
        [$entry, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $this->exception($source, $line, 40);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        self::assertContains('ruční částky zdrojů financování', $this->c->get(ChartAccountUsage::class)->usages($this->supplier, $this->accounts['518'], '518'));
        try {
            $this->pdo->prepare('DELETE FROM chart_of_accounts WHERE id = ?')->execute([$this->accounts['518']]);
            self::fail('Účet s ruční částkou nejde smazat.');
        } catch (\PDOException $e) {
            self::assertSame(1451, $e->errorInfo[1]);
        }
        // Zrušená ruční částka zůstává v historii zdroje a účet dál drží.
        $exception = $this->pdo->query("SELECT id, row_version FROM nonprofit_funding_work_exceptions WHERE supplier_id = {$this->supplier}")->fetch(\PDO::FETCH_ASSOC);
        $this->remove(['id' => (int) $exception['id'], 'row_version' => (int) $exception['row_version']]);
        self::assertContains('ruční částky zdrojů financování', $this->c->get(ChartAccountUsage::class)->usages($this->supplier, $this->accounts['518'], '518'));
    }

    /** Přehled, dávka i detail čtou z jednoho snímku; uložení po potvrzení náklady nepočítá. */
    public function testReadsUseOneSnapshot(): void
    {
        [, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $log = new \ArrayObject();
        $this->withSnapshotLog($log, function () use ($source, $line): void {
            $this->work->overview($this->supplier, $this->periods[2026]);
            $this->work->sourceTotals($this->supplier, $this->periods[2026], [$source]);
            $this->detail($source);
            $this->work->costLinks($this->supplier, $this->periods[2026], $source, 10);
            $this->work->costCandidates($this->supplier, $this->periods[2026], $source, '', 1);
            $this->work->costLineAllocations($this->supplier, $this->periods[2026], $line);
        });
        self::assertSame(array_fill(0, 6, 'START TRANSACTION READ ONLY'), array_values(array_filter($log->getArrayCopy(), static fn(string $sql): bool => str_starts_with($sql, 'START'))));
        self::assertNotContains('mimo snímek', $log->getArrayCopy());
    }

    /** A32: chyba databáze při dohledání oprav projde ven a neschová se za nečitelný doklad. */
    public function testDatabaseErrorIsNotReportedAsUnreadableDocument(): void
    {
        [$entry] = $this->post([['518', 100, ['A']]]);
        $this->reverse($entry, '2026-07-01');
        $source = $this->grant();
        $claims = $this->claims();
        self::assertSame(0, $claims->totals([$source])[$source]['claimed_cents']);
        $breaks = static fn(): bool => array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10), static fn(array $frame): bool => ($frame['class'] ?? '') === FundingDimensionClaims::class && $frame['function'] === 'reversals');
        $this->withBrokenQueries($breaks, function () use ($claims, $source): void {
            try {
                $claims->totals([$source]);
                self::fail('Chyba databáze se nesmí ztratit.');
            } catch (\PDOException $e) {
                self::assertSame('Synthetic database error', $e->getMessage());
            }
        });
    }

    /** První odpověď přehledu náklady z dimenzí nemá a nevydává je za nulu; dávka je doplní, ostatní zdroje má celé hned. */
    public function testOverviewLeavesDimensionCostsPending(): void
    {
        [, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $plain = $this->plain();
        $this->allocate($plain, $this->post([['501', 30, []]])[1][0], 30);
        $period = $this->periods[2026];
        $overview = $this->work->overview($this->supplier, $period);
        $rows = array_column($overview['sources'], null, 'id');
        self::assertSame([true, false], [$rows[$source]['costs_pending'], $rows[$plain]['costs_pending']]);
        self::assertSame(array_fill(0, 5, null), array_map(static fn(string $field): mixed => $rows[$source]['totals'][$field], ['allocated_cents', 'documented_cents', 'remaining_cents', 'allocation_count', 'dimension']));
        self::assertSame(3000, $rows[$plain]['totals']['allocated_cents']);
        $batch = $this->work->sourceTotals($this->supplier, $period, [$source, $plain, $source]);
        self::assertSame($period, $batch['period_id']);
        $totals = array_column($batch['sources'], null, 'id');
        self::assertSame([10000, $rows[$source]['row_version']], [$totals[$source]['totals']['dimension']['claimed_cents'], $totals[$source]['row_version']]);
        self::assertSame($rows[$plain]['totals'], $totals[$plain]['totals']);

        $this->expectError(fn() => $this->work->sourceTotals($this->supplier, $period, []), 'funding_work_invalid');
        $this->expectError(fn() => $this->work->sourceTotals($this->supplier, $period, range(1, FundingWorkService::TOTALS_BATCH + 1)), 'funding_work_invalid');
        $this->expectError(fn() => $this->work->sourceTotals($this->supplier, $period, [$source, $source + 100000]), 'funding_work_not_found');
        $this->expectError(fn() => $this->work->sourceTotals($this->supplier, $this->periods[2027], [$source]), 'funding_work_not_found');
        // Nastavení jde otevřít a uložit i bez spočítaných nákladů: výpočet tu spadne vždy.
        $breaks = static fn(string $sql): bool => str_contains($sql, 'journal_entry_line_dimension_splits');
        $this->withBrokenQueries($breaks, function () use ($period, $source): void {
            self::assertTrue($this->work->detail($this->supplier, $period, $source, costs: false)['costs_pending']);
            $saved = $this->work->update($this->supplier, $period, $source, $this->input(['conditions' => $this->conditions(['B'])]), 1, 'Synthetic', $this->actor);
            self::assertSame([true, null, 2], [$saved['costs_pending'], $saved['totals']['dimension'], $saved['source']['row_version']]);
            self::assertTrue($this->work->create($this->supplier, $period, $this->input(['conditions' => $this->conditions(['A'])]), $this->actor)['costs_pending']);
            try {
                $this->work->sourceTotals($this->supplier, $period, [$source]);
                self::fail('Výpočet nákladů měl spadnout.');
            } catch (\PDOException) {
            }
        });
        self::assertFalse($this->detail($source)['costs_pending']);
        $this->work->cancel($this->supplier, $period, $source, 2, 'Synthetic', $this->actor);
        self::assertFalse(array_column($this->work->overview($this->supplier, $period)['sources'], 'costs_pending', 'id')[$source]);
    }

    /**
     * A28 (R17): počet dotazů nezávisí na počtu zdrojů. Smí růst jen s počtem dávek dohledávaných dokladů (po 500 dokladech),
     * tady jedna; typy dimenzí se čtou jedním dotazem. 2 zdroje a 50 zdrojů s 50 různými podmínkami tak dají stejné číslo.
     */
    public function testNumberOfQueriesDoesNotDependOnNumberOfSources(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $this->value('akce', 'Q' . $i, $i % 5 === 0 ? 'A' : null);
            $invoice = $this->invoice();
            $this->post([['518', 100, ['Q' . $i, 'S' => 0.5, 'T' => 0.5]]], '2026-06-01', ['purchase_invoice', $invoice]);
            if ($i < 3) $this->post([['518', -10]], '2026-06-02', ['purchase_invoice', $this->invoice($invoice)]);
        }
        $count = function (callable $read): int {
            $before = (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1];
            $read();
            return (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(\PDO::FETCH_NUM)[1] - $before;
        };
        $first = $this->grant(['Q0'], ['S']);
        // Druhý zdroj má doklad bez opravy, aby se i na začátku ověřovaly doklady rychlé cesty.
        $this->grant(['Q49'], ['T']);
        $reads = [
            'přehled' => fn() => $this->work->overview($this->supplier, $this->periods[2026]),
            'dávka' => fn() => $this->work->sourceTotals($this->supplier, $this->periods[2026], [$first]),
            'detail' => fn() => $this->detail($first),
            'seznam pro J6' => fn() => iterator_to_array($this->claims()->claims([$first]), false),
        ];
        foreach ($reads as $read) $read();
        $two = array_map($count, $reads);
        for ($i = 1; $i < 49; ++$i) $this->grant(['Q' . $i], [['S'], ['T'], []][$i % 3]);
        $many = array_map($count, $reads);
        self::assertSame($two, $many);
    }
}
