<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\I18n\Locale;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Security\RoutePermissionMap;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftQueryService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftContext;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6DraftSourceStaleness;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6GroupTemplateCheck;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFilterScan;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupScan;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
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
 * Souhrn skupin, seznam řádků skupiny a ověření šablony skupiny konceptu J6 přes HTTP (#402 bod 6): parita s podkladem
 * a s náhledem, stav rozhodnutí, kurzor vázaný na revizi a skupinu, oprávnění a počet dotazů na chunk. Syntetický spolek,
 * rok 2026.
 */
final class J6SourceGroupsHttpTest extends TestCase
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
    private int $camp;
    private array $accounts;

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        [$this->supplier, $this->period, $this->catalog, $this->kind, $this->accounts] = $this->company('SPORT', 'Syntetický druh sport');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'TABOR', 'Syntetický tábor']);
        $this->camp = (int) $this->pdo->lastInsertId();
        $this->boot();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /**
     * 1300 zápisů ve třech chuncích: součet řádků skupin = podklad, seznam řádků každé skupiny = počet ze souhrnu
     * a sjednocení seznamů = všechny řádky podkladu. Rozhodnuté řádky: počet, tituly, kohorty, otisk v seznamu
     * a `undecided=1` = řádky − rozhodnuté.
     */
    public function testSummaryRowListsAndDecisionStateAgreeWithTheSource(): void
    {
        $this->bulk(1300, fn (int $index): array => [$index % 2 === 0 ? '602' : '501', $index % 5 === 0 ? $this->camp : $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [, $summary] = $this->http('GET', $path . '/source-summary');
        self::assertGreaterThanOrEqual(3, $summary['chunk_count']);
        $source = $this->walkSource($path);
        self::assertCount(1300, $source);

        $groups = $this->summary($path);
        self::assertSame(1300, array_sum(array_column($groups, 'rows')));
        self::assertSame(array_sum(array_column($source, 'amount_cents')), array_sum(array_column($groups, 'amount_cents')));
        $sportCost = 'expense|' . $this->accounts['501'] . '|main|' . $this->kind . '|out_of_scope';
        $campRevenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->camp . '|out_of_scope';
        $expected = [$campRevenue, $sportCost, 'expense|' . $this->accounts['501'] . '|main|' . $this->camp . '|out_of_scope',
            'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope'];
        $keys = array_keys($groups);
        sort($expected, SORT_STRING);
        sort($keys, SORT_STRING);
        self::assertSame($expected, $keys, 'Čtyři skupiny: účet × druh činnosti.');
        self::assertSame([520, 520, 0, '501'], [$groups[$sportCost]['rows'], $groups[$sportCost]['writable'], $groups[$sportCost]['decided'],
            $groups[$sportCost]['account_code']]);
        $all = [];
        foreach ($groups as $key => $group) {
            $rows = $this->rows($path, $key, false);
            self::assertCount($group['rows'], $rows, $key);
            foreach ($rows as $row) $all[] = $row['source_id'];
        }
        sort($all);
        $ids = array_column($source, 'id');
        sort($ids);
        self::assertSame($ids, $all, 'Sjednocení seznamů skupin = celý podklad.');

        $sportCostIds = array_column(array_filter($source, fn (array $row): bool => $row['kind'] === 'expense' && $row['activity_kind_id'] === $this->kind), 'id');
        $decided = [$sportCostIds[0], $sportCostIds[300], $sportCostIds[519]];
        [$status, $patched] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $decided[0], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']],
                ['source_id' => $decided[1], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí', 'cohort' => 'member']],
                ['source_id' => $decided[2], 'payload' => ['title' => 'nonbusiness_cost', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status, json_encode($patched));
        [$status, $patched] = $this->http('PATCH', $path . '/activities', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost',
                'cohorts' => ['public' => 'Syntetický veřejný ceník', 'member' => 'Syntetický členský ceník']]]]]);
        self::assertSame(200, $status, json_encode($patched));
        // Koncept jiného uživatele téže firmy s rozhodnutím na jiném řádku stav tohoto konceptu nemění.
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role) VALUES (?, 'x', 'Syntetický uživatel', 'accountant')")
            ->execute(['j6-groups-' . $this->supplier . '@example.invalid']);
        $main = $this->actor;
        $this->actor = (int) $this->pdo->lastInsertId();
        $foreign = $this->open()['draft'];
        [$status] = $this->http('PATCH', $this->base() . '/drafts/' . $foreign['id'] . '/decisions', ['expected_revision' => $foreign['revision_no'],
            'deletes' => [], 'upserts' => [['source_id' => $sportCostIds[1], 'payload' => ['title' => 'review', 'evidence' => 'Cizí koncept']]]]);
        self::assertSame(200, $status);
        $statuses = [$this->http('GET', $path . '/source-groups')[0], $this->http('GET', $path . '/source-groups/rows', query: ['group' => $sportCost])[0],
            $this->check($path, $patched['draft']['revision_no'], $sportCost, ['title' => 'review', 'evidence' => 'Cizí'], 'full', [$sportCostIds[2]])[0]];
        self::assertSame([404, 404, 404], $statuses, 'Koncept jiného uživatele se nečte ani neověřuje.');
        $this->actor = $main;

        $groups = $this->summary($path);
        self::assertSame([520, 3, 517, ['nonbusiness_cost' => 1, 'review' => 2], ['member' => 1]], [$groups[$sportCost]['rows'], $groups[$sportCost]['decided'],
            $groups[$sportCost]['writable'], $groups[$sportCost]['titles'], $groups[$sportCost]['cohorts']]);
        self::assertSame(0, $groups[$campRevenue]['decided']);
        [, $part] = $this->http('GET', $path . '/source-groups');
        self::assertSame([$this->kind => ['member', 'public']], $part['declared_cohorts'], 'Doložené kohorty druhu činnosti, seřazené.');
        self::assertSame($patched['draft']['revision_no'], $part['revision']);

        $listed = array_column($this->rows($path, $sportCost, false), 'decision_hash', 'source_id');
        $stmt = $this->pdo->prepare('SELECT source_id, record_hash FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? ORDER BY source_id');
        $stmt->execute([$this->supplier, $draft['id']]);
        $hashes = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        // Seznam řádků jde v pořadí podkladu, SQL řadí `source_id` jako řetězec: porovnává se obsah mapy, ne pořadí.
        $listedHashes = array_filter($listed, static fn (?string $hash): bool => $hash !== null);
        ksort($hashes);
        ksort($listedHashes);
        self::assertSame($hashes, $listedHashes);
        $undecided = array_column($this->rows($path, $sportCost, true), 'source_id');
        self::assertCount(517, $undecided);
        self::assertSame([], array_intersect($decided, $undecided));

        // Kohorta s číselným názvem: mapa kohort zůstane v JSON objektem (seznam by klient zahodil jako prázdnou mapu).
        $campRow = array_values(array_filter($source, fn (array $row): bool => $row['kind'] === 'revenue' && $row['activity_kind_id'] === $this->camp))[0]['id'];
        [$status, $numbered] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $patched['draft']['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $campRow, 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí', 'cohort' => '0']]]]);
        self::assertSame(200, $status, json_encode($numbered));
        $raw = [];
        $after = null;
        do {
            [, $part, $body] = $this->http('GET', $path . '/source-groups', query: $after === null ? [] : ['after' => $after]);
            foreach (json_decode($body, false, 512, JSON_THROW_ON_ERROR)->groups as $group) $raw[$group->key] = $group;
            $after = $part['after'];
        } while ($after !== null);
        self::assertEquals((object) ['0' => 1], $raw[$campRevenue]->cohorts);
        self::assertInstanceOf(\stdClass::class, $raw[$sportCost]->exceptions, 'Prázdná mapa je objekt.');
    }

    /**
     * Kurzor souhrnu i seznamu patří k revizi konceptu (uložení rozhodnutí mezi voláními → 409, souhrn znovu); kurzor
     * seznamu jiné skupiny nebo volby `undecided` je chybný požadavek (400). Neplatný klíč 400, cizí firma 404.
     */
    public function testCursorsAreBoundToTheRevisionAndTheGroup(): void
    {
        $this->container->set(J6SourceGroupScan::class, new J6SourceGroupScan($this->db, 1, 100));
        $this->boot();
        $this->bulk(1300, fn (int $index): array => [$index % 2 === 0 ? '602' : '501', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [$status, $first] = $this->http('GET', $path . '/source-groups');
        self::assertSame(200, $status, json_encode($first));
        self::assertNotNull($first['after'], 'Rozpočet jednoho chunku vrací kurzor.');
        $cost = 'expense|' . $this->accounts['501'] . '|main|' . $this->kind . '|out_of_scope';
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        [$status, $rows] = $this->http('GET', $path . '/source-groups/rows', query: ['group' => $cost, 'undecided' => '1']);
        self::assertSame([200, 100], [$status, count($rows['rows'])], json_encode($rows));
        self::assertNotNull($rows['after']);
        foreach ([['group' => $revenue, 'undecided' => '1'], ['group' => $cost], ['group' => $cost, 'undecided' => '0']] as $other) {
            [$status, $body] = $this->http('GET', $path . '/source-groups/rows', query: $other + ['after' => $rows['after']]);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code']], json_encode($other));
        }
        [$status] = $this->http('GET', $path . '/source-groups/rows', query: ['group' => $cost, 'after' => $first['after']]);
        self::assertSame(409, $status, 'Kurzor souhrnu není kurzorem seznamu (jiný druh = zastaralý kurzor, jako u ostatních kurzorů plochy).');
        foreach ([[], ['group' => ''], ['group' => 'expense|1|main'], ['group' => ['x']], ['group' => $cost, 'undecided' => 'yes']] as $invalid) {
            [$status, $body] = $this->http('GET', $path . '/source-groups/rows', query: $invalid);
            self::assertSame(400, $status, json_encode($invalid) . ' ' . json_encode($body));
        }
        [$status] = $this->http('GET', $path . '/source-groups', query: ['after' => 'abc']);
        self::assertSame(400, $status);

        [$status] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $rows['rows'][0]['source_id'], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status);
        [$status, $body] = $this->http('GET', $path . '/source-groups', query: ['after' => $first['after']]);
        self::assertSame([409, 'nonprofit_tax_cursor_stale'], [$status, $body['error']['code']], 'Kurzor souhrnu po uložení rozhodnutí.');
        [$status, $body] = $this->http('GET', $path . '/source-groups/rows', query: ['group' => $cost, 'undecided' => '1', 'after' => $rows['after']]);
        self::assertSame([409, 'nonprofit_tax_cursor_stale'], [$status, $body['error']['code']], 'Kurzor seznamu po uložení rozhodnutí.');

        [$foreign, $foreignPeriod] = $this->company('CIZI', 'Cizí druh');
        $original = $this->supplier;
        $this->supplier = $foreign;
        $foreignPath = '/periods/' . $foreignPeriod . '/nonprofit-tax/drafts/' . $draft['id'];
        $statuses = [$this->http('GET', $foreignPath . '/source-groups')[0], $this->http('GET', $foreignPath . '/source-groups/rows', query: ['group' => $cost])[0],
            $this->check($foreignPath, $draft['revision_no'], $cost, ['title' => 'review', 'evidence' => 'Cizí'], 'full', ['line:1'])[0]];
        $this->supplier = $original;
        self::assertSame([404, 404, 404], $statuses, 'Koncept jiné firmy se nečte ani neověřuje.');
    }

    /** Změna revize konceptu během průchodu: ověření po průchodu je 409 (rozhodnutí čtená k chunkům patří k revizi). */
    public function testRevisionChangedDuringTheWalkIsAConflict(): void
    {
        $this->bulk(3, fn (int $index): array => ['518', $this->kind]);
        $draft = $this->open()['draft'];
        $queries = $this->container->get(J6AssessmentDraftQueryService::class);
        $context = new J6DraftContext($this->supplier, $this->period, $draft['id'], $draft['revision_no'], $this->actor, $draft['source_input_hash']);
        $chunks = $queries->sourceChunks($context);
        self::assertCount(3, $chunks(-1)['rows']);
        $queries->assertCurrent($context);
        [$status] = $this->http('PATCH', $this->base() . '/drafts/' . $draft['id'] . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => [['source_id' => $chunks(-1)['rows'][0]['id'], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']]]]);
        self::assertSame(200, $status);
        try {
            $queries->assertCurrent($context);
            self::fail('Změněná revize musí být konflikt.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame(['nonprofit_tax_draft_changed', 409], [$error->errorCode, $error->httpStatus]);
        }
    }

    /** Jen přihlášená relace s právem čtení účetnictví; token odmítne už middleware veřejného API. */
    public function testRoutesAreSessionOnlyReads(): void
    {
        $this->bulk(3, fn (int $index): array => ['518', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        // Účet 518 syntetické osnovy je daňově neuznatelný: řádky tvoří skupinu s pevnou nulou.
        $group = 'expense:zero|' . $this->accounts['518'] . '|main|' . $this->kind . '|out_of_scope';
        foreach ([['/source-groups', []], ['/source-groups/rows', ['group' => $group]]] as [$suffix, $query]) {
            [$status, $body] = $this->http('GET', $path . $suffix, query: $query, permissions: ['accounting' => 1]);
            self::assertSame(200, $status, 'Stačí čtení účetnictví: ' . json_encode($body));
            self::assertSame($suffix === '/source-groups' ? [$group] : ['line', 'line', 'line'], $suffix === '/source-groups' ? array_column($body['groups'], 'key')
                : array_map(static fn (array $row): string => explode(':', $row['source_id'])[0], $body['rows']));
            [$status] = $this->http('GET', $path . $suffix, query: $query, permissions: []);
            self::assertSame(403, $status);
            [$status, $body] = $this->http('GET', $path . $suffix, query: $query, auth: 'bearer', permissions: ['accounting' => 1]);
            self::assertSame([403, 'nonprofit_tax_session_only'], [$status, $body['error']['code']]);
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/accounting' . $path . $suffix)
                ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write']);
            $response = (new ApiScopeMiddleware(new ResponseFactory()))->process($request, new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface { throw new \LogicException('Middleware pustil token ke skupinám.'); }
            });
            self::assertSame(403, $response->getStatusCode());
            $permission = (new RoutePermissionMap())->match('GET', '/api/accounting' . $path . $suffix);
            self::assertSame(['accounting', AccessLevel::READ], [$permission?->key, $permission?->minimum]);
        }
    }

    /**
     * Na chunk jde jeden dotaz na rozhodnutí (vedle čtení chunku): dva chunky navíc = čtyři SELECTy navíc, bez ohledu
     * na počet rozhodnutí. Dotaz rozhodnutí jde po primárním klíči (firma, koncept, source_id).
     */
    public function testOneDecisionQueryPerChunkByPrimaryKey(): void
    {
        $this->bulk(1300, fn (int $index): array => ['501', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $source = $this->walkSource($path);
        [$status] = $this->http('PATCH', $path . '/decisions', ['expected_revision' => $draft['revision_no'], 'deletes' => [],
            'upserts' => array_map(static fn (array $row): array => ['source_id' => $row['id'], 'payload' => ['title' => 'review', 'evidence' => 'Syntetické rozhodnutí']],
                array_slice($source, 0, 400))]);
        self::assertSame(200, $status);
        $measure = function (int $budget) use ($path): int {
            $this->container->set(J6SourceGroupScan::class, new J6SourceGroupScan($this->db, $budget));
            // Akce drží průchod z kontejneru; nová instance akce převezme nový rozpočet.
            $this->container->set(\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, \DI\autowire());
            $this->boot();
            return $this->selects(function () use ($path): void {
                [$status] = $this->http('GET', $path . '/source-groups');
                self::assertSame(200, $status);
            });
        };
        self::assertSame(4, $measure(3) - $measure(1), 'Dva chunky navíc = čtení chunku a rozhodnutí, nic dalšího.');

        $marks = implode(',', array_fill(0, 500, '?'));
        $stmt = $this->pdo->prepare("EXPLAIN SELECT source_id, record_hash, JSON_VALUE(payload_json, '$.title') AS title, JSON_VALUE(payload_json, '$.cohort') AS cohort
            FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN (" . $marks . ')');
        $stmt->execute([$this->supplier, $draft['id'], ...array_column(array_slice($source, 0, 500), 'id')]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame('PRIMARY', $plan['key'], json_encode($plan));
        self::assertContains($plan['type'], ['range', 'ref', 'eq_ref'], json_encode($plan));
    }

    /**
     * Šablona, kterou ověření přijme, projde náhledem; odmítnutou odmítne náhled na prvním řádku podkladu stejnou chybou
     * (kód, pole, zpráva). Uznatelná část `full` = částka řádku, `none` = 0; pevnou nulu s `full` odmítnou pravidla.
     * Záporný náklad (opravný zápis na straně Dal) i červené storno nesou uznatelnou část se znaménkem účetního účinku.
     */
    public function testCheckAgreesWithThePreview(): void
    {
        $this->bulk(9, fn (int $index): array => [['602', '501', '518'][$index % 3], $this->kind]);
        // Druhý náklad 501 je záporný (opravný zápis na straně Dal): celá uznatelná část nese znaménko řádku a náhled ji musí přijmout.
        $storno = $this->pdo->prepare("SELECT l.entry_id FROM journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.account_id=? AND e.document_no='SYN-G-4'");
        $storno->execute([$this->supplier, $this->accounts['501']]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='4.00', side=IF(line_no=1,'credit','debit') WHERE supplier_id=? AND entry_id=?")
            ->execute([$this->supplier, (int) $storno->fetchColumn()]);
        // Třetí náklad 501 je červené storno: kladná částka na původní straně, záporný účinek (signed_amount).
        $red = $this->pdo->prepare("SELECT l.entry_id FROM journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            WHERE l.supplier_id=? AND l.account_id=? AND e.document_no='SYN-G-7'");
        $red->execute([$this->supplier, $this->accounts['501']]);
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='3.00', is_red_storno=1 WHERE supplier_id=? AND entry_id=?")
            ->execute([$this->supplier, (int) $red->fetchColumn()]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $groups = $this->summary($path);
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $cost = 'expense|' . $this->accounts['501'] . '|main|' . $this->kind . '|out_of_scope';
        $zero = 'expense:zero|' . $this->accounts['518'] . '|main|' . $this->kind . '|out_of_scope';
        self::assertSame([3, 3, 3], [$groups[$revenue]['rows'], $groups[$cost]['rows'], $groups[$zero]['rows']]);
        $ids = fn (string $group): array => array_column($this->rows($path, $group, true), 'source_id');

        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true], 'cohort' => ''];
        [$status, $checked] = $this->check($path, $revision, $revenue, $membership, null, $ids($revenue));
        self::assertSame(200, $status, json_encode($checked));
        self::assertSame([3, 0, []], [$checked['checked'], $checked['refused'], $checked['errors']]);
        $expected = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        self::assertSame([$expected, $expected, $expected], array_column($checked['decisions'], 'payload'), 'Rozhodnutí bez prázdných polí, jak je uloží PATCH.');
        $costTemplate = ['title' => 'nonbusiness_cost', 'evidence' => 'Syntetický účel', 'legal_basis' => 'Syntetický podklad'];
        [$status, $full] = $this->check($path, $revision, $cost, $costTemplate, 'full', $ids($cost));
        self::assertSame([200, 0, [1000, -400, -300]], [$status, $full['refused'], array_column(array_column($full['decisions'], 'payload'), 'deductible_cents')], json_encode($full));
        [$status, $fixed] = $this->check($path, $revision, $zero, $costTemplate, 'full', $ids($zero));
        self::assertSame([200, 3, 'deductible_cents', []], [$status, $fixed['refused'], $fixed['errors'][0]['field'], $fixed['decisions']], json_encode($fixed));
        [$status, $none] = $this->check($path, $revision, $zero, $costTemplate, 'none', $ids($zero));
        self::assertSame([200, 0, [0, 0, 0]], [$status, $none['refused'], array_column(array_column($none['decisions'], 'payload'), 'deductible_cents')]);

        // Přijatá rozhodnutí zapsaná tak, jak je ověření vrátilo, náhled pustí.
        $revision = $this->patch($path, 'decisions', $revision, [...$checked['decisions'], ...$full['decisions'], ...$none['decisions']]);
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(200, $status, json_encode($preview));

        // Odmítnutá šablona: náhled skončí na prvním řádku podkladu stejnou chybou, jakou ověření hlásí u téhož řádku.
        [$status, $refused] = $this->check($path, $revision, $zero, $costTemplate, 'full', array_column($none['decisions'], 'source_id'));
        self::assertSame([422, 'nonprofit_tax_group_rows_invalid', $none['decisions'][0]['source_id']], [$status, $refused['error']['code'], $refused['error']['source_id'] ?? null],
            'Rozhodnuté řádky do dávky nepatří; chyba pojmenuje první z nich.');
        $revision = $this->patch($path, 'decisions', $revision, [], array_map(static fn (array $item): array => ['source_id' => $item['source_id']], $none['decisions']));
        [, $refused] = $this->check($path, $revision, $zero, $costTemplate, 'full', $ids($zero));
        $revision = $this->patch($path, 'decisions', $revision, array_map(static fn (string $id): array => ['source_id' => $id,
            'payload' => $costTemplate + ['deductible_cents' => 1000]], $ids($zero)));
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(422, $status, json_encode($preview));
        $error = array_column($refused['errors'], null, 'source_id')[$preview['error']['source_id']] ?? null;
        self::assertNotNull($error, 'Řádek, na kterém náhled skončil, ověření odmítlo.');
        self::assertSame([$error['code'], $error['field'], $error['message']], [$preview['error']['code'], $preview['error']['field'], $preview['error']['message']]);
    }

    /**
     * Šablona s polem na řádek (úrok úzkého VPP mimo nadační jistinu: hrubý úrok a srážka) a skupina rozhodovaná po řádku
     * jsou 422 `nonprofit_tax_group_template_per_row`; úrok z nadační jistiny pole na řádek nemá. Řádek cizí skupiny nebo
     * mimo snímek je 422, jiná revize 409, chybný tvar 400. Nedoložený druh činnosti řádek odmítne (ne chyba serveru).
     */
    public function testCheckRefusesPerRowTemplatesAndForeignRows(): void
    {
        $this->bulk(7, fn (int $index): array => [$index < 2 ? '644' : '602', $index === 1 ? $this->camp : $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $interest = 'revenue|' . $this->accounts['644'] . '|main|' . $this->kind . '|out_of_scope';
        $camp = 'revenue|' . $this->accounts['644'] . '|main|' . $this->camp . '|out_of_scope';
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $ids = fn (string $group): array => array_column($this->rows($path, $group, true), 'source_id');
        // Výběr řádků skupiny jde přes filtr podkladu `group` (klíč skupiny, SSOT): úrok a tábor sdílí účet 644,
        // filtr účtu ukáže oba řádky, filtr skupiny jen řádky skupiny shodné se seznamem skupiny.
        [$status, $byAccount] = $this->http('GET', $path . '/source', query: ['account_id' => (string) $this->accounts['644'], 'limit' => '100']);
        [$status, $byGroup] = $this->http('GET', $path . '/source', query: ['group' => $interest, 'decided' => 'no', 'limit' => '100']);
        self::assertSame([200, 2, $ids($interest)], [$status, count($byAccount['rows']), array_column($byGroup['rows'], 'id')], json_encode($byGroup));
        [, $groupOnly] = $this->http('GET', $path . '/source', query: ['group' => $interest, 'limit' => '100']);
        self::assertSame($ids($interest), array_column($groupOnly['rows'], 'id'), 'Filtr jen skupinou (bez stavu rozhodnutí) se také uplatní.');
        // Skupina patří do vazby kurzoru: kurzor stránky skupiny bez filtru skupiny neprojde.
        [, $first] = $this->http('GET', $path . '/source', query: ['group' => $revenue, 'limit' => '1']);
        self::assertNotNull($first['after'], json_encode($first));
        self::assertSame(400, $this->http('GET', $path . '/source', query: ['limit' => '1', 'after' => $first['after']])[0]);
        self::assertSame(400, $this->http('GET', $path . '/source', query: ['group' => 'revenue|0|main||'])[0]);
        $bank = ['title' => 'bank_interest', 'evidence' => 'Syntetický výpis', 'facts' => ['domestic_bank_account' => true, 'foundation_endowment' => false]];
        [$status, $body] = $this->check($path, $revision, $interest, $bank, null, $ids($interest));
        self::assertSame([422, 'nonprofit_tax_group_template_per_row', 'facts.gross_interest_cents'], [$status, $body['error']['code'], $body['error']['field'] ?? null]);
        self::assertStringContainsString('Zvolte, zda jsou řádky hrubý úrok, nebo sražená daň', $body['error']['message']);
        // Částky v šabloně neprojdou ani s volbou `interest`: hodnotu řádku doplňuje jen server.
        [$status, $body] = $this->check($path, $revision, $interest, ['facts' => $bank['facts'] + ['withholding_cents' => 0]] + $bank, null, $ids($interest), interest: 'gross');
        self::assertSame([422, 'nonprofit_tax_group_template_per_row', 'facts.withholding_cents'], [$status, $body['error']['code'], $body['error']['field'] ?? null]);
        // Úrok z veřejné sbírky je osvobozený, údaj na řádek nepotřebuje.
        $collection = ['facts' => $bank['facts'] + ['public_collection' => true, 'public_collection_purpose' => true]] + $bank;
        [$status, $body] = $this->check($path, $revision, $interest, $collection, null, $ids($interest));
        self::assertSame([200, 0], [$status, $body['refused'] ?? null], json_encode($body));
        $bank['facts'] = ['domestic_bank_account' => true, 'foundation_endowment' => true, 'foundation_purpose_only' => true];
        [$status, $body] = $this->check($path, $revision, $interest, $bank, null, $ids($interest));
        self::assertSame([200, 0], [$status, $body['refused']], json_encode($body));
        // Údaj na řádek mimo podmínku by se zapsal do všech řádků skupiny: šablona s ním neprojde.
        [$status, $body] = $this->check($path, $revision, $interest, ['facts' => $bank['facts'] + ['gross_interest_cents' => 12345]] + $bank, null, $ids($interest));
        self::assertSame([422, 'nonprofit_tax_group_template_per_row', 'facts.gross_interest_cents'], [$status, $body['error']['code'], $body['error']['field'] ?? null]);
        $locale = Locale::current();
        Locale::set('en');
        try {
            [, $english] = $this->check($path, $revision, $interest, ['facts' => $bank['facts'] + ['gross_interest_cents' => 12345]] + $bank, null, $ids($interest));
        } finally {
            Locale::set($locale);
        }
        self::assertSame('The template requires a value that belongs to a single row. Decide these rows one by one.', $english['error']['message'] ?? null, json_encode($english));
        [$status, $body] = $this->check($path, $revision, 'fund_release|' . $this->accounts['644'] . '|main|' . $this->kind . '|out_of_scope', $bank, null, $ids($interest));
        self::assertSame([422, 'nonprofit_tax_group_template_per_row'], [$status, $body['error']['code']]);
        // Druh činnosti tábora koncept nedokládá: pravidla řádek odmítnou jako náhled (chyba řádku u pole druhu činnosti),
        // server neselže. Odmítnutý řádek nese doklad, ne jen id řádku deníku.
        [$status, $body] = $this->check($path, $revision, $camp, $bank, null, $ids($camp));
        self::assertSame([200, 1, 'nonprofit_tax_facts_incomplete', 'activity_kind_id', 'Druh činnosti řádku nemá v konceptu doložení.'], [$status, $body['refused'],
            $body['errors'][0]['code'], $body['errors'][0]['field'], $body['errors'][0]['message']], json_encode($body));
        self::assertSame('SYN-G-1', $body['lines'][$body['errors'][0]['source_id']]['document_no'] ?? null, json_encode($body['lines'] ?? null));
        // Hláška odmítnutého řádku jde v odpovědi 200 mimo Json::error: v anglickém rozhraní ji ověření přeloží samo.
        $locale = Locale::current();
        Locale::set('en');
        try {
            [, $english] = $this->check($path, $revision, $camp, $bank, null, $ids($camp));
        } finally {
            Locale::set($locale);
        }
        self::assertSame('The activity kind of the row is not documented in the draft.', $english['errors'][0]['message'] ?? null, json_encode($english));
        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        $own = $ids($revenue);
        foreach ([[...$own, $ids($interest)[0]], ['line:999999999999']] as $batch) {
            [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, $batch);
            self::assertSame([422, 'nonprofit_tax_group_rows_invalid'], [$status, $body['error']['code']], json_encode($batch));
        }
        [$status, $body] = $this->check($path, $revision + 1, $revenue, $membership, null, $own);
        self::assertSame([409, 'nonprofit_tax_draft_changed'], [$status, $body['error']['code']]);
        foreach ([
            'duplicitní řádek' => [$revenue, $membership, null, [$own[0], $own[0]]],
            'prázdná dávka' => [$revenue, $membership, null, []],
            'nad strop dávky' => [$revenue, $membership, null, array_map(static fn (int $line): string => 'line:' . $line, range(1, J6GroupTemplateCheck::MAX_ROWS + 1))],
            'uznatelná část u výnosu' => [$revenue, $membership, 'full', $own],
            'uznatelná část v šabloně' => [$revenue, $membership + ['deductible_cents' => 0], null, $own],
            'šablona jako seznam' => [$revenue, ['membership'], null, $own],
            'neplatný klíč' => ['revenue|x', $membership, null, $own],
            'neplatné id' => [$revenue, $membership, null, ['row:1']],
        ] as $case => [$group, $template, $deductible, $batch]) {
            [$status, $body] = $this->check($path, $revision, $group, $template, $deductible, $batch);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code']], $case);
        }
        [$status, $body] = $this->check($path, $revision, 'expense|' . $this->accounts['501'] . '|main|' . $this->kind . '|out_of_scope', $membership, null, $own);
        self::assertSame(400, $status, 'Náklad bez volby uznatelné části.');
    }

    /**
     * Hrubý úrok a sražená daň na samostatných řádcích: volba `interest` řekne, co vybrané řádky jsou, a server doplní obě
     * částky podle řádku. Řádek s opačným znaménkem (storno, nebo daň omylem mezi úroky) ověření jmenuje v `opposite_sign`.
     * Zapsaná rozhodnutí náhled pustí a ze základu daně vyloučí úrok i daň.
     */
    public function testInterestChoiceFillsGrossInterestAndWithheldTaxPerRow(): void
    {
        $this->bulk(5, fn (int $index): array => [$index < 4 ? '644' : '602', $this->kind]);
        // Úrok +10 a jeho storno −10, sražená daň −1,90 a její částečné storno +0,90: součet −1,00 by v základu daně zůstal vidět.
        foreach (['SYN-G-1' => ['debit', '10.00'], 'SYN-G-2' => ['debit', '1.90'], 'SYN-G-3' => ['credit', '0.90']] as $document => [$side, $amount]) {
            $this->pdo->prepare("UPDATE journal_entry_lines l JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
                SET l.amount=?, l.side=IF(l.account_id=?, ?, ?) WHERE l.supplier_id=? AND e.document_no=?")
                ->execute([$amount, $this->accounts['644'], $side, $side === 'debit' ? 'credit' : 'debit', $this->supplier, $document]);
        }
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $group = 'revenue|' . $this->accounts['644'] . '|main|' . $this->kind . '|out_of_scope';
        $ids = array_column($this->rows($path, $group, true), 'source_id');
        self::assertCount(4, $ids);
        $bank = ['title' => 'bank_interest', 'evidence' => 'Syntetický výpis', 'facts' => ['domestic_bank_account' => true, 'foundation_endowment' => false]];
        $amounts = static fn (array $body): array => array_map(static fn (array $item): array => [$item['payload']['facts']['gross_interest_cents'],
            $item['payload']['facts']['withholding_cents']], $body['decisions']);

        [$status, $gross] = $this->check($path, $revision, $group, $bank, null, [$ids[0], $ids[1]], interest: 'gross');
        self::assertSame([200, 0, [[1000, 0], [-1000, 0]], [$ids[1]]], [$status, $gross['refused'] ?? null, $amounts($gross), $gross['opposite_sign']], json_encode($gross));
        self::assertSame('SYN-G-1', $gross['lines'][$ids[1]]['document_no'] ?? null, 'Řádek s opačným znaménkem nese doklad.');
        [$status, $withheld] = $this->check($path, $revision, $group, $bank, null, [$ids[2], $ids[3]], interest: 'withheld');
        self::assertSame([200, 0, [[0, 190], [0, -90]], [$ids[3]]], [$status, $withheld['refused'] ?? null, $amounts($withheld), $withheld['opposite_sign']], json_encode($withheld));

        // Volba bez pole na řádek (jiný titul, osvobozený úrok) a neznámá volba jsou chyba požadavku.
        $endowment = ['facts' => ['domestic_bank_account' => true, 'foundation_endowment' => true, 'foundation_purpose_only' => true]] + $bank;
        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        foreach ([[$endowment, 'gross'], [$membership, 'withheld'], [$bank, 'net'], [$bank, ''], [$bank, 1]] as [$template, $choice]) {
            [$status, $body] = $this->check($path, $revision, $group, $template, null, $ids, interest: $choice);
            self::assertSame([400, 'invalid_input'], [$status, $body['error']['code'] ?? null], json_encode([$template['title'], $choice]));
        }
        [$status, $body] = $this->check($path, $revision, $group, $membership, null, $ids);
        self::assertSame([200, []], [$status, $body['opposite_sign']], 'Bez volby se znaménko neposuzuje.');

        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $revision = $this->patch($path, 'decisions', $revision, [...$gross['decisions'], ...$withheld['decisions'],
            ['source_id' => $this->rows($path, $revenue, true)[0]['source_id'], 'payload' => $membership]]);
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame(200, $status, json_encode($preview));
        // Výsledek 9 Kč = příspěvek 10 Kč a úrok s daní −1 Kč; ze základu se vyloučí obojí.
        self::assertSame([900, 900, 0], [$preview['summary']['accounting_result_cents'] ?? null, $preview['summary']['excluded_revenue_cents'] ?? null,
            $preview['summary']['assessed_result_cents'] ?? null], json_encode($preview['summary'] ?? null));
        self::assertSame([[], []], [$preview['warnings'], $preview['lines']], 'Shodně posouzený úrok a daň upozornění nemají.');

        // Daň posouzená jako výnos zdaněný v přiznání: náhled projde, základ klesne a upozornění řádek vyjmenuje s dokladem.
        $revision = $this->patch($path, 'decisions', $revision, [['source_id' => $ids[2], 'payload' => ['title' => 'other_taxable', 'evidence' => 'Syntetický výpis']]]);
        [$status, $preview] = $this->http('POST', $path . '/preview', ['expected_revision' => $revision]);
        self::assertSame([200, -190], [$status, $preview['summary']['assessed_result_cents'] ?? null], json_encode($preview));
        self::assertSame([['code' => 'interest_tax_in_base', 'account_code' => '644', 'count' => 1, 'amount_cents' => -190,
            'rows' => [['source_id' => $ids[2], 'amount_cents' => -190]]]], $preview['warnings']);
        self::assertSame('SYN-G-2', $preview['lines'][$ids[2]]['document_no'] ?? null);
        self::assertArrayNotHasKey('warnings', $preview['summary']);
        [$status, $confirmed] = $this->http('POST', $path . '/confirm', ['expected_revision' => $revision, 'expected_assessment_id' => null,
            'reason' => 'Syntetická kontrola', 'idempotency_key' => 'syn-interest-' . bin2hex(random_bytes(8))]);
        self::assertSame(200, $status, 'Upozornění potvrzení neblokuje: ' . json_encode($confirmed));
    }

    /** Řádků s opačným znaménkem může být celá dávka: každý nese doklad, i když jich je víc, než kontext řádků přijme v jednom dotazu. */
    public function testEveryOppositeRowOfALargeBatchIsNamed(): void
    {
        $this->bulk(450, fn (int $index): array => ['644', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $group = 'revenue|' . $this->accounts['644'] . '|main|' . $this->kind . '|out_of_scope';
        $ids = array_column($this->rows($path, $group, true), 'source_id');
        [$status, $body] = $this->check($path, $revision, $group, ['title' => 'bank_interest', 'evidence' => 'Syntetický výpis',
            'facts' => ['domestic_bank_account' => true, 'foundation_endowment' => false]], null, $ids, interest: 'withheld');
        self::assertSame([200, 450, 0, 450], [$status, $body['checked'] ?? null, $body['refused'] ?? null, count($body['opposite_sign'] ?? [])], json_encode($body['error'] ?? null));
        self::assertEqualsCanonicalizing($ids, array_keys($body['lines']));
    }

    /**
     * Dávka smí zasáhnout jen rozpočet chunků (dávka ze stránky seznamu skupiny se do něj vejde). Řádek, který ve snímku
     * chybí, protože se deník od snímku změnil, je zastaralý koncept (409), ne chyba dávky.
     */
    public function testCheckStaysWithinTheChunkBudgetAndDetectsStaleSources(): void
    {
        $this->bulk(1300, fn (int $index): array => ['602', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $all = array_column($this->rows($path, $revenue, true), 'source_id');
        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        [$status, $body] = $this->check($path, $revision, $revenue, ['title' => 'membership', 'evidence' => 'Syntetické stanovy'], null, array_slice($all, 0, 500));
        self::assertSame([200, 500, 500, J6GroupTemplateCheck::MAX_ERRORS], [$status, $body['checked'], $body['refused'], count($body['errors'])],
            'Všechny odmítnuté řádky se spočítají, chyb se vrátí jen strop.');
        $spread = [$all[0], $all[1299]];
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, $spread);
        self::assertSame([200, 2], [$status, $body['checked']], json_encode($body));
        $this->container->set(J6GroupTemplateCheck::class, new J6GroupTemplateCheck($this->db, $this->container->get(J6SourceFilterScan::class),
            $this->container->get(J6DraftSourceStaleness::class), 1));
        $this->container->set(\MyInvoice\Action\Accounting\Closing\J6NonprofitTaxAction::class, \DI\autowire());
        $this->boot();
        [$status] = $this->check($path, $revision, $revenue, $membership, null, $spread);
        self::assertSame(400, $status, 'Dva chunky přes rozpočet jednoho.');
        [$status] = $this->check($path, $revision, $revenue, $membership, null, [$all[0], $all[1]]);
        self::assertSame(200, $status, 'Jeden chunk se vejde.');

        $this->bulk(1, fn (int $index): array => ['602', $this->kind]);
        $line = (int) $this->pdo->query('SELECT MAX(id) FROM journal_entry_lines WHERE supplier_id=' . $this->supplier . ' AND line_no=1')->fetchColumn();
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, ['line:' . $line]);
        self::assertSame([409, 'nonprofit_tax_draft_source_stale'], [$status, $body['error']['code'] ?? null], json_encode($body));
    }

    /**
     * Skupinový režim má podmínky i na serveru (J6DraftAvailability, akce `group`), ne jen v klientovi: podklad
     * se zjištěním (řádek bez druhu činnosti, režim bez významu) ověření odmítne 409 `nonprofit_tax_sources_incomplete`,
     * i když souhrn skupin i výběr řádků dál fungují (zjištění jsou ve skupinách výjimkou, writable 0).
     */
    public function testCheckNeedsTheGroupModeConditions(): void
    {
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['tax_regime']['id'], $this->supplier, 'JINY', 'Syntetický režim bez významu']);
        $odd = (int) $this->pdo->lastInsertId();
        $this->bulk(4, fn (int $index): array => ['602', $index === 3 ? null : $this->kind, $index === 2 ? $odd : null]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $neutral = 'revenue|' . $this->accounts['602'] . '|main||out_of_scope';
        $summary = $this->summary($path);
        self::assertSame([2, 2], [$summary[$revenue]['rows'], $summary[$revenue]['writable']]);
        self::assertSame([1, 0, ['finding' => 1]], [$summary[$neutral]['rows'], $summary[$neutral]['writable'], $summary[$neutral]['exceptions']]);
        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, array_column($this->rows($path, $revenue, true), 'source_id'));
        self::assertSame([409, 'nonprofit_tax_sources_incomplete', 'nonprofit_tax_sources_incomplete'], [$status, $body['error']['code'] ?? null,
            $this->http('GET', $path)[1]['capabilities']['actions']['group']['code'] ?? null], json_encode($body));
        self::assertSame('Podklady zachycené v konceptu obsahují řádky, které nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Opravte je podle části Zjištění podkladů a koncept obnovte. Pokud už podklady žádná zjištění nemají, stačí koncept obnovit.',
            $body['error']['message'] ?? null);
        // Druhá linie obrany pod podmínkami režimu: řádek se zjištěním (výjimka skupiny) do skupinové dávky nejde ani při
        // přímém volání ověření (kdyby se podmínka úplného podkladu jednou zúžila).
        $queries = $this->container->get(J6AssessmentDraftQueryService::class);
        $current = $queries->get($this->supplier, $this->period, $draft['id'], $this->actor);
        $context = new J6DraftContext($this->supplier, $this->period, $current['id'], $current['revision_no'], $this->actor, $current['source_input_hash']);
        try {
            $this->container->get(J6GroupTemplateCheck::class)->check($context, $current, $queries->sourceChunks($context),
                \MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceGroupKey::decode($neutral), $membership, null,
                array_column($this->rows($path, $neutral, true), 'source_id'));
            self::fail('Řádek se zjištěním prošel do skupinové dávky.');
        } catch (NonprofitTaxAssessmentException $error) {
            self::assertSame([422, 'nonprofit_tax_group_rows_invalid'], [$error->httpStatus, $error->errorCode]);
        }
        // Náhled: v otevřeném období rada obnovit koncept, v uzamčeném obnovit nejde.
        $preview = fn (): ?string => $this->http('GET', $path)[1]['capabilities']['actions']['preview']['code'] ?? null;
        self::assertSame('nonprofit_tax_sources_incomplete', $preview());
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE supplier_id=? AND id=?")->execute([$this->supplier, $this->period]);
        self::assertSame('nonprofit_tax_period_locked', $preview());
    }

    /**
     * Nevyřízené návrhy přenosu z obnovy, rozpor s potvrzeným právním profilem a uzamčené období ověření šablony odmítne stejným kódem, jaký nese příznak
     * `capabilities.actions.group` (klient z něj skupiny blokuje). Náhled uzamčené období pouští, skupinové ověření ne:
     * ověřuje šablonu k zápisu, který by v uzamčeném období odmítl až první PATCH.
     */
    public function testCheckRefusesPendingProposalsAndALockedPeriod(): void
    {
        $this->bulk(2, fn (int $index): array => ['602', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revision = $this->patch($path, 'activities', $draft['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $ids = array_column($this->rows($path, $revenue, true), 'source_id');
        $membership = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        $flag = fn (): array => $this->http('GET', $path)[1]['capabilities']['actions']['group'] ?? [];
        self::assertSame([200, true], [$this->check($path, $revision, $revenue, $membership, null, $ids)[0], $flag()['allowed'] ?? null]);
        // Návrh přenosu, jaký zakládá obnova (J6DraftRestorePlan): řádek, který už v podkladech není.
        $this->pdo->prepare("INSERT INTO nonprofit_tax_draft_carry_proposals(supplier_id,draft_id,record_kind,record_key,candidate_key,reason,payload_json,detail_json,created_revision)
            VALUES(?,?,'decision','line:999999999',NULL,'source_missing','{}','{}',?)")->execute([$this->supplier, $draft['id'], $revision]);
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, $ids);
        self::assertSame([409, 'nonprofit_tax_draft_proposals_pending', 'nonprofit_tax_draft_proposals_pending'],
            [$status, $body['error']['code'] ?? null, $flag()['code'] ?? null], json_encode($body));
        $this->pdo->prepare('DELETE FROM nonprofit_tax_draft_carry_proposals WHERE supplier_id=? AND draft_id=?')->execute([$this->supplier, $draft['id']]);
        // Potvrzený právní profil s jiným postavením, než má koncept: odmítnutí kódem shody s profilem, týmž jako příznak.
        (new \MyInvoice\Service\Tax\Nonprofit\NonprofitLegalProfileService($this->db))->confirm($this->supplier, $this->period,
            ['expected_revision' => 0, 'idempotency_key' => 'groups-legal-' . $this->supplier, 'reason' => 'Synthetic review',
                'profile' => ['kind' => 'broad_vpp', 'entity_type' => 'public_benefit_company', 'main_activity_nonbusiness' => true,
                    'legal_basis' => 'zdp_17a', 'evidence' => 'Synthetic statutes']], $this->actor);
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, $ids);
        $legal = (string) ($body['error']['code'] ?? '');
        self::assertSame([409, true, $legal], [$status, str_starts_with($legal, 'nonprofit_tax_legal_profile_'), $flag()['code'] ?? null], json_encode($body));
        $this->pdo->prepare("UPDATE accounting_periods SET status='closed' WHERE id=?")->execute([$this->period]);
        [$status, $body] = $this->check($path, $revision, $revenue, $membership, null, $ids);
        self::assertSame([409, 'nonprofit_tax_period_locked', 'nonprofit_tax_period_locked'], [$status, $body['error']['code'] ?? null, $flag()['code'] ?? null], json_encode($body));
        self::assertSame($legal, $this->http('GET', $path)[1]['capabilities']['actions']['preview']['code'] ?? null, 'Náhled uzamčené období pouští (zbyde důvod profilu).');
    }

    /**
     * Ověření šablony jen čte (route stačí čtení účetnictví), ale jen v přihlášené relaci: API token ho nedostane. Podmínky
     * skupinového režimu chtějí právo úprav konceptu jako náhled; bez něj 403 se stejným důvodem jako příznak akcí.
     */
    public function testCheckIsASessionOnlyRead(): void
    {
        $this->bulk(2, fn (int $index): array => ['602', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $revenue = 'revenue|' . $this->accounts['602'] . '|main|' . $this->kind . '|out_of_scope';
        $ids = array_column($this->rows($path, $revenue, true), 'source_id');
        $template = ['title' => 'membership', 'evidence' => 'Syntetické stanovy', 'facts' => ['qualifying_membership' => true]];
        [$status, $body] = $this->check($path, $draft['revision_no'], $revenue, $template, null, $ids);
        self::assertSame(200, $status, json_encode($body));
        [$status, $body] = $this->check($path, $draft['revision_no'], $revenue, $template, null, $ids, ['accounting' => 1]);
        self::assertSame([403, 'nonprofit_tax_not_permitted'], [$status, $body['error']['code'] ?? null], json_encode($body));
        [$status] = $this->check($path, $draft['revision_no'], $revenue, $template, null, $ids, []);
        self::assertSame(403, $status);
        [$status, $body] = $this->http('POST', $path . '/source-groups/check', ['revision' => $draft['revision_no'], 'group' => $revenue,
            'template' => $template, 'source_ids' => $ids], 'bearer', ['accounting' => 1]);
        self::assertSame([403, 'nonprofit_tax_session_only'], [$status, $body['error']['code']]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/accounting' . $path . '/source-groups/check')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['scope' => 'read_write']);
        $response = (new ApiScopeMiddleware(new ResponseFactory()))->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { throw new \LogicException('Middleware pustil token k ověření šablony.'); }
        });
        self::assertSame(403, $response->getStatusCode());
        $permission = (new RoutePermissionMap())->match('POST', '/api/accounting' . $path . '/source-groups/check');
        self::assertSame(['accounting', AccessLevel::READ], [$permission?->key, $permission?->minimum]);
    }

    private function check(string $path, int $revision, string $group, array $template, ?string $deductible, array $ids, ?array $permissions = null, mixed $interest = null): array
    {
        return $this->http('POST', $path . '/source-groups/check', ['revision' => $revision, 'group' => $group, 'template' => $template]
            + ($deductible === null ? [] : ['deductible' => $deductible]) + ($interest === null ? [] : ['interest' => $interest]) + ['source_ids' => $ids], permissions: $permissions);
    }

    /**
     * Návrh titulu podle účtu (#402) jde vedle řádků a u skupiny. Čtení nic nezapíše (revize, otisk podkladů, žádné rozhodnutí),
     * rozhodnutí s jiným titulem zůstane a uložené rozhodnutí je přesně to, co poslal klient: o návrhu nic nenese a otisk je stejný,
     * jako když titul přišel až po ruční změně.
     */
    public function testTitleSuggestionByAccountIsOnlyAnOffer(): void
    {
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('682','684','691')");
        $stmt->execute([$this->supplier]);
        $this->accounts += array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        // Analytika účtu darů: návrh se bere podle nadřazeného účtu.
        $this->accounts['682100'] = (new \MyInvoice\Repository\ChartOfAccountsRepository($this->db))->insert($this->supplier, ['account_code' => '682100',
            'name' => 'Syntetické dary', 'account_type' => 'revenue', 'normal_side' => 'credit', 'is_synthetic' => false, 'parent_id' => $this->accounts['682']], '2026-01-01');
        $codes = ['682', '682100', '684', '691', '602', '644', '501'];
        $this->bulk(count($codes), fn (int $index): array => [(string) $codes[$index], $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        $expected = ['682' => 'gift', '682100' => 'gift', '684' => 'membership', '691' => 'public_operating_grant'];

        [$status, $page] = $this->http('GET', $path . '/source');
        self::assertSame(200, $status, json_encode($page));
        $ids = array_column($page['rows'], 'id', 'account_code');
        $byAccount = [];
        foreach ($expected as $code => $title) $byAccount[$ids[$code]] = $title;
        ksort($byAccount);
        $suggested = $page['title_suggestions'];
        ksort($suggested);
        self::assertSame($byAccount, $suggested);
        $groups = array_column($this->summary($path), 'title_suggested', 'account_code');
        foreach ($codes as $code) self::assertSame($expected[$code] ?? null, $groups[$code], (string) $code);

        // Otevření podkladů i skupin nic neuložilo a řádky zůstaly neposouzené.
        [, $after] = $this->http('GET', $path);
        self::assertSame([$draft['revision_no'], $draft['source_input_hash']], [$after['draft']['revision_no'], $after['draft']['source_input_hash']]);
        self::assertSame([], $this->hashes($draft['id']));

        // Dotace na účtu darů: uživatel titul změnil a ten zůstane. Potvrzený návrh = ruční výběr téhož titulu.
        $gift = ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']];
        $grant = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace obce', 'facts' => ['public_budget' => true]];
        $revision = $this->patch($path, 'decisions', $draft['revision_no'], [['source_id' => $ids['682'], 'payload' => $grant],
            ['source_id' => $ids['682100'], 'payload' => $gift]]);
        $hashes = $this->hashes($draft['id']);
        $revision = $this->patch($path, 'decisions', $revision, [['source_id' => $ids['682100'], 'payload' => $grant]]);
        self::assertNotSame($hashes, $this->hashes($draft['id']));
        $this->patch($path, 'decisions', $revision, [['source_id' => $ids['682100'], 'payload' => $gift]]);
        self::assertSame($hashes, $this->hashes($draft['id']));
        [, $page] = $this->http('GET', $path . '/source');
        self::assertSame('public_operating_grant', $page['decisions'][$ids['682']]['title']);
        self::assertEquals($gift, $page['decisions'][$ids['682100']]);
        self::assertArrayNotHasKey($ids['682'], $page['title_suggestions']);
        self::assertArrayNotHasKey($ids['682100'], $page['title_suggestions']);
        self::assertSame('membership', $page['title_suggestions'][$ids['684']]);
        self::assertSame('public_operating_grant', $page['title_suggestions'][$ids['691']]);
        $groups = array_column($this->summary($path), 'title_suggested', 'account_code');
        self::assertNull($groups['682']);
    }

    /** Návrh se řídí postavením konceptu: SVJ na 684 členský příspěvek nenabídne (řádek ani skupina), dar na 682 ano. */
    public function testTitleSuggestionFollowsThePostureOfTheDraft(): void
    {
        foreach (['682', '684'] as $code) {
            $this->accounts[$code] = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='{$code}'")->fetchColumn();
        }
        $this->bulk(2, fn (int $index): array => [['682', '684'][$index % 2], $this->kind]);
        $draft = $this->open()['draft'];
        foreach (['narrow_vpp' => ['682' => 'gift', '684' => 'membership'], 'svj' => ['682' => 'gift']] as $kind => $expected) {
            [$status, $body] = $this->http('POST', $this->base() . '/drafts/' . $draft['id'] . '/reset',
                ['expected_revision' => $draft['revision_no'], 'profile' => ['kind' => $kind, 'evidence' => 'Syntetické stanovy']]);
            self::assertSame(200, $status, json_encode($body));
            $draft = $body['draft'];
            $path = $this->base() . '/drafts/' . $draft['id'];
            [, $page] = $this->http('GET', $path . '/source');
            $codes = array_column($page['rows'], 'account_code', 'id');
            $offered = [];
            foreach ($page['title_suggestions'] as $id => $title) $offered[substr($codes[$id], 0, 3)] = $title;
            ksort($offered);
            self::assertSame($expected, $offered, $kind);
            $groups = array_filter(array_column(array_values($this->summary($path)), 'title_suggested', 'account_code'));
            ksort($groups);
            self::assertSame($expected, $groups, $kind);
        }
    }

    /** Řádek rozhodnutý k období leží až v další části souhrnu: ta návrh skupiny nemá (klient části spojí), stránka s jinými řádky ano. */
    public function testDecisionOfThePeriodInALaterPartStopsTheSuggestionOfTheGroup(): void
    {
        $this->container->set(J6SourceGroupScan::class, new J6SourceGroupScan($this->db, 1));
        $this->boot();
        $this->accounts['682'] = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='682'")->fetchColumn();
        $this->bulk(400, fn (int $index): array => ['682', $this->kind]);
        $path = $this->base() . '/drafts/' . $this->open()['draft']['id'];
        $parts = function () use ($path): array {
            [, $first] = $this->http('GET', $path . '/source-groups');
            [$status, $second] = $this->http('GET', $path . '/source-groups', query: ['after' => $first['after']]);
            self::assertSame([200, null], [$status, $second['after']], json_encode($second));
            return [...array_column($first['groups'], 'title_suggested'), ...array_column($second['groups'], 'title_suggested')];
        };
        self::assertSame(['gift', 'gift'], $parts());
        $ids = array_column($this->walkSource($path), 'id');
        self::assertCount(400, $ids);
        $record = ['payload' => ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace'], 'record_hash' => str_repeat('a', 64),
            'fact_hash' => str_repeat('b', 64), 'row' => ['line_id' => (int) substr($ids[399], 5)]];
        $this->container->get(\MyInvoice\Repository\NonprofitTaxPeriodRecordRepository::class)
            ->append($this->supplier, $this->period, 'rules:narrow_vpp', 'decision', $ids[399], $record, null, $this->actor);
        self::assertSame(['gift', null], $parts());
        [, $page] = $this->http('GET', $path . '/source');
        self::assertCount(count($page['rows']), $page['title_suggestions'], 'Řádky první stránky k období uložené nejsou.');
    }

    /**
     * Obnova konceptu: rozhodnutí s jiným titulem, než navrhuje účet, se převezme beze změny. Dokud čeká návrh přenosu, server
     * nenavrhuje nic (řádek je nerozhodnutý, ale účetní ho už rozhodl jinak); po použití přenosu platí původní titul.
     */
    public function testRestoredDecisionsWinOverTheTitleSuggestion(): void
    {
        $this->accounts['682'] = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='682'")->fetchColumn();
        $this->bulk(3, fn (int $index): array => ['682', $this->kind]);
        $draft = $this->open()['draft'];
        $path = $this->base() . '/drafts/' . $draft['id'];
        [$kept, $changed, $open] = array_column($this->walkSource($path), 'id');
        $grant = ['title' => 'public_operating_grant', 'evidence' => 'Syntetická dotace obce', 'facts' => ['public_budget' => true]];
        $revision = $this->patch($path, 'decisions', $draft['revision_no'], [['source_id' => $kept, 'payload' => $grant], ['source_id' => $changed, 'payload' => $grant]]);
        $entry = (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . (int) substr($changed, 5))->fetchColumn();
        $this->pdo->prepare("UPDATE journal_entry_lines SET amount='25.00' WHERE supplier_id=? AND entry_id=?")->execute([$this->supplier, $entry]);

        [$status, $plan] = $this->http('POST', $path . '/restore-preview', ['expected_revision' => $revision]);
        self::assertSame(200, $status, json_encode($plan));
        [$status, $restored] = $this->http('POST', $path . '/restore', ['expected_revision' => $revision, 'plan_hash' => $plan['plan_hash']]);
        self::assertSame([200, 1], [$status, $restored['capabilities']['pending_proposals'] ?? null], json_encode($restored));
        [, $page] = $this->http('GET', $path . '/source');
        self::assertSame([[], [$kept]], [$page['title_suggestions'], array_keys($page['decisions'])]);
        self::assertSame([null], array_column(array_values($this->summary($path)), 'title_suggested'));

        [$status, $resolved] = $this->http('POST', $path . '/proposals/resolve', ['expected_revision' => $restored['draft']['revision_no'],
            'apply' => [['record_kind' => 'decision', 'record_key' => $changed]]]);
        self::assertSame(200, $status, json_encode($resolved));
        [, $page] = $this->http('GET', $path . '/source');
        self::assertSame(['public_operating_grant', 'public_operating_grant', 'gift'],
            [$page['decisions'][$kept]['title'], $page['decisions'][$changed]['title'], $page['title_suggestions'][$open]]);

        // Skupina: zápis šablony s navrženým darem doplní jen nerozhodnutý řádek, otisky ostatních zůstanou.
        $hashes = $this->hashes($draft['id']);
        $revision = $this->patch($path, 'activities', $resolved['draft']['revision_no'], [['activity_kind_id' => (string) $this->kind, 'payload' => ['evidence' => 'Syntetická činnost']]]);
        $group = array_key_first($this->summary($path));
        $ids = array_column($this->rows($path, $group, true), 'source_id');
        self::assertSame([$open], $ids);
        [$status, $check] = $this->check($path, $revision, $group, ['title' => 'gift', 'evidence' => 'Syntetický dar', 'facts' => ['claim_exemption' => false,
            'income_treatment' => 'separate_taxable_income', 'income_attribution_evidence' => 'Syntetické přiřazení']], null, $ids);
        self::assertSame([200, 0], [$status, $check['refused'] ?? null], json_encode($check));
        $this->patch($path, 'decisions', $revision, $check['decisions']);
        self::assertSame($hashes, array_diff_key($this->hashes($draft['id']), [$open => true]));
    }

    /** @return array<string,string> řádek podkladu => otisk uloženého rozhodnutí */
    private function hashes(int $draftId): array
    {
        $stmt = $this->pdo->prepare('SELECT source_id, record_hash FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? ORDER BY source_id');
        $stmt->execute([$this->supplier, $draftId]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return int nová revize konceptu */
    private function patch(string $path, string $collection, int $revision, array $upserts, array $deletes = []): int
    {
        [$status, $body] = $this->http('PATCH', $path . '/' . $collection, ['expected_revision' => $revision, 'upserts' => $upserts, 'deletes' => $deletes]);
        self::assertSame(200, $status, json_encode($body));
        return $body['draft']['revision_no'];
    }

    private function boot(): void
    {
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($this->container->get(CsrfMiddleware::class));
    }

    /** @return array<string,array<string,mixed>> části souhrnu sečtené podle klíče (jako klient) */
    private function summary(string $path): array
    {
        $groups = [];
        $after = null;
        $calls = 0;
        do {
            [$status, $part] = $this->http('GET', $path . '/source-groups', query: $after === null ? [] : ['after' => $after]);
            self::assertSame(200, $status, json_encode($part));
            foreach ($part['groups'] as $group) {
                $sum = $groups[$group['key']] ?? null;
                if ($sum === null) { $groups[$group['key']] = $group; continue; }
                foreach (['rows', 'amount_cents', 'decided', 'writable'] as $field) $sum[$field] += $group[$field];
                foreach (['exceptions', 'titles', 'cohorts'] as $map) foreach ($group[$map] as $name => $count) $sum[$map][$name] = ($sum[$map][$name] ?? 0) + $count;
                $groups[$group['key']] = $sum;
            }
            $after = $part['after'];
            self::assertLessThan(50, ++$calls);
        } while ($after !== null);
        foreach ($groups as &$group) foreach (['exceptions', 'titles', 'cohorts'] as $map) ksort($group[$map]);
        return $groups;
    }

    /** @return list<array{source_id:string, decision_hash:?string, exception:?string}> */
    private function rows(string $path, string $group, bool $undecided): array
    {
        $rows = [];
        $after = null;
        $calls = 0;
        do {
            [$status, $page] = $this->http('GET', $path . '/source-groups/rows', query: ['group' => $group] + ($undecided ? ['undecided' => '1'] : [])
                + ($after === null ? [] : ['after' => $after]));
            self::assertSame(200, $status, json_encode($page));
            self::assertLessThanOrEqual(J6SourceGroupScan::MAX_ROWS, count($page['rows']));
            array_push($rows, ...$page['rows']);
            $after = $page['after'];
            self::assertLessThan(50, ++$calls);
        } while ($after !== null);
        return $rows;
    }

    private function walkSource(string $path): array
    {
        $rows = [];
        $after = null;
        $pages = 0;
        do {
            [$status, $page] = $this->http('GET', $path . '/source', query: ['limit' => '100'] + ($after === null ? [] : ['after' => $after]));
            self::assertSame(200, $status, json_encode($page));
            array_push($rows, ...$page['rows']);
            $after = $page['after'];
            self::assertLessThan(100, ++$pages);
        } while ($after !== null);
        return $rows;
    }

    /**
     * Zápisy hromadně (výsledkový řádek s osami + protiřádek 221).
     *
     * @param callable(int):array{0:string,1:int,2?:?int} $shape účet, druh činnosti a volitelně hodnota daňového režimu podle pořadí zápisu
     */
    private function bulk(int $count, callable $shape): void
    {
        foreach (array_chunk(range(0, $count - 1), 250) as $chunk) {
            $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,document_no,source_type,description,posted_at) VALUES '
                . implode(',', array_fill(0, count($chunk), "(?,?,'2026-05-01',?,'manual','Syntetická operace',NOW())")))
                ->execute(array_merge(...array_map(fn (int $index): array => [$this->supplier, $this->period, 'SYN-G-' . $index], $chunk)));
            $first = (int) $this->pdo->lastInsertId();
            $lines = $dimensions = [];
            foreach ($chunk as $position => $index) {
                $account = $shape($index)[0];
                $side = str_starts_with($account, '6') ? 'credit' : 'debit';
                array_push($lines, $this->supplier, $first + $position, 1, $this->accounts[$account], $side, '10.00');
                array_push($lines, $this->supplier, $first + $position, 2, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit', '10.00');
            }
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES '
                . implode(',', array_fill(0, count($chunk) * 2, '(?,?,?,?,?,?)')))->execute($lines);
            $stmt = $this->pdo->prepare('SELECT entry_id, id FROM journal_entry_lines WHERE supplier_id=? AND line_no=1 AND entry_id BETWEEN ? AND ?');
            $stmt->execute([$this->supplier, $first, $first + count($chunk) - 1]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $entry => $line) {
                [, $kind] = $shaped = $shape($chunk[(int) $entry - $first]);
                foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $kind,
                    'tax_regime' => $shaped[2] ?? $this->catalog['tax_regime']['values']['out_of_scope']] as $axis => $value) {
                    if ($value === null) continue;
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
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('221','501','518','602','644')");
        $stmt->execute([$supplier]);
        $accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(5, $accounts);
        // Syntetická osnova zakládá nákladové účty jako daňově neuznatelné (pevná nula); 501 je tu uznatelný, 518 zůstává s nulou.
        $this->pdo->prepare("UPDATE chart_of_accounts SET tax_deductibility='deductible' WHERE supplier_id=? AND id=?")->execute([$supplier, $accounts['501']]);
        $this->pdo->prepare("UPDATE accounting_account_definition_history SET tax_deductibility='deductible' WHERE supplier_id=? AND account_id=?")->execute([$supplier, $accounts['501']]);
        return [$supplier, $period, $catalog, $kind, $accounts];
    }

    private function selects(callable $work): int
    {
        $count = fn (): int => (int) $this->pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
        $before = $count();
        $work();
        return $count() - $before;
    }

    private function base(): string { return '/periods/' . $this->period . '/nonprofit-tax'; }

    private function open(): array
    {
        [$status, $body] = $this->http('POST', $this->base() . '/draft', ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
        return $body;
    }

    private function http(string $method, string $path, array $body = [], string $auth = 'session', ?array $permissions = null, array $query = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withQueryParams($query)->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, null)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-j6-groups-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(126, 'Synthetic J6 groups', 'staff', true,
                $permissions ?? ['accounting' => 1, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-j6-groups-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR), (string) $response->getBody()];
    }
}
