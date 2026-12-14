<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\DraftJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationHeader;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewIdentity;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ReceiptCandidates;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Čtení pracovní plochy J6 (#402 bod 5). Kontext stránky podkladů: doklad, popis a protistrana zápisu, název
 * druhu činnosti a rozhodnutí konceptu k řádkům stránky; řádky zůstávají shodné se snímkem a veřejná stránka
 * zmrazeného podkladu se nemění. Souhrn ročního testu činností v náhledu z projekce kalkulátoru.
 * Syntetický spolek, rok 2026.
 */
final class J6WorkspaceReadHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private \Slim\App $app;
    private int $supplier;
    private int $period;
    private int $actor;
    private array $catalog;
    private int $kind;
    private array $accounts;
    private array $previewTokens = [];
    /** Dočasný adresář mezipaměti historie nabídky přijetí (J6HistoryProjectionCache), ne skutečné úložiště. */
    private string $historyDirectory;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->historyDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'j6-history-' . bin2hex(random_bytes(6));
        $this->container->set(\MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache::class,
            new \MyInvoice\Service\Tax\Nonprofit\J6HistoryProjectionCache($this->historyDirectory));
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        [$this->supplier, $this->period, $this->catalog, $this->kind, $this->accounts] = $this->company('SPORT', 'Syntetický druh sport');
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($this->container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        foreach ($this->previewTokens as $token) {
            $cache = $this->container->get(J6PreviewCache::class);
            $cache->removeOwnedDirectory($cache->previewPath($token, true));
        }
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if (isset($this->historyDirectory)) {
            foreach (glob($this->historyDirectory . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
            foreach (glob($this->historyDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $directory) @rmdir($directory);
            @rmdir($this->historyDirectory);
        }
    }

    public function testDraftSourcePageCarriesEntryKindAndDecisionContextBesideUnchangedRows(): void
    {
        $transaction = $this->bankTransaction('Syntetický dárce s.r.o.');
        $gift = $this->entry('2026-03-02', [['602', 'credit', true], ['221', 'debit', false]], 'bank', $transaction, 'SYN-BANK-1', 'Syntetický příjem');
        $cost = $this->entry('2026-03-03', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-ID-2', 'Syntetický náklad');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [$status, $before] = $this->http('GET', $path . '/source');
        self::assertSame(200, $status, json_encode($before));
        $byEntry = array_column($before['rows'], null, 'entry_id');
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'],
            'upserts' => [['source_id' => $byEntry[$gift]['id'], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]], 'deletes' => []]);
        self::assertSame(200, $status, json_encode($patched));

        [$status, $page] = $this->http('GET', $path . '/source');
        self::assertSame(200, $status, json_encode($page));
        self::assertSame($this->chunkRows($draft['source_manifest_id']), $page['rows'], 'Řádky stránky jsou beze změny řádky uloženého snímku.');
        self::assertSame(['Syntetický dárce s.r.o.', 'bank', $transaction], [$page['entries'][$gift]['partner'],
            $page['entries'][$gift]['source_type'], $page['entries'][$gift]['source_id']]);
        self::assertSame(['SYN-ID-2', 'Syntetický náklad', null], [$page['entries'][$cost]['document_no'],
            $page['entries'][$cost]['description'], $page['entries'][$cost]['partner']]);
        self::assertSame(['code' => 'SPORT', 'name' => 'Syntetický druh sport'], $page['activity_kinds'][$this->kind]);
        self::assertSame([$byEntry[$gift]['id']], array_keys($page['decisions']));
        self::assertSame('review', $page['decisions'][$byEntry[$gift]['id']]['title']);
    }

    public function testFrozenSourceCarriesContextAndThePublicPageStaysUnchanged(): void
    {
        $cost = $this->entry('2026-04-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-ID-3', 'Syntetický náklad zmrazený');
        $assessment = $this->confirmed();
        [$status, $public] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/source');
        self::assertSame(200, $status, json_encode($public));
        self::assertSame(['rows', 'findings', 'after'], array_keys($public), 'Veřejná stránka podkladu nese jen řádky, zjištění a kurzor.');
        $path = $this->base() . '/assessments/' . $assessment . '/source';
        [$status, $page] = $this->http('GET', $path);
        self::assertSame(200, $status, json_encode($page));
        self::assertSame($public['rows'], $page['rows']);
        self::assertSame($public['findings'], $page['findings']);
        self::assertArrayNotHasKey('decisions', $page);
        self::assertSame('SYN-ID-3', $page['entries'][$cost]['document_no']);
        self::assertSame('Syntetický druh sport', $page['activity_kinds'][$this->kind]['name']);

        [$status] = $this->http('GET', $path, auth: 'bearer', permissions: ['accounting' => 1]);
        self::assertSame(403, $status, 'Podklad s kontextem je jen pro přihlášenou relaci.');
        [$status] = $this->http('GET', $path, permissions: []);
        self::assertSame(403, $status);
        $other = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        [$status] = $this->http('GET', '/periods/' . $other . '/nonprofit-tax/assessments/' . $assessment . '/source');
        self::assertSame(404, $status, 'Posouzení patří jinému období.');

        // Token odmítne už middleware veřejného API, ne až akce; právo je čtení účetnictví.
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting' . $path)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write']);
        $response = (new ApiScopeMiddleware(new ResponseFactory()))->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { throw new \LogicException('Middleware pustil token k podkladu.'); }
        });
        self::assertSame([403, 'token_endpoint_forbidden'], [$response->getStatusCode(),
            json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code']]);
        $permission = (new RoutePermissionMap())->match('GET', '/api/accounting' . $path);
        self::assertSame(['accounting', AccessLevel::READ], [$permission?->key, $permission?->minimum]);

        // Posouzení jiné firmy: období vlastní firmy, id cizího posouzení.
        [$foreign, $foreignPeriod] = $this->company('CIZI', 'Cizí druh');
        $original = $this->supplier;
        $this->supplier = $foreign;
        [$status, $body] = $this->http('GET', '/periods/' . $foreignPeriod . '/nonprofit-tax/assessments/' . $assessment . '/source');
        $this->supplier = $original;
        self::assertSame(404, $status, 'Posouzení jiné firmy se nevydá.');
        self::assertArrayNotHasKey('rows', $body);
    }

    public function testContextNeverReadsAnotherCompany(): void
    {
        [$foreign, , , $foreignKind] = $this->company('CIZI', 'Cizí druh');
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at)
            SELECT ?, id, '2026-05-01', 'CIZI-1', 'manual', 'Cizí zápis', NOW() FROM accounting_periods WHERE supplier_id=? LIMIT 1")->execute([$foreign, $foreign]);
        $foreignEntry = (int) $this->pdo->lastInsertId();
        $original = $this->supplier;
        $this->supplier = $foreign;
        $foreignDraft = $this->open('/periods/' . $this->firstPeriod($foreign) . '/nonprofit-tax')['draft'];
        $this->supplier = $original;
        $this->pdo->prepare('INSERT INTO nonprofit_tax_draft_decisions(supplier_id,draft_id,source_id,payload_json,record_hash) VALUES(?,?,?,?,?)')
            ->execute([$foreign, $foreignDraft['id'], 'line:1', '{"title":"review"}', str_repeat('a', 64)]);

        $context = $this->container->get(J6SourcePageContext::class)->forRows($this->supplier,
            [['id' => 'line:1', 'entry_id' => $foreignEntry, 'activity_kind_id' => $foreignKind]], $foreignDraft['id']);
        self::assertSame(['entries' => [], 'activity_kinds' => [], 'decisions' => []], $context);
    }

    public function testEntryRemovedSinceTheSnapshotIsLeftOutOfTheContext(): void
    {
        $context = $this->container->get(J6SourcePageContext::class)->forRows($this->supplier,
            [['id' => 'line:1', 'entry_id' => PHP_INT_MAX, 'activity_kind_id' => null]]);
        self::assertSame(['entries' => [], 'activity_kinds' => []], $context);
    }

    public function testContextQueryCountDoesNotGrowWithThePage(): void
    {
        $entries = [];
        for ($i = 0; $i < 100; ++$i) $entries[] = $this->entry('2026-06-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-' . $i, 'Syntetický řádek');
        $rows = array_map(fn (int $entry): array => ['id' => 'line:' . $entry, 'entry_id' => $entry, 'activity_kind_id' => $this->kind], $entries);
        $draft = $this->open()['draft'];
        $context = $this->container->get(J6SourcePageContext::class);
        $one = $this->selects(fn () => $context->forRows($this->supplier, [$rows[0]], $draft['id']));
        $hundred = $this->selects(fn () => $context->forRows($this->supplier, $rows, $draft['id']));
        self::assertSame($one, $hundred, 'Kontext stránky čte data dávkou, ne po řádcích.');
        self::assertLessThanOrEqual(4, $hundred);
        $this->expectException(\InvalidArgumentException::class);
        $context->forRows($this->supplier, [...$rows, $rows[0]], $draft['id']);
    }

    /**
     * Tábor se dvěma cenovými kohortami (členové, veřejnost): náhled ukáže skupiny ročního testu činností tak,
     * jak je vyhodnotil kalkulátor; plocha nic nedopočítává.
     */
    public function testPreviewActivitySummaryEqualsTheCalculatorGroups(): void
    {
        $this->pdo->prepare("UPDATE chart_of_accounts SET tax_deductibility='deductible' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->accounts['501']]);
        $lines = [];
        foreach ([['602', 'credit', 'member', 30000], ['501', 'debit', 'member', 40000], ['602', 'credit', 'public', 50000], ['501', 'debit', 'public', 20000]] as [$account, $side, $cohort, $cents]) {
            $entry = $this->entry('2026-07-10', [[$account, $side, true], ['221', $side === 'debit' ? 'credit' : 'debit', false]], 'manual', null,
                'SYN-TABOR-' . $cohort, 'Syntetický tábor ' . $cohort, number_format($cents / 100, 2, '.', ''), 'subject');
            $lines[] = [$entry, $account === '602' ? 'nonbusiness' : 'nonbusiness_cost', $cohort, $cents];
        }
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetický tábor',
                'cohorts' => ['member' => 'Syntetický členský ceník', 'public' => 'Syntetický veřejný ceník']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => array_map(static fn (array $line): array => ['source_id' => $ids[$line[0]], 'payload' => ['title' => $line[1],
                'evidence' => 'Syntetický doklad tábora', 'cohort' => $line[2]] + ($line[1] === 'nonbusiness_cost'
                    ? ['legal_basis' => 'zdp_24_1', 'deductible_cents' => $line[3]] : [])], $lines)]);
        self::assertSame(200, $status, json_encode($patched));
        $draft = $patched['draft'];
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        $this->previewTokens[] = $preview['preview_token'];
        [$status, $page] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/activity');
        self::assertSame(200, $status, json_encode($page));
        self::assertNull($page['next_page']);

        $context = new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $drafts = $this->container->get(NonprofitTaxDraftRepository::class);
        $sources = $this->container->get(J6CurrentProviderFactory::class);
        $legacy = new LegacyArrayJ6CalculationSink([], [], [], []);
        $this->container->get(J6AuthoritativeCalculator::class)->calculate($sources->create($this->supplier, $this->period, true,
            $sources->draftRules($drafts->find($this->supplier, $draft['id']), true)), new DraftJ6DecisionProvider($drafts, $context), $legacy);
        $expected = $legacy->result()['activities'];
        self::assertCount(2, $expected, 'Scénář má dvě skupiny: druh činnosti × kohorta.');
        $actual = array_map(static function (array $row): array { unset($row['group']); ksort($row); return $row; }, $page['rows']);
        $expected = array_map(static function (array $row): array { ksort($row); return $row; }, $expected);
        usort($actual, static fn (array $a, array $b): int => $a['cohort'] <=> $b['cohort']);
        usort($expected, static fn (array $a, array $b): int => $a['cohort'] <=> $b['cohort']);
        self::assertSame($expected, $actual);
        self::assertSame(['member', 'public'], array_column($actual, 'cohort'));
    }

    /** Filtr podkladů jde přes celý snímek po chunkech, ne jen přes načtenou stránku. */
    public function testSourceFilterWalksAllChunksAndKeepsTheCursorBoundToTheFilter(): void
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'TABOR', 'Syntetický tábor']);
        $camp = (int) $this->pdo->lastInsertId();
        $this->bulk(1300, fn (int $index): array => [$index % 2 === 0 ? '602' : '518', $index % 5 === 0 ? $camp : $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $summary] = $this->http('GET', $path . '/source-summary');
        self::assertGreaterThanOrEqual(3, $summary['chunk_count'], 'Scénář má podklad ve více chuncích.');
        $all = $this->walk($path . '/source', []);
        self::assertCount(1300, $all);
        // Filtr jednoho řádku najde chunk podle rozsahu jeho kurzorů (dva dotazy navíc proti stránce jednoho chunku),
        // bez průchodu ostatními chunky: stejně u řádku prvního i posledního chunku.
        $lookup = function (string $id) use ($path): int {
            return $this->selects(function () use ($id, $path): void {
                [$status, $page] = $this->http('GET', $path . '/source', query: ['source_id' => $id]);
                self::assertSame([200, [$id], null], [$status, array_column($page['rows'], 'id'), $page['after']]);
            });
        };
        $page = $this->selects(fn () => $this->http('GET', $path . '/source', query: ['limit' => '1']));
        self::assertSame([$page + 2, $page + 2], [$lookup($all[0]['id']), $lookup($all[array_key_last($all)]['id'])], 'Hledání řádku neprochází snímek.');

        $expected = array_values(array_filter($all, fn (array $row): bool => $row['activity_kind_id'] === $camp));
        self::assertCount(260, $expected, 'Každý pátý zápis je tábor.');
        self::assertSame(array_column($expected, 'id'), array_column($this->walk($path . '/source', ['activity_kind_id' => (string) $camp]), 'id'));
        $expected = array_values(array_filter($all, fn (array $row): bool => $row['kind'] === 'expense' && $row['activity_kind_id'] === $this->kind));
        self::assertCount(520, $expected, 'Liché zápisy jsou náklady, z nich 130 je tábor.');
        self::assertSame(array_column($expected, 'id'), array_column($this->walk($path . '/source',
            ['kind' => 'expense', 'activity_kind_id' => (string) $this->kind]), 'id'));
        $expected = array_values(array_filter($all, fn (array $row): bool => $row['account_id'] === $this->accounts['602']));
        self::assertCount(650, $expected, 'Sudé zápisy jsou výnosy 602.');
        self::assertSame(array_column($expected, 'id'), array_column($this->walk($path . '/source', ['account_id' => (string) $this->accounts['602']]), 'id'));

        $decided = [$all[3]['id'], $all[700]['id'], $all[1299]['id']];
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => array_map(static fn (string $id): array => ['source_id' => $id, 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']], $decided)]);
        self::assertSame(200, $status, json_encode($patched));
        // Koncept jiného uživatele téže firmy s rozhodnutím na jiném řádku stav tohoto konceptu nemění.
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role) VALUES (?, 'x', 'Syntetický uživatel', 'accountant')")
            ->execute(['j6-filter-' . $this->supplier . '@example.invalid']);
        $other = (int) $this->pdo->lastInsertId();
        $mainActor = $this->actor;
        $this->actor = $other;
        $foreignDraft = $this->open()['draft'];
        [$status] = $this->http('PATCH', $this->base() . '/drafts/' . $foreignDraft['id'] . '/decisions', ['expected_revision' => $foreignDraft['revision_no'],
            'deletes' => [], 'upserts' => [['source_id' => $all[5]['id'], 'payload' => ['title' => 'review', 'evidence' => 'Cizí koncept']]]]);
        self::assertSame(200, $status);
        $this->actor = $mainActor;
        self::assertSame($decided, array_column($this->walk($path . '/source', ['decided' => 'yes']), 'id'));
        $undecided = $this->walk($path . '/source', ['decided' => 'no']);
        self::assertCount(1297, $undecided);
        self::assertSame([], array_intersect($decided, array_column($undecided, 'id')));

        [$status, $first] = $this->http('GET', $path . '/source', query: ['activity_kind_id' => (string) $camp, 'limit' => '10']);
        self::assertSame(200, $status, json_encode($first));
        self::assertCount(10, $first['rows']);
        self::assertArrayHasKey('entries', $first);
        foreach ([['activity_kind_id' => (string) $this->kind], [], ['activity_kind_id' => (string) $camp, 'decided' => 'no']] as $other) {
            [$status, $stale] = $this->http('GET', $path . '/source', query: $other + ['limit' => '10', 'after' => $first['after']]);
            // Kurzor jiného filtru je chybný požadavek (400), zastaralá revize konceptu 409.
            self::assertSame(400, $status, 'Kurzor patří ke svému filtru: ' . json_encode($other));
            self::assertSame('invalid_input', $stale['error']['code']);
        }
        [, $unfiltered] = $this->http('GET', $path . '/source', query: ['limit' => '10']);
        [$status] = $this->http('GET', $path . '/source', query: ['limit' => '10', 'activity_kind_id' => (string) $camp, 'after' => $unfiltered['after']]);
        self::assertSame(400, $status, 'Kurzor bez filtru nejde použít s filtrem.');
        foreach ([['kind' => 'asset'], ['account_id' => '0'], ['account_id' => '-1'], ['account_id' => 'abc'], ['activity_kind_id' => '1.5'],
            ['decided' => 'maybe'], ['kind' => ['expense']]] as $invalid) {
            [$status, $body] = $this->http('GET', $path . '/source', query: $invalid);
            self::assertSame(400, $status, json_encode($invalid) . ' ' . json_encode($body));
        }
    }

    public function testFrozenSourceFilterHasNoDecisionState(): void
    {
        $cost = $this->entry('2026-04-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-ID-4', 'Syntetický náklad');
        $assessment = $this->confirmed();
        $path = $this->base() . '/assessments/' . $assessment . '/source';
        [$status, $page] = $this->http('GET', $path, query: ['kind' => 'expense']);
        self::assertSame(200, $status, json_encode($page));
        self::assertSame([$cost], array_column($page['rows'], 'entry_id'));
        self::assertSame('SYN-ID-4', $page['entries'][$cost]['document_no']);
        [$status, $page] = $this->http('GET', $path, query: ['kind' => 'revenue']);
        self::assertSame([200, [], null], [$status, $page['rows'], $page['after']]);
        [$status] = $this->http('GET', $path, query: ['decided' => 'yes']);
        self::assertSame(400, $status, 'Potvrzené posouzení nemá stav rozhodnutí ke filtrování.');
    }

    /**
     * Větev kalkulátoru s financováním (fond výnosů daru a vazba na náklad): souhrn činností v náhledu je výstup
     * `activities` z projekce resolveru fondů a otisky náhledu jsou stejné jako u výpočtu bez sinku činností.
     */
    public function testPreviewActivitySummaryWithFundingEqualsTheCalculatorGroups(): void
    {
        $this->pdo->prepare("UPDATE chart_of_accounts SET tax_deductibility='deductible' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->accounts['501']]);
        $revenue = $this->entry('2026-07-10', [['602', 'credit', true], ['221', 'debit', false]], 'manual', null, 'SYN-TABOR-V', 'Syntetický tábor výnos', '500.00');
        $cost = $this->entry('2026-07-11', [['501', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-TABOR-N', 'Syntetický tábor náklad', '300.00');
        $gift = $this->entry('2026-07-12', [['682', 'credit', true], ['221', 'debit', false]], 'manual', null, 'SYN-DAR', 'Syntetický dar', '200.00');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetický tábor',
                'cohorts' => ['member' => 'Syntetický členský ceník']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [], 'upserts' => [
            ['source_id' => $ids[$revenue], 'payload' => ['title' => 'nonbusiness', 'evidence' => 'Syntetický tábor', 'cohort' => 'member']],
            ['source_id' => $ids[$cost], 'payload' => ['title' => 'nonbusiness_cost', 'evidence' => 'Syntetický tábor', 'cohort' => 'member',
                'legal_basis' => 'zdp_24_1', 'deductible_cents' => 30000]],
            ['source_id' => $ids[$gift], 'payload' => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'cohort' => 'member', 'facts' => ['claim_exemption' => false,
                'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-pools', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['pool_kind' => 'revenue', 'anchor' => $ids[$gift], 'payload' => ['evidence' => 'Syntetický fond daru']]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-pools/revenue/' . $ids[$gift] . '/members', ['expected_revision' => $patched['draft']['revision_no'],
            'deletes' => [], 'upserts' => [$ids[$gift]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-links', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $ids[$gift], 'cost_id' => $ids[$cost], 'payload' => ['amount_cents' => 10000, 'evidence' => 'Syntetická vazba']]]]);
        self::assertSame(200, $status, json_encode($patched));
        $draft = $patched['draft'];
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        $this->previewTokens[] = $preview['preview_token'];
        self::assertGreaterThan(0, $preview['counts']['usage'], 'Scénář jde větví s financováním (použití fondu).');
        [$status, $page] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/activity');
        self::assertSame(200, $status, json_encode($page));

        $context = new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $drafts = $this->container->get(NonprofitTaxDraftRepository::class);
        $sources = $this->container->get(J6CurrentProviderFactory::class);
        $calculate = fn (J6CalculationSink $sink) => $this->container->get(J6AuthoritativeCalculator::class)->calculate($sources->create($this->supplier,
            $this->period, true, $sources->draftRules($drafts->find($this->supplier, $draft['id']), true)), new DraftJ6DecisionProvider($drafts, $context), $sink);
        $legacy = new LegacyArrayJ6CalculationSink([], [], [], []);
        $calculate($legacy);
        $expected = $legacy->result()['activities'];
        self::assertNotEmpty($expected);
        $actual = array_map(static function (array $row): array { unset($row['group']); ksort($row); return $row; }, $page['rows']);
        $expected = array_map(static function (array $row): array { ksort($row); return $row; }, $expected);
        self::assertSame($expected, $actual);

        // Tentýž výpočet do cache náhledu přes sink, který projekci činností nezná: otisky i počty se nemění.
        $spool = $this->container->get(J6PreviewCache::class)->createSink(new J6PreviewIdentity($this->actor, $this->supplier, $this->period,
            $draft['id'], $draft['revision_no'], $draft['source_input_hash']));
        $plain = new class($spool) implements J6CalculationSink {
            public function __construct(private J6CalculationSink $inner) {}
            public function begin(J6CalculationHeader $header): void { $this->inner->begin($header); }
            public function appendDecisionPage(array $rows): void { $this->inner->appendDecisionPage($rows); }
            public function appendResultPage(array $rows): void { $this->inner->appendResultPage($rows); }
            public function appendCoveragePage(array $rows): void { $this->inner->appendCoveragePage($rows); }
            public function appendFundingUsagePage(array $rows): void { $this->inner->appendFundingUsagePage($rows); }
            public function appendFundingReferencePage(array $rows): void { $this->inner->appendFundingReferencePage($rows); }
            public function appendFundingHistoryPage(array $rows): void { $this->inner->appendFundingHistoryPage($rows); }
            public function complete(array $summary): J6CalculationReceipt { return $this->inner->complete($summary); }
            public function abort(): void { $this->inner->abort(); }
        };
        $receipt = $calculate($plain);
        $this->previewTokens[] = (string) $receipt->previewToken;
        self::assertSame($preview['root_hashes'], $receipt->rootHashes);
        self::assertSame($preview['counts'], $receipt->counts);
        self::assertSame($preview['evidence_root_hashes'], $receipt->evidenceRootHashes);
    }

    /**
     * Přijetí na fond (911, `receipt`) nemá osy, jen druh činnosti: kontext stránky zná jeho druh a filtr podle druhu
     * činnosti i druhu řádku ho vrátí.
     */
    public function testFundReceiptRowCarriesItsActivityKindIntoContextAndFilter(): void
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'FOND', 'Syntetický druh fondu']);
        $fundKind = (int) $this->pdo->lastInsertId();
        $cost = $this->entry('2026-02-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-1', 'Syntetický náklad');
        $receipt = $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-1', 'Syntetický dar na fond');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT-1', 'Syntetické zúčtování fondu');
        $stmt = $this->pdo->prepare("SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND line_no=2");
        $stmt->execute([$this->supplier, $receipt]);
        $line = (int) $stmt->fetchColumn();
        $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
            ->execute([$this->supplier, $line, $this->catalog['activity_kind']['id'], $fundKind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [$status, $page] = $this->http('GET', $path . '/source');
        self::assertSame(200, $status, json_encode($page));
        $row = array_column($page['rows'], null, 'id')['line:' . $line] ?? null;
        self::assertNotNull($row, 'Kredit fondu je řádkem přijetí.');
        self::assertSame(['receipt', [], $fundKind], [$row['kind'], $row['axes'], $row['activity_kind_id']]);
        self::assertSame(['code' => 'FOND', 'name' => 'Syntetický druh fondu'], $page['activity_kinds'][$fundKind]);
        // Větev decision_schema každého řádku je ta, podle které ho posoudí pravidla (NonprofitTaxRules::decisionBranch).
        $kinds = array_map(static fn (array $row): array => \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules::decisionBranch($row),
            array_column($page['rows'], null, 'id'));
        self::assertSame($kinds, $page['decision_kinds']);
        $byEntry = array_column($page['rows'], 'id', 'entry_id');
        // Nula uznatelné části daná řádkem (deductible_fixed_zero) sleduje příznak neuznatelného zdrojového nákladu řádku.
        $costRow = array_column($page['rows'], null, 'id')[$byEntry[$cost]];
        self::assertSame([['decision_kind' => 'expense', 'deductible_fixed_zero' => $costRow['mandatory_non_deductible']], ['decision_kind' => 'receipt'], ['decision_kind' => 'fund_release']],
            [$page['decision_kinds'][$byEntry[$cost]], $page['decision_kinds']['line:' . $line], $page['decision_kinds'][$byEntry[$release]]]);
        foreach ([['activity_kind_id' => (string) $fundKind], ['kind' => 'receipt']] as $query) {
            [$status, $filtered] = $this->http('GET', $path . '/source', query: $query);
            self::assertSame(200, $status, json_encode($filtered));
            self::assertSame(['line:' . $line], array_column($filtered['rows'], 'id'), json_encode($query));
            self::assertSame('Syntetický druh fondu', $filtered['activity_kinds'][$fundKind]['name']);
        }
    }

    /**
     * Kolekce konceptu (rozhodnutí, fondy, vazby, členové fondu) nesou mapu `lines` s datem, dokladem, popisem
     * a protistranou zápisu každého zmíněného řádku deníku. Cizí a smazaný řádek v mapě chybí; mapa se čte dávkou.
     */
    public function testDraftCollectionsCarryJournalLinesOfTheirIds(): void
    {
        $transaction = $this->bankTransaction('Syntetický dárce s.r.o.');
        $gift = $this->entry('2026-03-02', [['682', 'credit', true], ['221', 'debit', false]], 'bank', $transaction, 'SYN-DAR-1', 'Syntetický dar');
        $cost = $this->entry('2026-03-05', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-2', 'Syntetický náklad');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        [$giftId, $costId] = [$ids[$gift], $ids[$cost]];

        [$status, $empty] = $this->http('GET', $path . '/decisions');
        self::assertSame([200, []], [$status, $empty['lines']]);
        $none = $this->selects(fn () => $this->http('GET', $path . '/decisions'));

        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $giftId, 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']],
                ['source_id' => $costId, 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-pools', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['pool_kind' => 'revenue', 'anchor' => $giftId, 'payload' => ['evidence' => 'Syntetický fond daru']]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-pools/revenue/' . $giftId . '/members', ['expected_revision' => $patched['draft']['revision_no'],
            'deletes' => [], 'upserts' => [$giftId]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/funding-links', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $giftId, 'cost_id' => $costId, 'payload' => ['amount_cents' => 5000, 'evidence' => 'Syntetická vazba']]]]);
        self::assertSame(200, $status, json_encode($patched));

        // Rozhodnutí k řádku jiné firmy a k řádku, který v deníku už není (zapsané přímo, mimo kontrolu snímku).
        [$foreign] = $this->company('CIZI', 'Cizí druh');
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at)
            SELECT ?, id, '2026-05-01', 'CIZI-1', 'manual', 'Cizí zápis', NOW() FROM accounting_periods WHERE supplier_id=? LIMIT 1")->execute([$foreign, $foreign]);
        $foreignEntry = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount)
            SELECT ?, ?, 1, id, 'debit', '1.00' FROM chart_of_accounts WHERE supplier_id=? AND account_code='518'")->execute([$foreign, $foreignEntry, $foreign]);
        $foreignLine = 'line:' . $this->pdo->lastInsertId();
        foreach ([$foreignLine, 'line:' . PHP_INT_MAX] as $orphan) {
            $this->pdo->prepare('INSERT INTO nonprofit_tax_draft_decisions(supplier_id,draft_id,source_id,payload_json,record_hash) VALUES(?,?,?,?,?)')
                ->execute([$this->supplier, $draft['id'], $orphan, '{"title":"review"}', str_repeat('b', 64)]);
        }

        $expect = fn (int $entry, string $date, string $document, string $description, ?string $partner): array =>
            ['entry_id' => $entry, 'date' => $date, 'document_no' => $document, 'description' => $description, 'partner' => $partner];
        $giftLine = $expect($gift, '2026-03-02', 'SYN-DAR-1', 'Syntetický dar', 'Syntetický dárce s.r.o.');
        $costLine = $expect($cost, '2026-03-05', 'SYN-N-2', 'Syntetický náklad', null);

        [$status, $decisions] = $this->http('GET', $path . '/decisions');
        self::assertSame(200, $status, json_encode($decisions));
        self::assertCount(4, $decisions['rows']);
        self::assertEquals([$giftId => $giftLine, $costId => $costLine], $decisions['lines']);
        self::assertSame($giftLine, $decisions['lines'][$giftId]);
        [, $pools] = $this->http('GET', $path . '/funding-pools');
        self::assertSame([$giftId => $giftLine], $pools['lines']);
        [, $links] = $this->http('GET', $path . '/funding-links');
        self::assertEquals([$giftId => $giftLine, $costId => $costLine], $links['lines']);
        [, $members] = $this->http('GET', $path . '/funding-pools/revenue/' . $giftId . '/members');
        self::assertSame([['member_id' => $giftId]], $members['rows']);
        self::assertSame([$giftId => $giftLine], $members['lines']);
        [, $activities] = $this->http('GET', $path . '/activities');
        self::assertArrayNotHasKey('lines', $activities);
        [$status] = $this->http('GET', $path . '/decisions', query: ['limit' => '101']);
        self::assertSame(400, $status, 'Stránka s mapou řádků má strop 100 záznamů.');

        // Mapa se čte dávkou: počet dotazů nezávisí na počtu řádků stránky a přibude nejvýš o tři (řádky + seznam deníku).
        $two = $this->selects(fn () => $this->http('GET', $path . '/decisions', query: ['limit' => '1']));
        $all = $this->selects(fn () => $this->http('GET', $path . '/decisions'));
        self::assertSame($two, $all);
        self::assertLessThanOrEqual(3, $all - $none);
    }

    /**
     * Chyba pravidel u konkrétního pole rozhodnutí nese v odpovědi náhledu i potvrzení cestu pole (`field`) a řádek
     * podkladu (`source_id`), editor ji ukáže u pole. Chyba bez pole klíče nenese.
     */
    public function testRuleErrorOfDecisionFieldCarriesFieldPathAndSourceOverHttp(): void
    {
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-P', 'Syntetický dar na fond');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $receipt = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['kind'] === 'receipt'))[0]['id'];
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(422, $status, json_encode($preview));
        self::assertArrayNotHasKey('field', $preview['error'], 'Chybějící rozhodnutí řádku není chyba pole: ' . json_encode($preview));
        self::assertArrayNotHasKey('source_id', $preview['error']);

        $cases = [
            'facts.claim_exemption' => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => []],
            'facts.asset_purpose' => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false]],
            'facts.receipt' => ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false, 'asset_purpose' => true,
                'receipt' => ['line_id' => 1]]],
            'evidence' => ['title' => 'gift', 'facts' => ['claim_exemption' => false, 'asset_purpose' => true]],
        ];
        $revision = $draft['revision_no'];
        foreach ($cases as $field => $payload) {
            [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $revision, 'deletes' => [],
                'upserts' => [['source_id' => $receipt, 'payload' => $payload]]]);
            self::assertSame(200, $status, json_encode($patched));
            $revision = $patched['draft']['revision_no'];
            [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
            self::assertSame([422, 'nonprofit_tax_facts_incomplete', $field, $receipt],
                [$status, $preview['error']['code'] ?? null, $preview['error']['field'] ?? null, $preview['error']['source_id'] ?? null], json_encode($preview));
        }
        [$status, $confirmed] = $this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => null,
            'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'synthetic-field-' . $this->supplier]);
        self::assertSame([422, 'evidence', $receipt], [$status, $confirmed['error']['field'] ?? null, $confirmed['error']['source_id'] ?? null], json_encode($confirmed));
    }

    /**
     * Kurzor rozhodnutí je keyset podle `source_id`, ne podle revize: po uložení rozhodnutí na druhé stránce vrátí týž
     * kurzor tutéž stránku s upraveným rozhodnutím.
     */
    public function testDecisionCursorSurvivesSavedDecision(): void
    {
        $this->entry('2026-03-02', [['682', 'credit', true], ['221', 'debit', false]], 'manual', null, 'SYN-K-1', 'Syntetický výnos');
        $this->entry('2026-03-05', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-K-2', 'Syntetický náklad');
        $this->entry('2026-03-07', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-K-3', 'Syntetický náklad 2');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $ids = array_slice(array_column($source['rows'], 'id'), 0, 3);
        self::assertCount(3, $ids);
        $payload = static fn (string $evidence): array => ['title' => 'review', 'evidence' => $evidence];
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => array_map(static fn (string $id): array => ['source_id' => $id, 'payload' => $payload('Syntetické rozhodnutí')], $ids)]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $first] = $this->http('GET', $path . '/decisions', query: ['limit' => '1']);
        self::assertSame(200, $status, json_encode($first));
        self::assertNotNull($first['after']);
        [$status, $second] = $this->http('GET', $path . '/decisions', query: ['limit' => '1', 'after' => $first['after']]);
        self::assertSame(200, $status, json_encode($second));
        $row = $second['rows'][0]['source_id'];
        [$status, $saved] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $patched['draft']['revision_no'],
            'deletes' => [], 'upserts' => [['source_id' => $row, 'payload' => $payload('Syntetické upravené rozhodnutí')]]]);
        self::assertSame(200, $status, json_encode($saved));
        self::assertGreaterThan($patched['draft']['revision_no'], $saved['draft']['revision_no']);
        [$status, $again] = $this->http('GET', $path . '/decisions', query: ['limit' => '1', 'after' => $first['after']]);
        self::assertSame(200, $status, 'Kurzor rozhodnutí platí i po uložení rozhodnutí: ' . json_encode($again));
        self::assertSame([$row], array_column($again['rows'], 'source_id'));
        self::assertSame('Syntetické upravené rozhodnutí', $again['rows'][0]['payload']['evidence'] ?? null, json_encode($again['rows'][0]));

        // Jiný snímek (obnova konceptu po změně deníku) kurzor rozhodnutí zneplatní.
        $this->entry('2026-03-09', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-K-4', 'Syntetický náklad 3');
        [$status, $reset] = $this->http('POST', $path . '/reset', ['expected_revision' => $saved['draft']['revision_no'],
            'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($reset));
        self::assertNotSame($draft['source_input_hash'], $reset['draft']['source_input_hash']);
        [$status, $stale] = $this->http('GET', $path . '/decisions', query: ['limit' => '1', 'after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_cursor_stale'], [$status, $stale['error']['code'] ?? null], json_encode($stale));
    }

    /**
     * Bez filtru nese stránka u každého řádku všechna jeho zjištění: chunk se 150 řádky bez os (každý má víc zjištění)
     * a limit 100 nesmí zjištění stránkovat zvlášť, jinak řádky za první třetinou vypadají čistě.
     */
    public function testUnfilteredPageCarriesAllFindingsOfItsRows(): void
    {
        $this->bulkWithoutAxes(150);
        $draft = $this->open()['draft'];
        $chunk = $this->chunk($draft['source_manifest_id']);
        self::assertCount(150, $chunk['rows']);
        $expected = [];
        foreach ($chunk['findings'] as $finding) $expected[$finding['line_id']][] = $finding;
        self::assertGreaterThanOrEqual(300, count($chunk['findings']), 'Každý řádek má aspoň dvě zjištění.');
        $path = $this->base() . '/drafts/' . $draft['id'] . '/source';
        $seen = [];
        $after = null;
        do {
            [$status, $page] = $this->http('GET', $path, query: ['limit' => '100'] + ($after === null ? [] : ['after' => $after]));
            self::assertSame(200, $status, json_encode($page));
            $byLine = [];
            foreach ($page['findings'] as $finding) $byLine[$finding['line_id']][] = $finding;
            foreach ($page['rows'] as $row) {
                self::assertSame($expected[$row['line_id']], $byLine[$row['line_id']] ?? [], 'Řádek ' . $row['id'] . ' má na stránce všechna svá zjištění.');
                $seen[] = $row['id'];
            }
            $after = $page['after'];
        } while ($after !== null);
        self::assertSame(array_column($chunk['rows'], 'id'), $seen);
    }

    /** Filtr účtu vybere zvolený účet i jeho analytiky podle stromu účtového rozvrhu firmy. */
    public function testAccountFilterIncludesAnalyticAccounts(): void
    {
        $analytic = (new \MyInvoice\Repository\ChartOfAccountsRepository($this->db))->insert($this->supplier, ['account_code' => '518100',
            'name' => 'Syntetická analytika 518', 'account_type' => 'expense', 'normal_side' => 'debit', 'is_synthetic' => false,
            'parent_id' => $this->accounts['518']], '2026-01-01');
        $this->accounts['518100'] = $analytic;
        $synthetic = $this->entry('2026-02-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-S', 'Syntetický náklad');
        $child = $this->entry('2026-02-02', [['518100', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-A', 'Syntetický náklad analytiky');
        $other = $this->entry('2026-02-03', [['501', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-O', 'Jiný náklad');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/source';
        $entries = fn (array $query): array => array_column($this->walk($path, $query), 'entry_id');
        self::assertEqualsCanonicalizing([$synthetic, $child], $entries(['account_id' => (string) $this->accounts['518']]));
        self::assertSame([$child], $entries(['account_id' => (string) $analytic]), 'Analytika nevybírá svou syntetiku.');
        self::assertSame([$other], $entries(['account_id' => (string) $this->accounts['501']]));
        $assessmentPath = $this->base() . '/assessments/' . $this->confirmed() . '/source';
        [$status, $page] = $this->http('GET', $assessmentPath, query: ['account_id' => (string) $this->accounts['518']]);
        self::assertSame(200, $status, json_encode($page));
        self::assertEqualsCanonicalizing([$synthetic, $child], array_column($page['rows'], 'entry_id'));
    }

    /**
     * Filtr `source_id` vrací řádek zmrazeného snímku i poté, co se deník změnil: zápis smazaný nebo s jiným datem
     * (klíč řádku podle dnešního deníku míří do jiného chunku nebo nikam) se dohledá průchodem snímkem.
     * Platí pro koncept (více chunků, řádek posledního chunku) i pro potvrzené posouzení.
     */
    public function testSourceIdFilterFindsFrozenRowAfterTheJournalChanged(): void
    {
        $this->bulk(1300, fn (int $index): array => [$index % 2 === 0 ? '602' : '518', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/source';
        $all = $this->walk($path, []);
        [$moved, $deleted] = [$all[array_key_last($all)], $all[700]];
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-01-01' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $moved['entry_id']]);
        $this->deleteLine((int) $deleted['line_id']);
        foreach ([$moved, $deleted] as $row) {
            [$status, $page] = $this->http('GET', $path, query: ['source_id' => $row['id']]);
            self::assertSame([200, [$row]], [$status, $page['rows']], 'Řádek snímku konceptu ' . $row['id']);
        }
        self::assertSame([], $this->walk($path, ['source_id' => 'line:' . PHP_INT_MAX]), 'Řádek mimo podklad nic nevybere.');
    }

    /**
     * Nabídka přijetí pro řádek, který deník od snímku přesunul do jiného zápisu (klíč podle dnešního deníku míří do chunku,
     * který ho nenese), vrátí 409 zastaralých podkladů u malého (1 chunk) i velkého snímku (3 chunky), stejně jako náhled
     * téhož konceptu. Výsledek nezávisí na velikosti snímku. Řádek mimo snímek aktuálního konceptu je 404.
     */
    #[\PHPUnit\Framework\Attributes\TestWith([5])]
    #[\PHPUnit\Framework\Attributes\TestWith([1300])]
    public function testReceiptOfferOfRowChangedByJournalIsStaleForAnySnapshotSize(int $rows): void
    {
        $this->bulk($rows, fn (int $index): array => [$index % 2 === 0 ? '602' : '518', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $all = $this->walk($path . '/source', []);
        [$status, $body] = $this->http('GET', $path . '/receipt-candidates', query: ['source_id' => 'line:' . PHP_INT_MAX]);
        self::assertSame([404, 'nonprofit_tax_source_not_found'], [$status, $body['error']['code'] ?? null], 'Aktuální koncept, řádek mimo snímek.');
        [$moved, $middle] = [$all[array_key_last($all)], $all[intdiv(count($all), 2)]];
        $this->pdo->prepare('UPDATE journal_entry_lines SET entry_id=? WHERE supplier_id=? AND id=?')
            ->execute([$middle['entry_id'], $this->supplier, $moved['line_id']]);
        [$status, $body] = $this->http('GET', $path . '/receipt-candidates', query: ['source_id' => $moved['id']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $preview['error']['code'] ?? null], 'Náhled týž koncept odmítne týmž kódem.');
    }

    /**
     * Zastaralý koncept odmítne nabídka přijetí, i když řádek editoru zůstal se stejným datem a zápisem (změněná částka
     * řádku). Kandidáty by jinak spočítala ze staré částky snímku, zatímco strážce čte dnešní deník.
     */
    public function testReceiptOfferRejectsStaleDraftEvenWhenTheRowKeyIsUnchanged(): void
    {
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-S', 'Syntetický dar na fond');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $receipt = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['kind'] === 'receipt'))[0];
        [$status, $body] = $this->http('GET', $path . '/receipt-candidates', query: ['source_id' => $receipt['id']]);
        self::assertSame(422, $status, 'Aktuální koncept: pravidla řádku, ne zastarání. ' . json_encode($body));
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount*2 WHERE supplier_id=? AND entry_id=?')
            ->execute([$this->supplier, $receipt['entry_id']]);
        [$status, $body] = $this->http('GET', $path . '/receipt-candidates', query: ['source_id' => $receipt['id']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $preview['error']['code'] ?? null]);
    }

    /**
     * Filtr jednoho řádku, jehož klíč podle dnešního deníku míří do chunku, který ho nenese: chunk přečtený podle rozsahu
     * se při průchodu snímkem nečte podruhé a počítá se do rozpočtu chunků na volání.
     */
    public function testSourceIdFilterReadsRangeChunkOnceAndCountsItIntoTheBudget(): void
    {
        $this->bulk(1300, fn (int $index): array => [$index % 2 === 0 ? '602' : '518', $this->kind]);
        $draft = $this->open()['draft'];
        $all = $this->walk($this->base() . '/drafts/' . $draft['id'] . '/source', []);
        [$moved, $middle] = [$all[array_key_last($all)], $all[750]];
        $this->pdo->prepare('UPDATE journal_entry_lines SET entry_id=? WHERE supplier_id=? AND id=?')
            ->execute([$middle['entry_id'], $this->supplier, $moved['line_id']]);
        $context = new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $queries = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService::class);
        $reads = [];
        $reader = function (int $after) use ($queries, $context, &$reads): array {
            $reads[] = $after;
            return $queries->sourcePage($context, $after);
        };
        $filter = \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilter::fromQuery(['source_id' => $moved['id']], false);
        $manifest = (int) $draft['source_manifest_id'];
        $start = ['after_ordinal' => -1, 'row_offset' => 0];
        $page = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan::class)
            ->scan($reader, $filter, $this->supplier, $draft['id'], $start, 100, $manifest);
        self::assertSame([[$moved], null], [$page['rows'], $page['next']]);
        self::assertGreaterThanOrEqual(3, count($reads), 'Snímek má více chunků.');
        self::assertSame(array_values(array_unique($reads)), $reads, 'Chunk přečtený podle rozsahu se při průchodu nečte znovu.');

        $budgeted = new \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan($this->db, 2);
        $position = $start;
        $rows = [];
        $calls = 0;
        do {
            $reads = [];
            $page = $budgeted->scan($reader, $filter, $this->supplier, $draft['id'], $position, 100, $manifest);
            self::assertLessThanOrEqual(2, count($reads), 'Čtení podle rozsahu patří do rozpočtu volání.');
            array_push($rows, ...$page['rows']);
            $position = $page['next'];
            self::assertLessThan(10, ++$calls);
        } while ($position !== null);
        self::assertSame([$moved], $rows);
    }

    public function testSourceIdFilterOfAssessmentFindsRowOfDeletedEntry(): void
    {
        $this->entry('2026-04-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-ID-5', 'Syntetický náklad');
        $assessment = $this->confirmed();
        $path = $this->base() . '/assessments/' . $assessment . '/source';
        [, $page] = $this->http('GET', $path);
        $row = $page['rows'][0];
        $this->deleteLine((int) $row['line_id']);
        [$status, $page] = $this->http('GET', $path, query: ['source_id' => $row['id']]);
        self::assertSame([200, [$row]], [$status, $page['rows']], 'Řádek potvrzeného posouzení bez řádku deníku.');
    }

    /** Smaže řádek deníku i s jeho dimenzemi (stav po odúčtování zápisu, který snímek dál nese). */
    private function deleteLine(int $line): void
    {
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $line]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE supplier_id=? AND id=?')->execute([$this->supplier, $line]);
    }

    /**
     * Filtr `source_id` vrátí právě jeden řádek podkladu i s jeho zjištěními a kontextem (editor rozhodnutí otevřený
     * mimo načtenou stránku), i když leží za první stránkou. Hodnota je součástí vazby kurzoru (409) a neplatná je 400.
     */
    public function testSourceIdFilterReturnsExactlyThatRow(): void
    {
        $this->bulkWithoutAxes(150);
        $draft = $this->open()['draft'];
        $chunk = $this->chunk($draft['source_manifest_id']);
        $target = $chunk['rows'][137];
        $own = array_values(array_filter($chunk['findings'], static fn (array $finding): bool => $finding['line_id'] === $target['line_id']));
        self::assertNotSame([], $own);
        $path = $this->base() . '/drafts/' . $draft['id'] . '/source';
        [$status, $page] = $this->http('GET', $path, query: ['limit' => '100', 'source_id' => $target['id']]);
        self::assertSame(200, $status, json_encode($page));
        self::assertSame([$target['id']], array_column($page['rows'], 'id'));
        self::assertSame($own, array_values(array_filter($page['findings'], static fn (array $finding): bool => $finding['line_id'] !== null)));
        self::assertSame([(string) $target['entry_id']], array_map('strval', array_keys($page['entries'])));
        self::assertNull($page['after']);
        self::assertSame([], $this->walk($path, ['source_id' => 'line:' . PHP_INT_MAX]), 'Řádek mimo podklad nic nevybere.');

        [$status, $first] = $this->http('GET', $path, query: ['limit' => '1']);
        self::assertSame(200, $status, json_encode($first));
        [$status] = $this->http('GET', $path, query: ['limit' => '1', 'after' => $first['after'], 'source_id' => $target['id']]);
        self::assertSame(400, $status, 'Kurzor bez filtru nelze použít s filtrem řádku.');
        // Kurzor filtru jednoho řádku neplatí pro jiný řádek (vazba nese hodnotu `source_id`).
        $binding = ['actor_id' => $this->actor, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'object_kind' => 'draft',
            'object_id' => $draft['id'], 'kind' => 'source', 'source_input_hash' => $draft['source_input_hash'], 'limit' => 1,
            'filter' => ['account_id' => null, 'kind' => null, 'activity_kind_id' => null, 'decided' => null, 'source_id' => $chunk['rows'][0]['id']]];
        $cursor = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor::class)->encode($binding, ['after_ordinal' => -1, 'row_offset' => 0]);
        [$status, $page] = $this->http('GET', $path, query: ['limit' => '1', 'after' => $cursor, 'source_id' => $chunk['rows'][0]['id']]);
        self::assertSame(200, $status, 'Vazba kurzoru v testu odpovídá trase: ' . json_encode($page));
        [$status] = $this->http('GET', $path, query: ['limit' => '1', 'after' => $cursor, 'source_id' => $target['id']]);
        self::assertSame(400, $status, 'Kurzor řádku nelze použít pro jiný řádek.');
        foreach (['line:0', 'line:abc', '42', 'line:1 ', 'line:01'] as $invalid) {
            [$status] = $this->http('GET', $path, query: ['source_id' => $invalid]);
            self::assertSame(400, $status, 'Neplatný source_id: ' . $invalid);
        }
    }

    /**
     * Stránky náhledu (rozhodnutí, čerpání, reference a historie financování) a zmrazené stránky rozhodnutí a čerpání
     * nesou mapu `lines` ze současného deníku; ověřené řádky stránky ani otisky náhledu se nemění.
     */
    public function testPreviewAndFrozenPagesCarryJournalLines(): void
    {
        $revenue = $this->entry('2026-07-10', [['602', 'credit', true], ['221', 'debit', false]], 'manual', null, 'SYN-V', 'Syntetický výnos', '500.00');
        $this->pdo->prepare("UPDATE chart_of_accounts SET tax_deductibility='deductible' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->accounts['501']]);
        $cost = $this->entry('2026-07-11', [['501', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N', 'Syntetický náklad', '300.00');
        $transaction = $this->bankTransaction('Syntetický dárce s.r.o.');
        $gift = $this->entry('2026-07-12', [['682', 'credit', true], ['221', 'debit', false]], 'bank', $transaction, 'SYN-DAR', 'Syntetický dar', '200.00');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        $decision = static fn (string $title): array => ['title' => $title, 'evidence' => 'Syntetický doklad', 'cohort' => 'member'];
        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost', 'cohorts' => ['member' => 'Syntetický ceník']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [], 'upserts' => [
            ['source_id' => $ids[$revenue], 'payload' => $decision('nonbusiness')],
            ['source_id' => $ids[$cost], 'payload' => $decision('nonbusiness_cost') + ['legal_basis' => 'zdp_24_1', 'deductible_cents' => 30000]],
            ['source_id' => $ids[$gift], 'payload' => $decision('gift') + ['facts' => ['claim_exemption' => false,
                'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        [, $patched] = $this->http('PATCH', $path . '/funding-pools', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['pool_kind' => 'revenue', 'anchor' => $ids[$gift], 'payload' => ['evidence' => 'Syntetický fond daru']]]]);
        [, $patched] = $this->http('PATCH', $path . '/funding-pools/revenue/' . $ids[$gift] . '/members', ['expected_revision' => $patched['draft']['revision_no'],
            'deletes' => [], 'upserts' => [$ids[$gift]]]);
        [$status, $patched] = $this->http('PATCH', $path . '/funding-links', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $ids[$gift], 'cost_id' => $ids[$cost], 'payload' => ['amount_cents' => 10000, 'evidence' => 'Syntetická vazba']]]]);
        self::assertSame(200, $status, json_encode($patched));
        $draft = $patched['draft'];
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        $this->previewTokens[] = $preview['preview_token'];

        $line = function (int $entry, ?string $partner = null): array {
            $stmt = $this->pdo->prepare('SELECT entry_date, document_no, description FROM journal_entries WHERE supplier_id=? AND id=?');
            $stmt->execute([$this->supplier, $entry]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return ['entry_id' => $entry, 'date' => $row['entry_date'], 'document_no' => $row['document_no'], 'description' => $row['description'],
                'partner' => $partner];
        };
        $byLine = [$ids[$revenue] => $line($revenue), $ids[$cost] => $line($cost), $ids[$gift] => $line($gift, 'Syntetický dárce s.r.o.')];
        $identity = new J6PreviewIdentity($this->actor, $this->supplier, $this->period, $draft['id'], $draft['revision_no'], $draft['source_input_hash']);
        $mentioned = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) foreach (['anchor', 'member_id', 'source_id', 'cost_id'] as $column) if (is_string($row[$column] ?? null)) $out[$row[$column]] = true;
            return array_keys($out);
        };
        $withLines = 0;
        foreach (['decision', 'coverage', 'usage', 'funding_reference', 'funding_history'] as $kind) {
            $pageNo = 0;
            do {
                [$status, $page] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/' . $kind, query: ['page' => (string) $pageNo]);
                self::assertSame(200, $status, $kind . ' ' . json_encode($page));
                $cached = $this->container->get(J6PreviewCache::class)->read($preview['preview_token'], $identity, $kind, intdiv($pageNo, 5));
                self::assertSame(array_slice($cached['rows'], ($pageNo % 5) * 100, 100), $page['rows'], $kind . ': řádky stránky jsou beze změny řádky spoolu.');
                $expected = array_intersect_key($byLine, array_flip($mentioned($page['rows'])));
                ksort($expected, SORT_NATURAL);
                self::assertSame($expected, $page['lines'], $kind);
                $withLines += count($page['lines']);
                $pageNo = $page['next_page'];
            } while ($pageNo !== null);
        }
        self::assertGreaterThan(3, $withLines, 'Scénář zmiňuje řádky ve více stránkách náhledu.');
        [, $usage] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/usage');
        self::assertNotEmpty($usage['lines'], 'Čerpání fondu zmiňuje řádky deníku.');
        [, $coverage] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/coverage');
        self::assertCount(3, $coverage['lines'], 'Pokrytí zmiňuje všechny tři zdroje.');
        [, $result] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/result');
        self::assertArrayNotHasKey('lines', $result);

        [$status, $confirmed] = $this->http('POST', $path . '/confirm', ['expected_revision' => $draft['revision_no'], 'expected_assessment_id' => null,
            'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'synthetic-lines-confirm-' . $this->supplier]);
        self::assertSame(200, $status, json_encode($confirmed));
        $assessment = (int) $confirmed['assessment_id'];
        foreach (['decision', 'coverage', 'usage'] as $kind) {
            $after = null;
            $mentions = 0;
            do {
                [$status, $page] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/' . $kind, query: $after === null ? [] : ['after' => $after]);
                self::assertSame(200, $status, json_encode($page));
                $expected = array_intersect_key($byLine, array_flip($mentioned($page['rows'])));
                ksort($expected, SORT_NATURAL);
                self::assertSame($expected, $page['lines'], $kind);
                $mentions += count($expected);
                $after = $page['after'];
            } while ($after !== null);
            self::assertGreaterThan(0, $mentions, $kind);
        }
        [, $source] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/source');
        self::assertSame(['rows', 'findings', 'after'], array_keys($source), 'Veřejná stránka podkladu se nemění.');
        [, $result] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/result');
        self::assertArrayNotHasKey('lines', $result);
        // Veřejné API (token, i s plným zápisem system_write) dostává zmrazené stránky beze změny kontraktu:
        // kontext deníku jen přihlášené relaci.
        foreach ([[], ['scope' => 'read_write', 'system_write' => true]] as $token) {
            foreach (['decision', 'coverage', 'usage'] as $kind) {
                [$status, $page] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/' . $kind, auth: 'bearer', token: $token);
                self::assertSame(200, $status, json_encode($page));
                self::assertNotSame([], $page['rows'], $kind);
                self::assertArrayNotHasKey('lines', $page, $kind . ' ' . json_encode($token));
            }
        }
    }

    /**
     * Reference financování (řádek podkladu dřívějšího období, sloupec `id`) a historie fondu (kotva, člen) nesou
     * mapu `lines`. Stránky jsou syntetické ve spoolu náhledu téhož konceptu; jiné sloupce se do mapy nepočítají.
     */
    public function testPreviewFundingEvidencePagesCarryJournalLines(): void
    {
        $gift = $this->entry('2026-03-02', [['682', 'credit', true], ['221', 'debit', false]], 'manual', null, 'SYN-DAR-R', 'Syntetický dar reference');
        $cost = $this->entry('2026-03-03', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-R', 'Syntetický náklad reference');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        $cache = $this->container->get(J6PreviewCache::class);
        $sink = $cache->createSink(new J6PreviewIdentity($this->actor, $this->supplier, $this->period, $draft['id'], $draft['revision_no'], $draft['source_input_hash']));
        $sink->begin(new J6CalculationHeader($this->supplier, $this->period, 'nonprofit-j6-rules-2026.1', hash('sha256', 'source'),
            hash('sha256', 'decision'), hash('sha256', 'synthetic-calculation-input'), null, null,
            ['draft_id' => $draft['id'], 'draft_revision' => $draft['revision_no'], 'source_input_hash' => $draft['source_input_hash']]));
        $sink->appendDecisionPage([['source_id' => $ids[$gift]]]);
        $sink->appendResultPage([['id' => $ids[$gift], 'amount_cents' => 100]]);
        $sink->appendCoveragePage([['source_id' => $ids[$gift], 'result_row_hash' => hash('sha256', 'row')]]);
        $sink->appendFundingUsagePage([['anchor' => $ids[$gift], 'drawdown_cents' => 0]]);
        $sink->appendFundingReferencePage([['id' => $ids[$gift], 'line_id' => 1, 'origin' => ['line_id' => 2]]]);
        $sink->appendFundingHistoryPage([['anchor' => $ids[$gift], 'member_id' => $ids[$cost], 'assessment_id' => 1]]);
        $receipt = $sink->complete(['source_row_count' => 1, 'decision_record_count' => 1, 'funding_usage_count' => 1, 'accounting_result_cents' => 100,
            'excluded_revenue_cents' => 0, 'cost_addbacks_cents' => 0, 'assessed_result_cents' => 100]);
        $this->previewTokens[] = (string) $receipt->previewToken;
        $path = $this->base() . '/drafts/' . $draft['id'] . '/previews/' . $receipt->previewToken . '/';
        [$status, $reference] = $this->http('GET', $path . 'funding_reference');
        self::assertSame(200, $status, json_encode($reference));
        self::assertSame([$ids[$gift]], array_keys($reference['lines']));
        self::assertSame(['SYN-DAR-R', $gift], [$reference['lines'][$ids[$gift]]['document_no'], $reference['lines'][$ids[$gift]]['entry_id']]);
        [$status, $history] = $this->http('GET', $path . 'funding_history');
        self::assertSame(200, $status, json_encode($history));
        $expected = [$ids[$gift], $ids[$cost]];
        sort($expected, SORT_NATURAL);
        self::assertSame($expected, array_keys($history['lines']));
    }

    /**
     * Reference financování (`reference_assessment_id`) a historie fondu (`assessment_id`) nesou mapu `assessments`
     * s obdobím, rokem, revizí a stavem posouzení. Posouzení jiné firmy ani neexistující id v mapě nejsou; stránka
     * bez odkazů má prázdnou mapu (JSON `[]`).
     */
    public function testPreviewFundingEvidencePagesCarryAssessments(): void
    {
        $this->entry('2026-03-03', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-A', 'Syntetický náklad posouzení');
        $own = $this->confirmed();
        $state = [$this->supplier, $this->period, $this->catalog, $this->kind, $this->accounts];
        [$this->supplier, $this->period, $this->catalog, $this->kind, $this->accounts] = $this->company('CIZI', 'Cizí druh');
        $this->entry('2026-03-03', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'CIZI-N-A', 'Cizí náklad posouzení');
        $foreign = $this->confirmed();
        [$this->supplier, $this->period, $this->catalog, $this->kind, $this->accounts] = $state;

        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $line = $source['rows'][0]['id'];
        $cache = $this->container->get(J6PreviewCache::class);
        $sink = $cache->createSink(new J6PreviewIdentity($this->actor, $this->supplier, $this->period, $draft['id'], $draft['revision_no'], $draft['source_input_hash']));
        $sink->begin(new J6CalculationHeader($this->supplier, $this->period, 'nonprofit-j6-rules-2026.1', hash('sha256', 'source'),
            hash('sha256', 'decision'), hash('sha256', 'synthetic-calculation-input'), null, null,
            ['draft_id' => $draft['id'], 'draft_revision' => $draft['revision_no'], 'source_input_hash' => $draft['source_input_hash']]));
        $sink->appendDecisionPage([['source_id' => $line]]);
        $sink->appendResultPage([['id' => $line, 'amount_cents' => 100]]);
        $sink->appendCoveragePage([['source_id' => $line, 'result_row_hash' => hash('sha256', 'row')]]);
        $sink->appendFundingUsagePage([['anchor' => $line, 'drawdown_cents' => 0]]);
        $sink->appendFundingReferencePage([['id' => $line, 'reference_assessment_id' => $own], ['id' => $line, 'reference_assessment_id' => $foreign]]);
        $sink->appendFundingHistoryPage([['anchor' => $line, 'member_id' => $line, 'assessment_id' => $own],
            ['anchor' => $line, 'member_id' => $line, 'assessment_id' => $foreign], ['anchor' => $line, 'member_id' => $line, 'assessment_id' => 2147483000]]);
        $receipt = $sink->complete(['source_row_count' => 1, 'decision_record_count' => 1, 'funding_usage_count' => 1, 'accounting_result_cents' => 100,
            'excluded_revenue_cents' => 0, 'cost_addbacks_cents' => 0, 'assessed_result_cents' => 100]);
        $this->previewTokens[] = (string) $receipt->previewToken;
        $path = $this->base() . '/drafts/' . $draft['id'] . '/previews/' . $receipt->previewToken . '/';
        $stmt = $this->pdo->prepare('SELECT fiscal_year FROM accounting_periods WHERE id=?');
        $stmt->execute([$this->period]);
        $expected = [$own => ['period_id' => $this->period, 'fiscal_year' => (int) $stmt->fetchColumn(), 'revision_no' => 1, 'status' => 'confirmed']];
        foreach (['funding_reference', 'funding_history'] as $kind) {
            [$status, $page] = $this->http('GET', $path . $kind);
            self::assertSame(200, $status, json_encode($page));
            self::assertSame($expected, $page['assessments'], $kind . ': jen posouzení téže firmy.');
        }
        [$status, $usage] = $this->http('GET', $path . 'usage');
        self::assertSame(200, $status, json_encode($usage));
        self::assertArrayNotHasKey('assessments', $usage, 'Mapa posouzení patří jen k referenci a historii financování.');

        $empty = $cache->createSink(new J6PreviewIdentity($this->actor, $this->supplier, $this->period, $draft['id'], $draft['revision_no'], $draft['source_input_hash']));
        $empty->begin(new J6CalculationHeader($this->supplier, $this->period, 'nonprofit-j6-rules-2026.1', hash('sha256', 'source'),
            hash('sha256', 'decision'), hash('sha256', 'synthetic-calculation-input'), null, null,
            ['draft_id' => $draft['id'], 'draft_revision' => $draft['revision_no'], 'source_input_hash' => $draft['source_input_hash']]));
        $empty->appendDecisionPage([['source_id' => $line]]);
        $empty->appendResultPage([['id' => $line, 'amount_cents' => 100]]);
        $empty->appendCoveragePage([['source_id' => $line, 'result_row_hash' => hash('sha256', 'row')]]);
        $empty->appendFundingUsagePage([['anchor' => $line, 'drawdown_cents' => 0]]);
        $emptyReceipt = $empty->complete(['source_row_count' => 1, 'decision_record_count' => 1, 'funding_usage_count' => 1, 'accounting_result_cents' => 100,
            'excluded_revenue_cents' => 0, 'cost_addbacks_cents' => 0, 'assessed_result_cents' => 100]);
        $this->previewTokens[] = (string) $emptyReceipt->previewToken;
        [$status, $page] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/previews/' . $emptyReceipt->previewToken . '/funding_history');
        self::assertSame(200, $status, json_encode($page));
        self::assertSame([], $page['assessments']);
        self::assertSame('[]', json_encode($page['assessments']));
    }

    /**
     * Routa kandidátů na řádek přijetí: jen relace (token odmítne middleware), čtení účetnictví, řádek podkladu
     * konceptu podle `source_id`. Obsah kandidátů ověřuje J6FundGiftReceiptTest.
     */
    public function testReceiptCandidatesRouteIsSessionOnlyAndBoundToTheDraft(): void
    {
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-K', 'Syntetický dar na fond');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $receipt = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['kind'] === 'receipt'))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        [$status, $body] = $this->http('GET', $path, query: ['source_id' => $receipt]);
        self::assertSame([422, 'nonprofit_tax_facts_incomplete', 'facts.receipt', $receipt],
            [$status, $body['error']['code'] ?? null, $body['error']['field'] ?? null, $body['error']['source_id'] ?? null],
            'Přijetí samo na přijetí neodkazuje; chyba pole nese řádek editoru.');
        [$status, $body] = $this->http('GET', $path, query: ['source_id' => 'line:' . PHP_INT_MAX]);
        self::assertSame([404, 'nonprofit_tax_source_not_found'], [$status, $body['error']['code'] ?? null]);
        foreach ([[], ['source_id' => 'line:0'], ['source_id' => $receipt, 'limit' => '101'], ['source_id' => $receipt, 'title' => 'Gift']] as $query) {
            [$status] = $this->http('GET', $path, query: $query);
            self::assertSame(400, $status, json_encode($query));
        }
        [$status] = $this->http('GET', $path, query: ['source_id' => $receipt], permissions: []);
        self::assertSame(403, $status);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting' . $path)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write']);
        $response = (new ApiScopeMiddleware(new ResponseFactory()))->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { throw new \LogicException('Middleware pustil token ke kandidátům.'); }
        });
        self::assertSame(403, $response->getStatusCode());
        $permission = (new RoutePermissionMap())->match('GET', '/api/accounting' . $path);
        self::assertSame(['accounting', AccessLevel::READ], [$permission?->key, $permission?->minimum]);
    }

    /**
     * Výběr přijetí přes HTTP: stránka po jednom kandidátovi a pokračování kurzorem `after`. Kurzor jiného řádku nebo
     * titulu je chybný požadavek (400), kurzor starší revize konceptu je zastaralý (409) a kurzor s neplatnou pozicí 400.
     */
    public function testReceiptCandidatesPageThroughTheirCursor(): void
    {
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($first));
        self::assertSame(['SYN-FOND-A'], array_column($first['rows'], 'document_no'));
        self::assertSame([false, false, true], [$first['rows'][0]['confirmed'], $first['rows'][0]['decided_in_draft'], $first['rows'][0]['needs_treatment_evidence']],
            'Přijetí bez rozhodnutí dar čerpá jen s doložením zacházení.');
        self::assertIsString($first['after']);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame(200, $status, json_encode($second));
        self::assertSame(['SYN-FOND-B'], array_column($second['rows'], 'document_no'));
        [$status, $third] = $this->http('GET', $path, query: $query + ['after' => $second['after']]);
        self::assertSame([200, [], null], [$status, $third['rows'], $third['after']], 'Plná stránka vrací kurzor, další je prázdná a poslední.');

        foreach ([['title' => 'other_taxable'], ['source_id' => 'line:' . PHP_INT_MAX], ['claim_exemption' => 'false']] as $other) {
            [$status, $body] = $this->http('GET', $path, query: array_merge($query, $other, ['after' => $first['after']]));
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], 'Kurzor jiného filtru: ' . json_encode($other));
        }
        $binding = ['actor_id' => $this->actor, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'object_kind' => 'draft',
            'object_id' => $draft['id'], 'revision' => $draft['revision_no'], 'kind' => 'receipt_candidates', 'source_input_hash' => $draft['source_input_hash'],
            'limit' => 1, 'filter' => ['source_id' => $releaseId, 'title' => 'gift', 'facts' => []]];
        $cursors = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor::class);
        $now = $this->container->get(\Psr\Clock\ClockInterface::class)->now()->getTimestamp();
        $check = ['absent' => [], 'at' => $now];
        [$status, $page] = $this->http('GET', $path, query: $query + ['after' => $cursors->encode($binding, ['check' => $check, 'offset' => 0])]);
        self::assertSame([200, ['SYN-FOND-A']], [$status, array_column($page['rows'] ?? [], 'document_no')], 'Vazba kurzoru v testu odpovídá trase.');
        foreach ([0, -1, 'x', ['after_ordinal' => 0], ['check' => $check, 'offset' => -1], ['offset' => 0], ['check' => null, 'offset' => 0],
            ['check' => $check, 'offset' => '0'], ['check' => $check, 'extra' => 1, 'offset' => 0], ['check' => ['at' => $now], 'offset' => 0],
            ['check' => ['absent' => [0], 'at' => $now], 'offset' => 0], ['check' => ['absent' => ['1'], 'at' => $now], 'offset' => 0],
            ['check' => ['absent' => array_fill(0, J6ReceiptCandidates::SOURCE_CHECK_ABSENT_MAX + 1, 1), 'at' => $now], 'offset' => 0]] as $position) {
            [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $cursors->encode($binding, $position)]);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], 'Neplatná pozice: ' . json_encode($position));
        }
        [$status] = $this->http('PATCH', $this->base() . '/drafts/' . $draft['id'] . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $releaseId, 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_cursor_stale'], [$status, $body['error']['code'] ?? null], 'Kurzor starší revize konceptu.');
    }

    /**
     * Otisk podkladů nejvýš jednou za načtení nabídky (R10): další stránky převezmou ověření první stránky z kurzoru serveru,
     * dokud platí (SOURCE_CHECK_TTL). Nové načtení bez kurzoru i kurzor po uplynutí platnosti ověřují znovu a zastaralý
     * koncept odmítnou jako náhled.
     */
    public function testReceiptOfferChecksSourcesOncePerLoadWhileTheCheckIsValid(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $gift = $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->entry('2026-02-04', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-C', 'Syntetický dar na fond C');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame([200, ['SYN-FOND-A']], [$status, array_column($first['rows'] ?? [], 'document_no')], json_encode($first));
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount*2 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $gift]);
        $clock->sleep(J6ReceiptCandidates::SOURCE_CHECK_TTL);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([200, ['SYN-FOND-B']], [$status, array_column($second['rows'] ?? [], 'document_no')],
            'Další stránka téhož načtení otisk nepočítá, dokud ověření první stránky platí. ' . json_encode($second));
        [$status, $other] = $this->http('GET', $path, query: ['source_id' => $releaseId, 'claim_exemption' => 'false', 'source_check' => $second['source_check']]);
        self::assertSame(200, $status, 'Nové načtení téhož řádku s jinými fakty převezme ověření z tokenu. ' . json_encode($other));
        [$status, $body] = $this->http('GET', $path, query: $query);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Načtení bez tokenu ověřuje znovu.');
        $giftRow = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $gift))[0]['id'];
        [$status, $body] = $this->http('GET', $path, query: ['source_id' => $giftRow, 'source_check' => $second['source_check']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Token jiného řádku editoru se nepřevezme.');
        [$status, $body] = $this->http('GET', $path, query: $query + ['source_check' => 'poškozený']);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Neplatný token = nové ověření.');
        $clock->sleep(1);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $second['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null],
            'Kurzor po uplynutí platnosti ověření ověřuje znovu (počítá se od první stránky, ne od poslední).');
        [$status, $body] = $this->http('GET', $path, query: $query + ['source_check' => $second['source_check']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null],
            'Token z pozdější stránky nese čas ověření první stránky a po lhůtě od něj ověřuje znovu.');
    }

    /**
     * Převzaté ověření (kurzor v lhůtě) a řádek editoru, který podle dnešního deníku ve snímku chybí (zápis zúčtování
     * přesunutý za konec snímku): nabídka podklady ověří znovu a vrátí zastarání jako náhled, ne „řádek v konceptu není“.
     */
    public function testReceiptOfferRechecksSourcesBeforeRowNotFound(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($first));
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-12-31' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $release]);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    /**
     * Kurzor i token nabídky s plným seznamem řádků mimo snímek (id řádků do PHP_INT_MAX, nejdelší titul a všechna fakta)
     * se vejdou do query pod 8192 znaků i se zbytkem parametrů (J6HttpCursor a IIS maxQueryString).
     */
    public function testReceiptOfferCursorWithTheLargestSourceCheckFitsTheQueryLimit(): void
    {
        $cursors = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor::class);
        $title = str_repeat('a', 64);
        $facts = ['asset_purpose' => true, 'claim_exemption' => false, 'receipt' => ['regime' => 'out_of_scope']];
        $binding = ['actor_id' => PHP_INT_MAX, 'supplier_id' => PHP_INT_MAX, 'period_id' => PHP_INT_MAX, 'object_kind' => 'draft',
            'object_id' => PHP_INT_MAX, 'revision' => PHP_INT_MAX, 'kind' => 'receipt_candidates', 'source_input_hash' => str_repeat('f', 64),
            'limit' => 100, 'filter' => ['source_id' => 'line:' . PHP_INT_MAX, 'title' => $title, 'facts' => $facts]];
        $check = ['absent' => range(PHP_INT_MAX - J6ReceiptCandidates::SOURCE_CHECK_ABSENT_MAX + 1, PHP_INT_MAX), 'at' => PHP_INT_MAX];
        self::assertCount(J6ReceiptCandidates::SOURCE_CHECK_ABSENT_MAX, $check['absent']);
        $after = $cursors->encode($binding, ['check' => $check, 'offset' => PHP_INT_MAX]);
        $token = $cursors->encode(['kind' => 'receipt_source_check', 'source_id' => 'line:' . PHP_INT_MAX] + array_diff_key($binding, ['filter' => true, 'limit' => true, 'kind' => true]), $check);
        // Klient posílá buď kurzor další stránky, nebo token nového načtení (J6ReceiptPicker), ne obojí.
        $base = ['source_id' => 'line:' . PHP_INT_MAX, 'title' => $title, 'claim_exemption' => 'false', 'asset_purpose' => 'true',
            'receipt_regime' => 'out_of_scope', 'limit' => '100'];
        self::assertLessThan(8192, strlen(http_build_query($base + ['after' => $after])), 'Query nabídky s kurzorem.');
        self::assertLessThan(8192, strlen(http_build_query($base + ['source_check' => $token])), 'Query nabídky s tokenem ověření.');
        self::assertLessThanOrEqual(8192, strlen($after), 'J6HttpCursor přijme kurzor nejvýš 8192 znaků.');
    }

    /**
     * Čas ověření v kurzoru, který je v budoucnosti (hodiny serveru se vrátily), lhůtu nesplňuje: podklady se ověří znovu.
     */
    public function testReceiptOfferRechecksSourcesForACheckTimeInTheFuture(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $gift = $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount*2 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $gift]);
        $binding = ['actor_id' => $this->actor, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'object_kind' => 'draft',
            'object_id' => $draft['id'], 'revision' => $draft['revision_no'], 'kind' => 'receipt_candidates', 'source_input_hash' => $draft['source_input_hash'],
            'limit' => 1, 'filter' => ['source_id' => $releaseId, 'title' => 'gift', 'facts' => []]];
        $cursors = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor::class);
        $now = $clock->now()->getTimestamp();
        [$status] = $this->http('GET', $path, query: $query + ['after' => $cursors->encode($binding, ['check' => ['absent' => [], 'at' => $now], 'offset' => 0])]);
        self::assertSame(200, $status, 'Kurzor ověřený teď ověření převezme (kontrola vazby).');
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $cursors->encode($binding, ['check' => ['absent' => [], 'at' => $now + 60], 'offset' => 0])]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    /**
     * Počet otisků podkladů (R10): první načtení s rozhodnutím k řádku mimo snímek jeden, další stránka i nové načtení
     * s tokenem v lhůtě žádný, po lhůtě znovu jeden. Továrna otisku je obalená počítadlem (volání deleguje skutečné).
     */
    public function testReceiptOfferComputesTheSourceFingerprintOncePerCheckWindow(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $real = $this->container->get(J6CurrentProviderFactory::class);
        $fingerprints = 0;
        $factory = $this->createStub(J6CurrentProviderFactory::class);
        foreach (['create', 'header', 'page', 'rules', 'draftRules', 'outdated', 'revisionFingerprint'] as $method) {
            $factory->method($method)->willReturnCallback(static fn (mixed ...$arguments): mixed => $real->$method(...$arguments));
        }
        $factory->method('fingerprint')->willReturnCallback(static function (mixed ...$arguments) use ($real, &$fingerprints): mixed {
            ++$fingerprints;
            return $real->fingerprint(...$arguments);
        });
        $this->container->set(J6CurrentProviderFactory::class, $factory);
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->entry('2026-02-04', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-C', 'Syntetický dar na fond C');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        // Rozhodnutí k nezaúčtovanému debetu fondu: řádek ve snímku chybí i nad aktuálními podklady.
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description) VALUES(?,?,'2026-03-05','SYN-KONCEPT','manual','Syntetický nezaúčtovaný zápis')")
            ->execute([$this->supplier, $this->period]);
        $unposted = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,'debit','10.00')")
            ->execute([$this->supplier, $unposted, $this->accounts['911']]);
        $this->pdo->prepare('INSERT INTO nonprofit_tax_draft_decisions(supplier_id,draft_id,source_id,payload_json,record_hash) VALUES(?,?,?,?,?)')
            ->execute([$this->supplier, $draft['id'], 'line:' . (int) $this->pdo->lastInsertId(), json_encode(['title' => 'review', 'evidence' => 'Syntetické']), str_repeat('0', 64)]);
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        $fingerprints = 0;
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame([200, 1, 0], [$status, $fingerprints, $first['source_check_age']], 'První načtení: jeden otisk, i když řádek s rozhodnutím ve snímku chybí.');
        $clock->sleep(30);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        [$status2, $reload] = $this->http('GET', $path, query: ['source_id' => $releaseId, 'claim_exemption' => 'false', 'source_check' => $first['source_check']]);
        self::assertSame([200, 200, 1], [$status, $status2, $fingerprints], 'Další stránka a nové načtení s tokenem v lhůtě otisk nepočítají.');
        self::assertSame(30, $reload['source_check_age'], 'Převzaté ověření hlásí stáří od ověření, ne od posledního požadavku.');
        $clock->sleep(J6ReceiptCandidates::SOURCE_CHECK_TTL + 1);
        [$status] = $this->http('GET', $path, query: $query + ['after' => $second['after'] ?? $first['after']]);
        self::assertSame([200, 2], [$status, $fingerprints], 'Po lhůtě jeden otisk znovu.');
    }

    /**
     * Řádek s rozhodnutím, který ve snímku chybí i nad aktuálními podklady (rozhodnutí k nezaúčtovanému debetu fondu):
     * opakované ověření ho zapíše do ověření jako řádek mimo snímek, takže v lhůtě další ověření nespustí (jinak by každý
     * požadavek počítal otisk podkladů). Řádek, který chybí nově, ověří znovu.
     */
    public function testReceiptOfferRemembersRowsAbsentFromCurrentSources(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $gift = $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->entry('2026-02-04', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-C', 'Syntetický dar na fond C');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $other = $this->entry('2026-03-03', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT-2', 'Syntetické druhé zúčtování');
        $draft = $this->open()['draft'];
        $draftPath = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $draftPath . '/source');
        $rowOf = static fn (int $entry): string => array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $entry))[0]['id'];
        $path = $draftPath . '/receipt-candidates';
        $query = ['source_id' => $rowOf($release), 'title' => 'gift', 'limit' => '1'];
        $decide = function (string $sourceId) use ($draft): void {
            $this->pdo->prepare('INSERT INTO nonprofit_tax_draft_decisions(supplier_id,draft_id,source_id,payload_json,record_hash) VALUES(?,?,?,?,?)')
                ->execute([$this->supplier, $draft['id'], $sourceId, json_encode(['title' => 'review', 'evidence' => 'Syntetické']), str_repeat('0', 64)]);
        };
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($first));
        // Nezaúčtovaný debet fondu podklady nemění; rozhodnutí k němu ve snímku řádek nemá.
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description) VALUES(?,?,'2026-03-05','SYN-KONCEPT','manual','Syntetický nezaúčtovaný zápis')")
            ->execute([$this->supplier, $this->period]);
        $unposted = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,'debit','10.00')")
            ->execute([$this->supplier, $unposted, $this->accounts['911']]);
        $decide('line:' . (int) $this->pdo->lastInsertId());
        $clock->sleep(30);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame(200, $status, 'Opakované ověření aktuálního konceptu projde. ' . json_encode($second));
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount*2 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $gift]);
        [$status, $third] = $this->http('GET', $path, query: $query + ['after' => $second['after']]);
        self::assertSame(200, $status, 'Řádek ověřeně mimo snímek další ověření v lhůtě nespustí. ' . json_encode($third));
        [$status, $body] = $this->http('GET', $path, query: $query + ['source_check' => $second['source_check']]);
        self::assertSame(200, $status, 'Token nese řádky mimo snímek stejně jako kurzor. ' . json_encode($body));
        // Nově chybějící řádek s rozhodnutím (zúčtování posunuté za konec snímku) ověří znovu.
        $decide($rowOf($other));
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-12-31' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $other]);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $second['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    /**
     * Převzaté ověření a jiné čerpání téhož přijetí s rozhodnutím v konceptu, jehož řádek podle dnešního deníku ve snímku
     * chybí: nabídka ho tiše nevynechá (nadhodnotila by zůstatek přijetí), ale ověří podklady znovu. Token z revize před
     * uložením rozhodnutí se nepřevezme.
     */
    public function testReceiptOfferRechecksSourcesWhenAnotherDrawdownOfTheReceiptIsMissing(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $gift = $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $other = $this->entry('2026-03-03', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT-2', 'Syntetické druhé zúčtování');
        $draft = $this->open()['draft'];
        $draftPath = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $draftPath . '/source');
        $rowOf = static fn (int $entry): string => array_values(array_filter($source['rows'],
            static fn (array $row): bool => $row['entry_id'] === $entry))[0]['id'];
        $path = $draftPath . '/receipt-candidates';
        $query = ['source_id' => $rowOf($release), 'title' => 'gift', 'limit' => '1'];
        [$status, $before] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($before));
        [$status, $patched] = $this->http('PATCH', $draftPath . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $rowOf($other), 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $first] = $this->http('GET', $path, query: $query + ['source_check' => $before['source_check']]);
        self::assertSame(200, $status, json_encode($first));
        // Změna částky (nic ve snímku nechybí): token této revize ověření převezme, token revize před uložením ne.
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount*2 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $gift]);
        [$status, $body] = $this->http('GET', $path, query: $query + ['source_check' => $first['source_check']]);
        self::assertSame(200, $status, 'Token téže revize v lhůtě. ' . json_encode($body));
        [$status, $body] = $this->http('GET', $path, query: $query + ['source_check' => $before['source_check']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Token starší revize se nepřevezme.');
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-12-31' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $other]);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null],
            'Chybějící čerpání téhož přijetí při převzatém ověření ověří podklady znovu. ' . json_encode($body));
    }

    /**
     * Rozhodnutí: řádek editoru, jehož zápis se v lhůtě posune uvnitř rozsahu téhož chunku snímku, se najde se starými
     * údaji snímku a podklady se znovu neověří (jako změna částky); po lhůtě ověří znovu.
     */
    public function testReceiptOfferKeepsTheSnapshotRowMovedWithinItsChunkDuringTheCheckWindow(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $this->entry('2026-04-02', [['221', 'debit', false], ['602', 'credit', false]], 'manual', null, 'SYN-KONEC', 'Syntetický pozdější výnos');
        $draft = $this->open()['draft'];
        [, $source] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/source');
        $releaseId = array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $release))[0]['id'];
        $path = $this->base() . '/drafts/' . $draft['id'] . '/receipt-candidates';
        $query = ['source_id' => $releaseId, 'title' => 'gift', 'limit' => '1'];
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($first));
        $this->pdo->prepare("UPDATE journal_entries SET entry_date='2026-03-15' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $release]);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame(200, $status, 'Řádek uvnitř rozsahu chunku se v lhůtě najde se staršími údaji snímku. ' . json_encode($second));
        $clock->sleep(J6ReceiptCandidates::SOURCE_CHECK_TTL + 1);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Po lhůtě ověří znovu.');
    }

    /**
     * Rozhodnutí: čerpání téhož přijetí, které v lhůtě z deníku úplně zmizí (debet přeúčtovaný mimo účet fondu), nabídka
     * nehledá a do lhůty ho nevidí stejně jako změnu částky; po lhůtě ověří znovu a náhled ho ohlásí vždy.
     */
    public function testReceiptOfferDoesNotSeeADrawdownLeavingTheFundWithinTheCheckWindow(): void
    {
        $clock = new \Symfony\Component\Clock\MockClock('2026-12-14 10:00:00');
        $this->container->set(\Psr\Clock\ClockInterface::class, $clock);
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-A', 'Syntetický dar na fond A');
        $this->entry('2026-02-03', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-B', 'Syntetický dar na fond B');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT', 'Syntetické zúčtování fondu');
        $other = $this->entry('2026-03-03', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT-2', 'Syntetické druhé zúčtování');
        $draft = $this->open()['draft'];
        $draftPath = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $draftPath . '/source');
        $rowOf = static fn (int $entry): string => array_values(array_filter($source['rows'], static fn (array $row): bool => $row['entry_id'] === $entry))[0]['id'];
        [$status] = $this->http('PATCH', $draftPath . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $rowOf($other), 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status);
        $path = $draftPath . '/receipt-candidates';
        $query = ['source_id' => $rowOf($release), 'title' => 'gift', 'limit' => '1'];
        [$status, $first] = $this->http('GET', $path, query: $query);
        self::assertSame(200, $status, json_encode($first));
        $this->pdo->prepare("UPDATE journal_entry_lines l JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.account_code='221'
            SET l.account_id=a.id WHERE l.supplier_id=? AND l.entry_id=? AND l.side='debit'")->execute([$this->supplier, $other]);
        [$status, $second] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame(200, $status, 'V lhůtě nabídka zmizelé čerpání nehledá. ' . json_encode($second));
        $clock->sleep(J6ReceiptCandidates::SOURCE_CHECK_TTL + 1);
        [$status, $body] = $this->http('GET', $path, query: $query + ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], 'Po lhůtě ověří znovu.');
    }

    /**
     * Token jedná na interních routách plochy jako relace jen se `system_write`; kontext deníku (doklad, popis,
     * protistrana) ale nedostane: stránky podkladu mají `entries` prázdné, kolekce `lines` prázdné a nabídka přijetí
     * údaje zápisu null. Řádky jsou stejné jako u relace. Strop stránky podkladu je 100 (101 je 400).
     */
    public function testSystemWriteTokenGetsWorkspacePagesWithoutJournalContext(): void
    {
        $cost = $this->entry('2026-01-20', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-N-T', 'Syntetický náklad tokenu');
        $assessment = $this->confirmed();
        $this->entry('2026-02-02', [['221', 'debit', false], ['911', 'credit', false]], 'manual', null, 'SYN-FOND-T', 'Syntetický dar na fond');
        $this->fundReleaseAccount();
        $release = $this->entry('2026-03-02', [['911', 'debit', false], ['648', 'credit', true]], 'manual', null, 'SYN-ZUCT-T', 'Syntetické zúčtování fondu');
        $draft = $this->open()['draft'];
        $draftPath = $this->base() . '/drafts/' . $draft['id'];
        // Koncept potvrzeného posouzení nese starý podklad; obnoví se na aktuální deník.
        [$status, $reset] = $this->http('POST', $draftPath . '/reset', ['expected_revision' => $draft['revision_no'],
            'profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($reset));
        $draft = $reset['draft'];
        [, $source] = $this->http('GET', $draftPath . '/source');
        $ids = array_column($source['rows'], 'id', 'entry_id');
        [$status, $patched] = $this->http('PATCH', $draftPath . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $ids[$cost], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status, json_encode($patched));
        $token = ['scope' => 'read_write', 'system_write' => true];
        $routes = [
            [$draftPath . '/source', [], 'entries'],
            [$this->base() . '/assessments/' . $assessment . '/source', [], 'entries'],
            [$draftPath . '/decisions', [], 'lines'],
        ];
        foreach ($routes as [$path, $query, $context]) {
            [$status, $session] = $this->http('GET', $path, query: $query);
            self::assertSame(200, $status, $path . ' ' . json_encode($session));
            self::assertNotSame([], $session[$context], 'Relace dostane kontext deníku: ' . $path);
            [$status, $bearer] = $this->http('GET', $path, query: $query, auth: 'bearer', token: $token);
            self::assertSame(200, $status, $path . ' ' . json_encode($bearer));
            self::assertSame([], $bearer[$context], 'Token kontext deníku nedostane: ' . $path);
            self::assertSame($session['rows'], $bearer['rows'], $path);
            [$status] = $this->http('GET', $path, query: $query, auth: 'bearer', token: ['scope' => 'read_write']);
            self::assertSame(403, $status, 'Token bez system_write na interní routu nesmí: ' . $path);
        }
        $candidates = $draftPath . '/receipt-candidates';
        $query = ['source_id' => $ids[$release], 'title' => 'gift'];
        [$status, $session] = $this->http('GET', $candidates, query: $query);
        self::assertSame(200, $status, json_encode($session));
        self::assertSame(['SYN-FOND-T'], array_column($session['rows'], 'document_no'));
        [$status, $bearer] = $this->http('GET', $candidates, query: $query, auth: 'bearer', token: $token);
        self::assertSame(200, $status, json_encode($bearer));
        $journal = ['entry_id', 'document_no', 'description', 'partner'];
        self::assertSame([array_fill_keys($journal, null)], array_map(static fn (array $row): array => array_intersect_key($row, array_flip($journal)), $bearer['rows']));
        self::assertSame(array_map(static fn (array $row): array => array_diff_key($row, array_flip($journal)), $session['rows']),
            array_map(static fn (array $row): array => array_diff_key($row, array_flip($journal)), $bearer['rows']), 'Ostatní údaje kandidáta jsou stejné.');

        foreach ([$draftPath . '/source', $this->base() . '/assessments/' . $assessment . '/source'] as $path) {
            [$status] = $this->http('GET', $path, query: ['limit' => '100']);
            self::assertSame(200, $status, $path);
            [$status, $body] = $this->http('GET', $path, query: ['limit' => '101']);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], $path);
        }
    }

    /** Kurzor podkladu ve starém tvaru (samostatné stránkování zjištění, `finding_offset`) interní stránky odmítnou. */
    public function testLegacySourceCursorWithFindingOffsetIsRejected(): void
    {
        $this->entry('2026-04-01', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-C-1', 'Syntetický náklad 1');
        $this->entry('2026-04-02', [['518', 'debit', true], ['221', 'credit', false]], 'manual', null, 'SYN-C-2', 'Syntetický náklad 2');
        $assessment = $this->confirmed();
        // Veřejná zmrazená stránka dál stránkuje zjištění zvlášť; její kurzor má tutéž vazbu jako interní podklad posouzení.
        [$status, $public] = $this->http('GET', '/nonprofit-tax-assessments/' . $assessment . '/source', query: ['limit' => '1']);
        self::assertSame(200, $status, json_encode($public));
        self::assertNotNull($public['after']);
        [$status, $body] = $this->http('GET', $this->base() . '/assessments/' . $assessment . '/source', query: ['limit' => '1', 'after' => $public['after']]);
        self::assertSame(400, $status, json_encode($body));

        $draft = $this->open()['draft'];
        $binding = ['actor_id' => $this->actor, 'supplier_id' => $this->supplier, 'period_id' => $this->period, 'object_kind' => 'draft',
            'object_id' => $draft['id'], 'kind' => 'source', 'source_input_hash' => $draft['source_input_hash'], 'limit' => 1];
        $cursors = $this->container->get(\MyInvoice\Service\Tax\Nonprofit\Authoritative\J6HttpCursor::class);
        $path = $this->base() . '/drafts/' . $draft['id'] . '/source';
        [$status, $page] = $this->http('GET', $path, query: ['limit' => '1', 'after' => $cursors->encode($binding, ['after_ordinal' => -1, 'row_offset' => 1])]);
        self::assertSame(200, $status, 'Vazba kurzoru v testu odpovídá trase: ' . json_encode($page));
        [$status, $body] = $this->http('GET', $path, query: ['limit' => '1', 'after' => $cursors->encode($binding, ['after_ordinal' => -1, 'row_offset' => 1, 'finding_offset' => 0])]);
        self::assertSame(400, $status, json_encode($body));
        foreach (['decisions', 'funding-pools', 'funding-links', 'funding-pools/revenue/line:900000001/members'] as $collection) {
            [$status] = $this->http('GET', $this->base() . '/drafts/' . $draft['id'] . '/' . $collection, query: ['limit' => '101']);
            self::assertSame(400, $status, $collection . ' má strop 100 záznamů.');
        }
    }

    /** @return list<array<string,mixed>> všechny řádky podkladů po stránkách s daným filtrem */
    private function walk(string $path, array $query): array
    {
        $rows = [];
        $after = null;
        $pages = 0;
        do {
            [$status, $page] = $this->http('GET', $path, query: $query + ['limit' => '100'] + ($after === null ? [] : ['after' => $after]));
            self::assertSame(200, $status, json_encode($page));
            self::assertLessThanOrEqual(100, count($page['rows']));
            array_push($rows, ...$page['rows']);
            $after = $page['after'];
            self::assertLessThan(100, ++$pages);
        } while ($after !== null);
        return $rows;
    }

    /**
     * Zápisy hromadně (výsledkový řádek s osami + protiřádek 221), aby podklad měl více chunků.
     *
     * @param callable(int):array{0:string,1:int} $shape účet a druh činnosti podle pořadí zápisu
     */
    private function bulk(int $count, callable $shape): void
    {
        foreach (array_chunk(range(0, $count - 1), 250) as $chunk) {
            $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at) VALUES '
                . implode(',', array_fill(0, count($chunk), "(?,?,'2026-05-01',?,'manual','Syntetická operace',NOW())")))
                ->execute(array_merge(...array_map(fn (int $index): array => [$this->supplier, $this->period, 'SYN-B-' . $index], $chunk)));
            $first = (int) $this->pdo->lastInsertId();
            $lines = $dimensions = [];
            foreach ($chunk as $position => $index) {
                [$account] = $shape($index);
                $side = $account === '602' ? 'credit' : 'debit';
                array_push($lines, $this->supplier, $first + $position, 1, $this->accounts[$account], $side, '10.00');
                array_push($lines, $this->supplier, $first + $position, 2, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit', '10.00');
            }
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES '
                . implode(',', array_fill(0, count($chunk) * 2, '(?,?,?,?,?,?)')))->execute($lines);
            $stmt = $this->pdo->prepare('SELECT entry_id, id FROM journal_entry_lines WHERE supplier_id=? AND line_no=1 AND entry_id BETWEEN ? AND ?');
            $stmt->execute([$this->supplier, $first, $first + count($chunk) - 1]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $entry => $line) {
                [, $kind] = $shape($chunk[(int) $entry - $first]);
                foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $kind,
                    'tax_regime' => $this->catalog['tax_regime']['values']['out_of_scope']] as $axis => $value) {
                    array_push($dimensions, $this->supplier, (int) $line, $this->catalog[$axis]['id'], $value);
                }
            }
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES '
                . implode(',', array_fill(0, intdiv(count($dimensions), 4), "(?,?,?,?,'explicit')")))->execute($dimensions);
        }
    }

    /** @return array{0:int,1:int,2:array<string,mixed>,3:int,4:array<string,int>} firma, období, katalog dimenzí, druh činnosti, účty */
    private function company(string $kindCode, string $kindName): array
    {
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$supplier]);
        $period = (new AccountingPeriodRepository($this->db))->create($supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")->execute([$supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($supplier, '2026-01-01');
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$catalog['activity_kind']['id'], $supplier, $kindCode, $kindName]);
        $kind = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('221','501','518','602','682','911')");
        $stmt->execute([$supplier]);
        $accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(6, $accounts);
        return [$supplier, $period, $catalog, $kind, $accounts];
    }

    private function firstPeriod(int $supplier): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM accounting_periods WHERE supplier_id=? ORDER BY id LIMIT 1');
        $stmt->execute([$supplier]);
        return (int) $stmt->fetchColumn();
    }

    private function bankTransaction(string $counterparty): int
    {
        $this->pdo->prepare("INSERT INTO bank_statements(supplier_id,file_name,file_hash,account_number,statement_date) VALUES(?,'syn.gpc',?,'1000000005/0100','2026-03-31')")
            ->execute([$this->supplier, hash('sha256', 'j6-context-' . $this->supplier)]);
        $statement = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO bank_transactions(statement_id,posted_at,amount,counterparty_name) VALUES(?,'2026-03-02',100,?)")->execute([$statement, $counterparty]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Zaúčtovaný zápis; řádek s třetím prvkem true nese všechny tři osy daňového posouzení (hlavní činnost,
     * syntetický druh, režim daně – výchozí mimo předmět), takže je podklad úplný.
     *
     * @param list<array{0:string,1:string,2:bool}> $lines
     */
    /** Účet 648 (zúčtování fondů) z účtového rozvrhu firmy pro řádek zúčtování z fondu. */
    private function fundReleaseAccount(): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM chart_of_accounts WHERE supplier_id=? AND account_code='648'");
        $stmt->execute([$this->supplier]);
        $this->accounts['648'] = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $this->accounts['648']);
    }

    private function entry(string $date, array $lines, string $sourceType, ?int $sourceId, string $documentNo, string $description, string $amount = '100.00', string $regime = 'out_of_scope'): int
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,source_id,description,posted_at) VALUES(?,?,?,?,?,?,?,NOW())')
            ->execute([$this->supplier, $this->period, $date, $documentNo, $sourceType, $sourceId, $description]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ($lines as $number => [$account, $side, $axes]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $number + 1, $this->accounts[$account], $side, $amount]);
            if (!$axes) continue;
            $line = (int) $this->pdo->lastInsertId();
            foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
                'tax_regime' => $this->catalog['tax_regime']['values'][$regime]] as $axis => $value) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                    ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
            }
        }
        return $entry;
    }

    private function confirmed(): int
    {
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $source] = $this->http('GET', $path . '/source');
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => array_map(static fn (array $row): array => ['source_id' => $row['id'], 'payload' => ['title' => 'nonbusiness_cost',
                'evidence' => 'Syntetický náklad hlavní činnosti', 'legal_basis' => 'zdp_24_1', 'deductible_cents' => 0]], $source['rows'])]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]]);
        self::assertSame(200, $status, json_encode($patched));
        $draft = $patched['draft'];
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $draft['revision_no']]);
        self::assertSame(200, $status, json_encode($preview));
        $this->previewTokens[] = $preview['preview_token'];
        [$status, $confirmed] = $this->http('POST', $path . '/confirm', ['expected_revision' => $draft['revision_no'], 'expected_assessment_id' => null,
            'reason' => 'Syntetické potvrzení', 'idempotency_key' => 'synthetic-context-confirm-' . $this->supplier]);
        self::assertSame(200, $status, json_encode($confirmed));
        return (int) $confirmed['assessment_id'];
    }

    /** @return array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>} první chunk snímku konceptu přímo z úložiště */
    private function chunk(int $manifestId): array
    {
        $chunks = $this->container->get(NonprofitTaxSnapshotManifestRepository::class)->chunkPage($this->supplier, $manifestId, -1, 1);
        return json_decode($chunks[0]['payload_json'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** Zápisy 518/221 bez dimenzí: každý výsledkový řádek nese zjištění chybějících os. */
    private function bulkWithoutAxes(int $count): void
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at) VALUES '
            . implode(',', array_fill(0, $count, "(?,?,'2026-05-01',?,'manual','Syntetická operace bez os',NOW())")))
            ->execute(array_merge(...array_map(fn (int $index): array => [$this->supplier, $this->period, 'SYN-F-' . $index], range(0, $count - 1))));
        $first = (int) $this->pdo->lastInsertId();
        $lines = [];
        for ($index = 0; $index < $count; ++$index) {
            array_push($lines, $this->supplier, $first + $index, 1, $this->accounts['518'], 'debit', '10.00');
            array_push($lines, $this->supplier, $first + $index, 2, $this->accounts['221'], 'credit', '10.00');
        }
        $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES '
            . implode(',', array_fill(0, $count * 2, '(?,?,?,?,?,?)')))->execute($lines);
    }

    /** @return list<array<string,mixed>> řádky prvního chunku snímku konceptu přímo z úložiště */
    private function chunkRows(int $manifestId): array
    {
        $chunks = $this->container->get(NonprofitTaxSnapshotManifestRepository::class)->chunkPage($this->supplier, $manifestId, -1, 1);
        return json_decode($chunks[0]['payload_json'], true, flags: JSON_THROW_ON_ERROR)['rows'];
    }

    private function selects(callable $work): int
    {
        $count = fn (): int => (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
        $before = $count();
        $work();
        return $count() - $before;
    }

    private function base(): string { return '/periods/' . $this->period . '/nonprofit-tax'; }

    private function open(?string $base = null): array
    {
        [$status, $body] = $this->http('POST', ($base ?? $this->base()) . '/draft', ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
        return $body;
    }

    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null, array $query = [], array $token = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withQueryParams($query)->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, $token === [] ? null : $token)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-j6-context-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 context', 'staff', true,
                $permissions ?? ['accounting' => 1, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-j6-context-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
