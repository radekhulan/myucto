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
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6PreviewCache;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Náhled J6 (`POST …/drafts/{id}/preview`) a chyby řádku: nedoložený druh činnosti i jiné neúplné rozhodnutí
 * vrací 422 se `source_id` řádku, ne chybu serveru. Syntetický úzký VPP, rok 2026.
 */
final class J6PreviewActivityKindHttpTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private \Slim\App $app;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $kind;
    private array $catalog;
    private array $accounts = [];
    private array $previewTokens = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry' WHERE id=?")->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2026-01-01','cz_504')")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier, '2026-01-01');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Syntetický druh činnosti']);
        $this->kind = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('221','518')");
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(2, $this->accounts, 'Osnova 504 musí mít účty 221 a 518.');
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

    /**
     * Řádek s druhem činnosti, který koncept v `activities` nedokládá, je chyba řádku (dřív 500 z pracovního
     * úložiště). Po doložení druhu přes PATCH activities stejný koncept náhledem projde, takže 422 opravdu
     * způsobilo chybějící doložení, ne jiná vada dat.
     */
    public function testUndocumentedActivityKindIsRowErrorAndDocumentingItLetsPreviewPass(): void
    {
        $line = $this->post('100.00');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $rows = $this->sourceRows($path);
        self::assertSame(['line:' . $line], array_keys($rows));
        $revision = $this->decide($path, $draft['revision_no'], ['line:' . $line => $this->cost()]);

        [$status, $body] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(422, $status, json_encode($body));
        self::assertSame(['nonprofit_tax_facts_incomplete', 'Druh činnosti řádku nemá v konceptu doložení.', 'line:' . $line, 'activity_kind_id'],
            [$body['error']['code'], $body['error']['message'], $body['error']['source_id'] ?? null, $body['error']['field'] ?? null]);

        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $revision,
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetické doložení druhu činnosti']]], 'deletes' => []]);
        self::assertSame(200, $status, json_encode($patched));
        $result = $this->preview($path, $patched['draft']['revision_no']);
        self::assertContains('line:' . $line, array_keys($result));
    }

    /** Jiné neúplné rozhodnutí řádku (prázdný průkazný podklad) vrací náhled i potvrzení se `source_id` toho řádku a polem. */
    public function testIncompleteDecisionPreviewAndConfirmNameTheSourceRow(): void
    {
        $line = $this->post('100.00');
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->decide($path, $draft['revision_no'], ['line:' . $line => ['evidence' => ''] + $this->cost()]);

        [$status, $body] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(422, $status, json_encode($body));
        self::assertSame(['nonprofit_tax_facts_incomplete', 'Chybí průkazný podklad rozhodnutí.', 'line:' . $line, 'evidence'],
            [$body['error']['code'], $body['error']['message'], $body['error']['source_id'] ?? null, $body['error']['field'] ?? null]);
        // Potvrzení počítá jinou cestou (zmrazený snímek v transakci) a musí vrátit tutéž chybu řádku bez zápisu.
        [$status, $body] = $this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => null,
            'reason' => 'Synthetic confirmation', 'idempotency_key' => 'synthetic-row-error-' . $this->supplier]);
        self::assertSame(422, $status, json_encode($body));
        self::assertSame(['nonprofit_tax_facts_incomplete', 'line:' . $line], [$body['error']['code'], $body['error']['source_id'] ?? null]);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM nonprofit_tax_assessments WHERE supplier_id=? AND period_id=?');
        $stmt->execute([$this->supplier, $this->period]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    private function base(): string { return '/periods/' . $this->period . '/nonprofit-tax'; }

    private function open(): array
    {
        [$status, $body] = $this->http('POST', $this->base() . '/draft', ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
        return $body;
    }

    /** Rozhodnutí o nákladu mimo roční test činnosti (titul `cost` = režim `subject`). */
    private function cost(): array
    {
        return ['title' => 'cost', 'evidence' => 'Syntetický doklad', 'legal_basis' => 'Syntetický § 24', 'deductible_cents' => 0];
    }

    /** @param array<string,array> $payloads rozhodnutí podle `source_id`; vrací novou revizi konceptu */
    private function decide(string $path, int $revision, array $payloads): int
    {
        $upserts = [];
        foreach ($payloads as $id => $payload) $upserts[] = ['source_id' => $id, 'payload' => $payload];
        [$status, $body] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $revision, 'upserts' => $upserts, 'deletes' => []]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft']['revision_no'];
    }

    /** @return array<string,array> řádky podkladů konceptu podle `id` */
    private function sourceRows(string $path): array
    {
        $rows = [];
        $cursor = null;
        do {
            [$status, $page] = $this->http('GET', $path . '/source', query: $cursor === null ? [] : ['after' => $cursor]);
            self::assertSame(200, $status, json_encode($page));
            foreach ($page['rows'] as $row) $rows[$row['id']] = $row;
            $cursor = $page['after'];
        } while ($cursor !== null);
        return $rows;
    }

    /** Náhled projde; vrací řádky výsledku podle `id`. */
    private function preview(string $path, int $revision): array
    {
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(200, $status, json_encode($preview));
        $this->previewTokens[] = $preview['preview_token'];
        [$status, $page] = $this->http('GET', $path . '/previews/' . $preview['preview_token'] . '/result');
        self::assertSame(200, $status, json_encode($page));
        return array_column($page['rows'], null, 'id');
    }

    /** Zaúčtovaný náklad 518 proti 221; řádek 518 s dimenzemi (hlavní činnost, druh, předmět daně). */
    private function post(string $amount): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type) VALUES(?,?,'2026-06-01','manual')")
            ->execute([$this->supplier, $this->period]);
        $entry = (int) $this->pdo->lastInsertId();
        $line = 0;
        foreach ([['518', 'debit'], ['221', 'credit']] as $no => [$account, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $no, $this->accounts[$account], $side, $amount]);
            if ($no !== 0) continue;
            $line = (int) $this->pdo->lastInsertId();
            foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
                'tax_regime' => $this->catalog['tax_regime']['values']['subject']] as $axis => $value) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                    ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
            }
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
        return $line;
    }

    private function http(string $method, string $path, array $body = [], array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, new \Slim\Psr7\Uri('', '', null, '/api/accounting' . $path))
            ->withParsedBody($body)->withQueryParams($query)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-j6-activity-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(123, 'Synthetic J6', 'staff', true,
                ['accounting' => 1, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-j6-activity-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
