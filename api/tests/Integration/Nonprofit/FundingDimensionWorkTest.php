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
use MyInvoice\Service\Accounting\Funding\CostCorrections;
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
        // Dobropis bez dimenze: předvaha ho nevidí, ořez na čistou částku ano.
        $second = $this->invoice();
        $this->post([['549', 100, ['A']]], '2026-06-01', ['purchase_invoice', $second]);
        $this->post([['549', -30]], '2026-07-01', ['purchase_invoice', $this->invoice($second)]);
        self::assertSame(3000, $report() - $this->outcome($source)['action_cents']);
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
        $page = fn(int $number): array => $this->work->costCandidates($this->supplier, $this->periods[2026], $plain, '', $number);
        [$first, $second] = [$page(1), $page(2)];
        self::assertSame([50, true, 5, false], [count($first['rows']), $first['more'], count($second['rows']), $second['more']]);
        self::assertEqualsCanonicalizing($free, array_column([...$first['rows'], ...$second['rows']], 'id'));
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
        $update = fn(array $decisions): array => $this->work->update($this->supplier, $this->periods[2026], $source, $input, $version(), 'Synthetic switch', $this->actor, $decisions);
        $undecided = $preview([]);
        self::assertSame([[$first, 'matches'], [$second, 'matches'], [$partial, 'exception'], [$reversed, 'undecided'], [$credited, 'undecided']],
            array_map(static fn(array $row): array => [array_search($row['allocation_id'], array_map(static fn(array $l): int => $l['id'], $links), true), $row['outcome']], $undecided['links']));
        $this->expectError(fn() => $update([]), 'funding_work_review_links', ['allocation_ids' => [$links[$reversed]['id'], $links[$credited]['id']]]);
        self::assertCount(5, $this->detail($source)['allocations'], 'Náhled ani odmítnuté uložení nic nezmění.');
        $this->expectError(fn() => $update([$links[$reversed]['id'] => 'keep', $links[$credited]['id'] => 'keep']), 'funding_work_review_links');
        $decisions = [$links[$reversed]['id'] => 'remove', $links[$credited]['id'] => 'keep'];
        $expected = $preview($decisions);
        $saved = $update($decisions);
        self::assertTrue($saved['costs_pending']);
        self::assertSame($expected['after'], $this->detail($source)['totals']);
        self::assertSame(38000, $this->outcome($source)['claimed_cents']);
        self::assertSame([[], [20000, 8000]], [$saved['allocations'], array_values(array_filter(array_map(static fn(array $g): ?int => $g['exception']['amount_cents'] ?? null, $this->detail($source)['groups'])))]);
        self::assertSame(['exception_created', 'exception_created', ...array_fill(0, 5, 'allocation_removed'), 'source_updated'], array_slice(array_column($saved['history'], 'action'), 0, 8));

        // R28: vypnutí podmínek i zrušení zdroje čeká na zrušení ručních částek; úprava bez polí dimenzí podmínky nechá.
        $off = ['conditions' => ['action' => [], 'funded' => []]];
        $this->expectError(fn() => $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($off), $version(), '', $this->actor), 'funding_work_source_has_exceptions', ['exception_count' => 2]);
        $this->expectError(fn() => $this->work->cancel($this->supplier, $this->periods[2026], $source, $version(), 'x', $this->actor), 'funding_work_source_has_exceptions');
        $this->work->update($this->supplier, $this->periods[2026], $source, $this->input(['title' => 'Synthetic rename', 'budget_cents' => 100]), $version(), '', $this->actor);
        self::assertSame([38000, 37900, 0], [$this->outcome($source)['claimed_cents'], $this->outcome($source)['exceeded_cents'], $this->detail($source)['totals']['remaining_cents']]);
        foreach ($this->detail($source)['groups'] as $group) if ($group['exception'] !== null) $this->remove($group['exception']);
        $detail = $this->work->update($this->supplier, $this->periods[2026], $source, $this->input($off), $version(), '', $this->actor);
        self::assertArrayNotHasKey('dimension', $detail['totals']);
        self::assertSame([0, []], [$detail['totals']['allocated_cents'], $detail['groups']]);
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
        $this->grant();
        $this->pdo->prepare("INSERT INTO sample_data_entries(supplier_id, entity_type, entity_id) VALUES (?, 'dimension_value', ?)")->execute([$this->supplier, $this->values['A']]);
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

    /** A25: zápis jen s právem a z přihlášené relace, cizí firma nic neuvidí, uzavřené období drží data. */
    public function testPermissionsForeignCompanyAndClosedPeriod(): void
    {
        [, [$line]] = $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $body = ['line_id' => $line, 'amount_cents' => 5000, 'reason' => 'Synthetic'];
        $count = fn(): int => (int) $this->pdo->query("SELECT COUNT(*) FROM nonprofit_funding_work_exceptions WHERE supplier_id = {$this->supplier}")->fetchColumn();
        $action = $this->c->get(FundingWorkAction::class);
        $call = function (string $method, array $body, array $permissions, string $auth = 'session', ?int $supplier = null, array $args = []) use ($action, $source): int {
            $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/accounting/periods/1/funding-work')->withParsedBody($body)->withQueryParams($body)
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier ?? $this->supplier)->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'staff'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)->withAttribute('auth.effective_role', new EffectiveRole(91, 'Synthetic role', 'staff', true, $permissions));
            return $action->$method($request, (new ResponseFactory())->createResponse(), $args + ['id' => (string) $this->periods[2026], 'sid' => (string) $source, 'xid' => '1'])->getStatusCode();
        };
        $foreign = $this->createIsolatedSupplier($this->pdo, $this->supplier);
        foreach (['saveException', 'saveSettlement', 'removeException', 'preview'] as $method) {
            self::assertSame(403, $call($method, $body, ['accounting' => 1]), $method);
            self::assertSame(403, $call($method, $body, ['accounting' => 2], 'bearer'), $method);
        }
        self::assertSame(404, $call('saveException', $body, ['accounting' => 2], 'session', $foreign));
        self::assertSame(404, $call('saveSettlement', ['document_key' => 'entry:1', 'account_id' => 1, 'amount_cents' => 5000, 'later_cents' => -100, 'reason' => 'Synthetic', 'expected_version' => null], ['accounting' => 2], 'session', $foreign));
        self::assertSame(404, $call('removeException', ['expected_version' => 1, 'reason' => 'Synthetic'], ['accounting' => 2], 'session', $foreign));
        self::assertSame(404, $call('preview', ['source_id' => $source, 'expected_version' => 1] + $this->input(), ['accounting' => 2], 'session', $foreign));
        self::assertSame(403, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 0]));
        self::assertSame(200, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 1]));
        self::assertSame(404, $call('sourceTotals', ['sources' => (string) $source], ['accounting' => 1], 'session', $foreign));
        foreach (['', 'x', '1,', '-1', '0', "1\n", ['1']] as $sources) self::assertSame(422, $call('sourceTotals', ['sources' => $sources], ['accounting' => 1]));
        self::assertSame(422, $call('saveException', ['amount_cents' => -1] + $body, ['accounting' => 2]));
        self::assertSame(422, $call('saveException', ['document_key' => 'x', 'account_id' => 1, 'amount_cents' => 1], ['accounting' => 2]));
        self::assertSame(404, $call('saveException', ['document_key' => 'entry:999999999', 'account_id' => 1, 'amount_cents' => 1], ['accounting' => 2]));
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
        foreach ([['POST', 'sources/preview'], ['PUT', 'sources/1/exceptions'], ['PUT', 'sources/1/settlements'], ['POST', 'exceptions/1/remove']] as [$method, $path]) {
            $rule = $map->match($method, '/api/accounting/periods/1/funding-work/' . $path);
            self::assertSame(['accounting', 2], [$rule?->key, $rule?->minimum->value], $path);
        }
    }

    /** A26 (R29): rychlá cesta proudem dá totéž co plná cesta přes CostCorrections, na náhodně skládaných datech. */
    #[TestWith([1, true])]
    #[TestWith([2, true])]
    #[TestWith([3, false])]
    #[TestWith([4, false])]
    #[TestWith([5, false])]
    public function testFastPathMatchesFullPathOnRandomData(int $seed, bool $overlap): void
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
        $plain = $this->plain();
        $costs = $moves = [];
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
                $moves[$kind === 14 ? 'internal_document:' . $this->internal($move) : 'purchase_invoice:' . $invoice] = true;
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
        foreach (array_slice($costs, 0, 6) as $line) $this->allocate($plain, $line, 0.01);
        $sources = [];
        // Překrývající se zdroje posílají skoro každý doklad plnou cestou, bez překryvu většinu sečte databáze.
        $conditions = $overlap ? [[['A'], []], [['A'], ['A1']], [['B'], ['T']], [['A', 'S'], []], [['A', 'B'], []]] : [[['A'], ['S']], [['A'], ['T']], [['B'], ['S']], [['B'], ['T']]];
        foreach ($conditions as $i => [$action, $funded]) {
            $sources[] = $this->grant($action, $funded, ['valid_from' => $i === 2 ? '2026-04-10' : '2026-01-01', 'valid_to' => $i === 3 ? '2026-08-20' : '2026-12-31', 'action_account_prefixes' => $i === 1 ? ['518'] : [], 'account_prefixes' => match ($i) { 0 => ['50', '518'], 3 => ['501', '549'], default => [] }]);
        }
        foreach (array_slice($costs, 6, 4) as $line) {
            $q = $this->pdo->prepare('SELECT ROUND(amount * 40) FROM journal_entry_lines WHERE id = ?');
            $q->execute([$line]);
            try {
                $this->exception($sources[0], $line, (int) $q->fetchColumn() / 100);
            } catch (\MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException) {
            }
        }
        $fast = $this->claims();
        $full = $this->claims();
        $entries = $this->pdo->query("SELECT id FROM journal_entries WHERE supplier_id = {$this->supplier}")->fetchAll(\PDO::FETCH_COLUMN);
        (new \ReflectionProperty(FundingDimensionClaims::class, 'affected'))->setValue($full, array_fill_keys(array_map('intval', $entries), true));
        // Hledání zápisů nesmí žádný vynechat: náklad by chyběl bez hlášení. Středisko jen textem a rozpad s nulovým dílem jsou v datech.
        $filters = (new \ReflectionProperty(FundingDimensionClaims::class, 'filters'))->getValue($fast);
        [$reached, $stream] = array_map(static fn(string $name): \ReflectionMethod => new \ReflectionMethod(FundingDimensionClaims::class, $name), ['reached', 'stream']);
        foreach ([...array_map(static fn(int $key): array => [$key], array_keys($filters)), array_keys($filters)] as $some) {
            $expected = array_keys(iterator_to_array($stream->invoke($fast, null, $some)));
            $actual = array_keys($reached->invoke($fast, $some));
            sort($actual);
            self::assertSame($expected, $actual);
            self::assertNotSame([], $actual);
            if (count($some) === 1) foreach ([$textual, $zero] as $entry) $hits[$entry] = ($hits[$entry] ?? 0) + (int) in_array($entry, $actual, true);
        }
        // Textové středisko trefí i filtr se střediskem, rozpad filtr obou svých hodnot.
        self::assertGreaterThanOrEqual(2, min($hits));
        // Dávka dá totéž co všechny zdroje najednou, ať jsou překrývající se zdroje v téže dávce, nebo v různých.
        $expected = $full->totals($sources, $fullIndex);
        self::assertGreaterThan(0, $expected[$sources[0]]['claimed_cents']);
        foreach ([1, 2, 3, count($sources)] as $size) foreach (array_chunk($sources, $size) as $batch) foreach ([$fast, $full] as $claims) {
            self::assertEquals(array_intersect_key($expected, array_flip($batch)), $claims->totals($batch, $index));
            foreach ($batch as $source) self::assertCount(count($fullIndex[$source]), $index[$source]);
        }
        $rows = static function (iterable $claims): array {
            $out = [];
            foreach ($claims as $claim) $out[$claim['source_id'] . '|' . $claim['key']] = $claim;
            ksort($out);
            return $out;
        };
        $claims = $rows($fast->claims($sources));
        self::assertEquals($rows($full->claims($sources)), $claims);
        foreach ($sources as $source) $this->outcome($source);

        // Rozdělení na řádky: součet nároku na haléř a nikdy víc, než řádek nese.
        $used = [];
        foreach ($claims as $claim) {
            foreach ($claim['lines'] as $line) $used[$line['line_id']] = ['cents' => ($used[$line['line_id']]['cents'] ?? 0) + $line['closing_assigned_cents'], 'max' => max(0, $line['signed_cents'])];
            if (!isset($claim['reasons']['overclaimed']) && $claim['closing_claimed_cents'] > 0) self::assertEqualsWithDelta($claim['closing_claimed_cents'], array_sum(array_column($claim['lines'], 'closing_assigned_cents')), 3, $claim['key']);
            self::assertLessThanOrEqual(max(0, $claim['net_cents']), $claim['closing_claimed_cents']);
            // Náklady akce jsou pod hrazeným jen u záporného dílu a u dokladu, který náklad přesouvá uvnitř akce (mimo fakturu každý záporný řádek).
            $moved = isset($moves[$claim['document_key']]) || !str_starts_with($claim['document_key'], 'purchase_invoice:');
            if ($claim['closing_action_cents'] >= 0 && !$moved) self::assertGreaterThanOrEqual($claim['closing_claimed_cents'], $claim['closing_action_cents']);
        }
        foreach ($used as $line => $sum) self::assertLessThanOrEqual($sum['max'], $sum['cents'], (string) $line);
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
        self::assertSame([['line_id' => $income, 'signed_cents' => 10000, 'date' => '2026-06-01', 'state' => 'ok', 'reason' => null, 'later' => false]], $list['sources'][$grant]['incomes']);
        $claims = array_column(iterator_to_array($list['claims'], false), null, 'source_id');
        self::assertSame(["purchase_invoice:$invoice", 10000, 'dimension', [[$line, 10000]]], [$claims[$grant]['document_key'], $claims[$grant]['closing_claimed_cents'], $claims[$grant]['origin'],
            array_map(static fn(array $l): array => [$l['line_id'], $l['closing_assigned_cents']], $claims[$grant]['lines'])]);
        self::assertSame([4000, 'link', [[$other, 4000]]], [$claims[$plain]['claimed_cents'], $claims[$plain]['origin'], array_map(static fn(array $l): array => [$l['line_id'], $l['assigned_cents']], $claims[$plain]['lines'])]);
        $missing = array_diff(['key', 'document_key', 'account_id', 'net_cents', 'claimed_cents', 'closing_claimed_cents', 'origin', 'reasons', 'lines', 'later_cents', 'later_lines'], array_keys($claims[$plain]), array_keys($claims[$grant]));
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
        $this->settle($grant, $this->group($grant), 70);
        self::assertNotSame($later[$grant], $settled = $print()[$grant]);
        // Přeúčtování na jiné řádky nemění částky, ale řádky nároku ano.
        $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id = $line")->fetchColumn();
        $totals = $this->detail($grant)['totals'];
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE entry_id = ?')->execute([$entry]);
        $this->lines($entry, [['518', 100, ['A']]]);
        self::assertSame($totals, $this->detail($grant)['totals']);
        self::assertNotSame($settled, $print()[$grant]);
    }

    /** A21: soupiska i vstup balíčku zdroje z dimenzí mají součet „hrazeno ze zdroje“, i po výjimce, dobropisu a vypořádání. */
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

        // Pozdější oprava: před vypořádáním beze změny, po něm nižší.
        $this->post([['501', -50, ['A']]], '2027-02-01', ['purchase_invoice', $this->invoice($invoice)]);
        self::assertStringContainsString('výsledek není konečný', $check(770.0, 0.0)['funding']['status']);
        $this->settle($source, $this->group($source, '501'), 0);
        $check(720.0, 0.0);
    }

    /** A21, R29: v soupisce, balíčku i seznamu pro J6 je doklad jednou, i po odpojení zápisu, dobropisu na jiném účtu, zrušené alokaci a vypořádání. */
    public function testDocumentListKeepsWholeDocuments(): void
    {
        $source = $this->grant();
        $selection = ['basis' => FundingDocumentPackageSource::WORK, 'period_id' => $this->periods[2026], 'source_id' => $source];
        $period = ['id' => $this->periods[2026], 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'];
        $check = function (array $expected, int $outside = 0) use ($source, $selection, $period): array {
            foreach ([$this->c->get(FundingDocumentListService::class)->work($this->supplier, $this->periods[2026], $source), $this->c->get(FundingDocumentPackageSource::class)->documentList($this->supplier, $selection, null, 100)] as $list) {
                self::assertEqualsCanonicalizing($expected, array_map(static fn(array $d): float => (float) $d['amount'], $list['documents']));
                self::assertCount($outside, array_filter($list['documents'], static fn(array $d): bool => in_array('Doklad má storno nebo opravu, která není mezi vazbami zdroje', $d['checks'], true)));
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
        // Zrušení v dalším období částku nemění, soupiska na něj ale upozorní.
        $list = $check([900.0, 400.0, 0.0, 70.0], 1);
        // Pozdější oprava se v soupisce objeví, až ji vypořádání do částky promítne.
        $before = count($list['documents']);
        $this->post([['502', -30, ['A']]], '2027-02-01', ['purchase_invoice', $later = $this->invoice($invoice)]);
        self::assertCount($before, $check([900.0, 400.0, 0.0, 70.0], 1)['documents']);
        foreach ($this->detail($source)['groups'] as $group) if (isset($group['reasons']['later_correction'])) $this->settle($source, $group, ($group['closing_claimed_cents'] + $group['later_cents']) / 100);
        $list = $check([870.0, 400.0, 0.0, 70.0, 0.0], 1);
        $note = array_values(array_filter($list['documents'], static fn(array $d): bool => $d['doc_kind'] === 'purchase_invoice' && (int) $d['doc_id'] === $later))[0];
        self::assertContains('Oprava z dalšího období, částku faktury snižuje její vypořádání', $note['checks']);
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
            $before = $count();
            $this->work->update($this->supplier, $this->periods[2026], $source, $this->input(['conditions' => $this->conditions([$value])]), 1, 'Synthetic', $this->actor);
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
        $this->post([['518', 100, ['A']]]);
        $source = $this->grant();
        $log = new \ArrayObject();
        $this->withSnapshotLog($log, function () use ($source): void {
            $this->work->overview($this->supplier, $this->periods[2026]);
            $this->work->sourceTotals($this->supplier, $this->periods[2026], [$source]);
            $this->detail($source);
            $this->work->costLinks($this->supplier, $this->periods[2026], $source, 10);
        });
        self::assertSame(array_fill(0, 4, 'START TRANSACTION READ ONLY'), array_values(array_filter($log->getArrayCopy(), static fn(string $sql): bool => str_starts_with($sql, 'START'))));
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
        $breaks = static fn(): bool => array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10), static fn(array $frame): bool => ($frame['class'] ?? '') === CostCorrections::class);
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
