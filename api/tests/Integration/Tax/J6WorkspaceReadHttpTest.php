<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxSnapshotManifestRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\DraftJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CurrentProviderFactory;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourcePageContext;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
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

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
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
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('221','501','518','602')");
        $stmt->execute([$supplier]);
        $accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(4, $accounts);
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

    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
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
