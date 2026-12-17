<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountDefinitionRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDraftService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection;
use MyInvoice\Service\Tax\Nonprofit\NonprofitSourceClassificationService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentService;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\SupplierCascadeCleanup;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Zachycení podkladů J6 (stránkovaná čtečka NonprofitTaxSnapshotBatchReader) v období se společnou alokací.
 * Alokace vzniká skutečnou službou (JointAllocationService), takže kompenzace nese dimenze zdroje jako v provozu.
 * Stránkovaná čtečka musí vrátit stejné řádky a stejná zjištění jako starší čtečka (NonprofitTaxSourceRepository),
 * i když stránka obsahuje jen část poolu zdroje (limit 1 řádek). Syntetická data, rok 2026, rámec 504.
 */
final class J6JointAllocationCaptureTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $previous;
    private int $next;
    private int $actor;
    private array $catalog;
    private array $accounts = [];
    private array $cells = [];
    private ?int $key = null;
    private ?Connection $other = null;
    private JointAllocationPreviewService $preview;
    private JointAllocationService $allocations;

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
        $periods = new AccountingPeriodRepository($this->db);
        $this->previous = $periods->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        $this->period = $periods->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->next = $periods->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'1900-01-01','cz_504')")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier, '2026-01-01');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Syntetický druh činnosti']);
        $kind = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('221','518')");
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(2, $this->accounts, 'Osnova 504 musí mít účty 221 a 518.');
        $subject = $this->catalog['tax_regime']['values']['subject'];
        $this->cells = [
            ['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $kind, 'tax_regime' => $subject, 'weight' => '3'],
            ['activity' => $this->catalog['activity']['values']['economic'], 'activity_kind' => $kind, 'tax_regime' => $subject, 'weight' => '2'],
        ];
        $this->preview = new JointAllocationPreviewService($this->db);
        $this->allocations = new JointAllocationService($this->db, new JointAllocationJournalAdapter($this->container->get(JournalEntryRepository::class)));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
        if ($this->other !== null) {
            if ($this->other->pdo()->inTransaction()) $this->other->pdo()->rollBack();
            $this->other->close();
            foreach (['joint_allocation_source_claims', 'joint_allocation_cancellations', 'joint_allocation_batches', 'journal_entries'] as $table) {
                $this->pdo->prepare("DELETE FROM {$table} WHERE supplier_id=?")->execute([$this->supplier]);
            }
            SupplierCascadeCleanup::delete($this->pdo, $this->supplier);
        }
    }

    /**
     * Zachycení pro výpočet (current read) drží zámek nároku zdroje: souběžné zrušení provedené alokace i nové provedení
     * zrušené (zatím bez nároku) počká, místo aby změnilo pool mezi stránkami jednoho zachycení.
     */
    #[DataProvider('lockedPoolRows')]
    public function testCurrentReadLocksPoolOfTheSource(bool $reallocate): void
    {
        $source = $this->post('100.00', false);
        $cancelled = $this->allocate($source, 'apply-first');
        $this->allocations->cancel($this->supplier, ['batch_id' => $cancelled['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        if ($reallocate) $this->allocate($source, 'apply-second', '2026-07-02');
        $this->pdo->commit();
        $this->other = Connection::withoutSharedTestConnection(static fn (): Connection => Bootstrap::buildContainer()->get(Connection::class));
        $writer = $this->other->pdo();
        $writer->exec('SET SESSION innodb_lock_wait_timeout=1');

        $this->pdo->beginTransaction();
        $page = $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->period, null, 500, true);
        self::assertSame(!$reallocate, isset(array_column($page->rows, null, 'id')['line:' . $source]), 'Pool je nulový jen po novém provedení.');
        [$what, $sql, $params] = $reallocate ? ['Zrušení nároku', 'DELETE FROM joint_allocation_source_claims WHERE supplier_id=? AND line_id=?', [$this->supplier, $source]]
            : ['Nový nárok', 'INSERT INTO joint_allocation_source_claims(supplier_id,line_id,batch_id) VALUES(?,?,?)', [$this->supplier, $source, $cancelled['id']]];
        $writer->beginTransaction();
        $error = null;
        try { $writer->prepare($sql)->execute($params); }
        catch (\PDOException $e) { $error = (int) $e->errorInfo[1]; }
        $writer->rollBack();
        self::assertSame(1205, $error, $what . ' zdroje čeká na dokončení zachycení.');
        $this->pdo->rollBack();
    }

    /**
     * Zachycení uvnitř transakce vlastníka (kapitálový důkaz, alokace) nezneplatní jeho savepoint: dotazy čtečky musí
     * sledování transakčních příkazů (LoggingPdo) rozpoznat jako běžné, jinak by vlastník odmítl pokračovat.
     */
    public function testCurrentReadKeepsOwnerSavepointEpoch(): void
    {
        $source = $this->post('100.00', false);
        $cancelled = $this->allocate($source, 'apply-first');
        $this->allocations->cancel($this->supplier, ['batch_id' => $cancelled['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $this->allocate($source, 'apply-second', '2026-07-02');
        $this->pdo->exec('SAVEPOINT j6_owner_epoch');
        $epoch = \MyInvoice\Infrastructure\Database\TransactionSavepointToken::capture($this->pdo, 'j6_owner_epoch');
        $this->container->get(NonprofitTaxSnapshotBatchReader::class)->page($this->supplier, $this->period, null, 500, true);
        self::assertTrue($epoch->current($this->pdo), 'Epocha savepointu vlastníka po zachycení platí.');
    }

    public static function lockedPoolRows(): array
    {
        return ['nové provedení' => [true], 'jen zrušení' => [false]];
    }

    /**
     * Dřív zachycení se společnou alokací v období padlo chybou serveru (volání neexistující metody). Podklad
     * obsahuje jen cíle alokací; zdroj a kompenzace s nulovým součtem do něj nevstupují (jako ve starší čtečce),
     * ať zdroj dimenze nemá, nebo má.
     */
    public function testCaptureWithJointAllocationReturnsOnlyTargets(): void
    {
        foreach ([false, true] as $dimensions) $this->allocate($this->post('100.00', $dimensions), 'apply-' . (int) $dimensions);
        [$status, $body] = $this->http('POST', '/periods/' . $this->period . '/nonprofit-tax/draft', ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
        [$rows, $findings] = $this->paged(500);
        self::assertSame([], $findings);
        self::assertSame([6000, 4000, 6000, 4000], array_values(array_column($rows, 'amount_cents')));
        foreach ($rows as $row) self::assertSame(['target', false], [$row['allocation']['role'] ?? null, $row['neutral']]);
        $this->assertSameAsLegacy(4);
    }

    /**
     * Zrušená a znovu provedená alokace téhož zdroje v jednom období: pool zdroje tvoří všechny dávky (zdroj,
     * kompenzace obou dávek a kompenzace zrušení) a má nulový součet, takže nevstupuje nikdo z nich. Pool jen
     * po dávce by vrátil kompenzaci zrušené dávky a její zrušení jako dva řádky k rozhodnutí.
     */
    public function testReallocationAfterCancellationMatchesLegacyReader(): void
    {
        $source = $this->post('100.00', false);
        $first = $this->allocate($source, 'apply-first');
        $this->allocations->cancel($this->supplier, ['batch_id' => $first['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-first']);
        $this->allocate($source, 'apply-second', '2026-07-02');
        // Dohledání zrušených dávek podle zdroje (JSON_OVERLAPS) spoléhá na celočíselné id ve snímku dávky.
        $stmt = $this->pdo->prepare("SELECT DISTINCT JSON_TYPE(JSON_EXTRACT(snapshot_json, '$.plan.sources[0].source_line_id')) FROM joint_allocation_batches WHERE supplier_id=?");
        $stmt->execute([$this->supplier]);
        self::assertSame(['INTEGER'], $stmt->fetchAll(PDO::FETCH_COLUMN));
        [$rows, $findings] = $this->paged(500);
        self::assertSame([], $findings);
        self::assertSame(['target', 'target', 'cancellation_target', 'cancellation_target', 'target', 'target'],
            array_values(array_map(static fn (array $row): string => $row['allocation']['role'], $rows)));
        $this->assertSameAsLegacy(6);
    }

    /**
     * Alokace loňského nákladu provedená v prosinci, zrušená a znovu provedená v lednu: v tomto roce je z poolu zdroje
     * jen zrušení kompenzace a nová kompenzace (součet nula), takže nevstupují. Stránka s novou kompenzací zrušenou
     * dávku sama nenačte; bez jejího dohledání by kompenzace vstoupila jako řádek a zrušení ne (podle hranice stránky).
     */
    public function testReallocationAcrossYearEndMatchesLegacyReader(): void
    {
        $source = $this->post('100.00', false, '2025-06-01');
        $first = $this->allocate($source, 'apply-first', '2025-12-31');
        $this->allocations->cancel($this->supplier, ['batch_id' => $first['id'], 'target_date' => '2026-01-05',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-first']);
        $this->allocate($source, 'apply-second', '2026-01-06');
        [$rows, $findings] = $this->paged(500);
        self::assertSame([], $findings);
        self::assertSame(['cancellation_target', 'cancellation_target', 'target', 'target'],
            array_values(array_map(static fn (array $row): string => $row['allocation']['role'], $rows)));
        $this->assertSameAsLegacy(4);
    }

    /**
     * Alokace zrušená až v příštím roce (chyba v klíči zjištěná při přípravě J6): v roce alokace má pool zdroje nulový
     * součet a nevstupuje. Stránka se samotným zdrojem dávku nezná (nárok se zrušením smazal); bez jejího dohledání by
     * zdroj vstoupil jako běžný náklad vedle cílů, tedy náklad dvakrát.
     */
    public function testAllocationCancelledNextYearKeepsSourceOutOfThisYear(): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2027-01-05',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows] = $this->paged(1);
        self::assertArrayNotHasKey('line:' . $source, $rows);
        $this->assertSameAsLegacy(2);
        // V roce zrušení je jen zrušení kompenzace (pool bez zdroje, nenulový) a zrušení cílů: vstupují jako řádky.
        $this->assertSameAsLegacy(3, $this->next);
    }

    /**
     * Nedaňový zdroj (účet s neuznatelným nákladem): cíle alokace přebírají neuznatelnost a původ zdroje v obou čtečkách.
     */
    public function testTargetsKeepNonDeductibleOriginOfSource(): void
    {
        $this->pdo->prepare("UPDATE chart_of_accounts SET tax_deductibility='non_deductible' WHERE supplier_id=? AND id=?")
            ->execute([$this->supplier, $this->accounts['518']]);
        $source = $this->post('100.00', true);
        $this->allocate($source, 'apply');
        [$rows] = $this->paged(500);
        self::assertSame([[true, $source], [true, $source]], array_values(array_map(static fn (array $row): array => [$row['mandatory_non_deductible'], $row['origin']['line_id']], $rows)));
        $this->assertSameAsLegacy(2);
    }

    /**
     * Loňský zdroj alokovaný letos a potom změněný v deníku: stránka zdroj nečte (je mimo období), ale ověří ho jako původ
     * cílů proti neměnné alokaci; obě čtečky zachycení odmítnou 409.
     */
    public function testCaptureRefusesLastYearSourceChangedInLedger(): void
    {
        $source = $this->post('100.00', true, '2025-06-01');
        $this->allocate($source, 'apply', '2026-01-06');
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount-1 WHERE id=? AND supplier_id=?')->execute([$source, $this->supplier]);
        $this->assertBothRefuseJointChanged();
    }

    /**
     * Loňský náklad alokovaný letos: zdroj je mimo období, takže letošní kompenzace pool nevynuluje a vstupuje jako běžný
     * řádek s dimenzemi zdroje (bez dimenzí se zjištěními, která klasifikace nedoplní: zápis modulu). Shodně se starší čtečkou.
     */
    #[DataProvider('sourceDimensions')]
    public function testLastYearSourceAllocatedThisYearMatchesLegacyReader(bool $dimensions): void
    {
        $source = $this->post('100.00', $dimensions, '2025-12-15');
        $batch = $this->allocate($source, 'apply', '2026-01-06');
        [$rows] = $this->paged(500);
        self::assertArrayHasKey('line:' . $this->allocationLines($batch, 'compensation')[0], $rows);
        $this->assertSameAsLegacy(3);
    }

    /**
     * Jedna dávka se dvěma zdroji zrušená a znovu provedená jen pro první zdroj: pool prvního zdroje je nulový a nevstupuje,
     * pool druhého (zdroj, kompenzace a její zrušení) nulový není a vstupuje celý. Pool se počítá po zdrojích, ne po dávkách.
     */
    public function testBatchWithTwoSourcesReallocatingOneMatchesLegacyReader(): void
    {
        $first = $this->post('100.00', false);
        $second = $this->post('50.00', true);
        $batch = $this->allocate([$first, $second], 'apply-both');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-both']);
        $this->allocate($first, 'apply-first', '2026-07-02');
        [$rows] = $this->paged(1);
        self::assertArrayNotHasKey('line:' . $first, $rows);
        self::assertArrayHasKey('line:' . $second, $rows);
        $this->assertSameAsLegacy(13);
    }

    /**
     * Ručně změněné členění cíle alokace: obě čtečky hlásí u řádku `joint_dimensions_changed` (starší jednou za každou
     * změněnou osu, stránkovaná jednou za řádek; počet zjištění se tu liší, řádek a kód ne).
     */
    public function testChangedTargetDimensionsAreReportedByBothReaders(): void
    {
        $source = $this->post('100.00', false);
        $batch = $this->allocate($source, 'apply');
        $target = $this->allocationLines($batch, 'target')[0];
        $this->pdo->prepare("UPDATE journal_entry_line_dimensions SET assignment_origin='explicit', assignment_origin_ref=NULL WHERE supplier_id=? AND line_id=?")
            ->execute([$this->supplier, $target]);
        $unique = static fn (array $findings): array => array_values(array_unique(array_map(static fn (array $f): string => $f['line_id'] . ':' . $f['code'], $findings)));
        [, $legacy] = $this->legacy();
        self::assertSame([$target . ':joint_dimensions_changed'], $unique($legacy));
        foreach ([500, 1] as $limit) self::assertSame($unique($legacy), $unique($this->paged($limit)[1]));
    }

    /**
     * Koncept s rozhodnutím o nákladu, který se potom alokuje: zdroj z podkladu zmizí (neutrální pool), obnova konceptu
     * rozhodnutí odloží jako `vanished` a cíle nabídne jako nové řádky; žádná chyba ani tiché převzetí rozhodnutí.
     */
    public function testDecisionOnCostAllocatedLaterVanishesOnRestore(): void
    {
        $source = $this->post('100.00', true);
        $drafts = $this->container->get(J6AssessmentDraftService::class);
        $draft = $drafts->openCurrent($this->supplier, $this->period, ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy'], null, $this->actor);
        $draft = $drafts->patchDecisions($this->supplier, $this->period, $draft['id'], $draft['revision_no'], [['source_id' => 'line:' . $source,
            'payload' => ['title' => 'cost', 'evidence' => 'Syntetický doklad', 'legal_basis' => 'Syntetický § 24', 'deductible_cents' => 0]]], [], $this->actor);
        $this->allocate($source, 'apply');
        $preview = $drafts->restorePreview($this->supplier, $this->period, $draft['id'], $draft['revision_no'], null, null, $this->actor);
        self::assertTrue($preview['source_changed']);
        self::assertSame([0, 1, 2], [$preview['counts']['carried'], $preview['counts']['vanished'], $preview['counts']['new']]);
    }

    /**
     * Loňský zdroj na účtu, jehož definice platí až od letoška: původ letošních cílů nejde doložit, obě čtečky odmítnou 409
     * (stránkovaná ho čte mimo období přes filtr definic stejně jako starší čtečka původ cíle).
     */
    public function testLastYearSourceWithoutEffectiveAccountDefinitionIsRefusedLikeLegacyReader(): void
    {
        $source = $this->post('100.00', true, '2025-12-15');
        $this->allocate($source, 'apply', '2026-01-06');
        $this->defineAccountFrom('518', '2026-01-01');
        $this->assertBothRefuseJointChanged();
    }

    /**
     * Zrušená alokace bez nového provedení: pool zdroje nemá nulový součet, takže zdroj, kompenzace i její zrušení
     * vstupují jako běžné řádky s vlastními dimenzemi (starší čtečka je tak čte vždy). Kompenzace nese dimenze zdroje,
     * nejsou to dimenze modulu alokace, proto se nesmí hlásit jako změněné členění alokace (`joint_dimensions_changed`).
     */
    #[DataProvider('sourceDimensions')]
    public function testCancelledAllocationReadsPoolLinesLikeLegacyReader(bool $dimensions): void
    {
        $source = $this->post('100.00', $dimensions);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows, $findings] = $this->paged(500);
        self::assertArrayHasKey('line:' . $source, $rows);
        self::assertNotContains('joint_dimensions_changed', array_column($findings, 'code'));
        $expected = [];
        if (!$dimensions) foreach ([$source, ...$this->allocationLines($batch, 'compensation')] as $line) {
            foreach (['missing_activity', 'missing_activity_kind', 'missing_tax_regime'] as $code) $expected[] = ['line_id' => $line, 'code' => $code];
        }
        self::assertSame(self::sorted($expected), self::sorted(array_values(array_filter($findings, static fn (array $f): bool => str_starts_with($f['code'], 'missing_')))));
        // Řádky poolu nesou původ členění z vlastních dimenzí (vstupuje do otisku faktu) stejně jako ve starší čtečce.
        $legacy = array_column($this->container->get(NonprofitTaxAssessmentService::class)->read($this->supplier, $this->period)['snapshot']['sources'], null, 'id');
        foreach ([$source, ...$this->allocationLines($batch, 'compensation')] as $line) {
            self::assertSame(J6SourceFactProjection::of($legacy['line:' . $line])['provenance'], J6SourceFactProjection::of($rows['line:' . $line])['provenance']);
        }
        $this->assertSameAsLegacy(7);
    }

    /**
     * Zdroj a kompenzace zrušené alokace bez dimenzí jsou běžné řádky, ne řádky z alokace (`allocation` null jako ve starší
     * čtečce), takže je hromadná klasifikace zdrojů nabídne; s projekcí v `allocation` by je tiše přeskočila. Zdroj doplní,
     * zápisy modulu alokace (kompenzace a její zrušení) odmítne s důvodem ve výsledku, zjištění u nich zůstanou v obou čtečkách.
     */
    public function testCancelledAllocationPoolLinesCanBeClassifiedInBulk(): void
    {
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled=1 WHERE id=?')->execute([$this->supplier]);
        $source = $this->post('100.00', false);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows] = $this->paged(500);
        $pool = [$source, ...$this->allocationLines($batch, 'compensation')];
        foreach ($pool as $line) self::assertNull($rows['line:' . $line]['allocation']);
        $classification = $this->container->get(NonprofitSourceClassificationService::class);
        $body = ['filter' => ['accounts' => ['518']], 'values' => array_intersect_key($this->cells[0], array_flip(['activity', 'activity_kind', 'tax_regime']))];
        $preview = $classification->preview($this->supplier, $this->period, $body);
        self::assertEqualsCanonicalizing($pool, array_column($preview['sample'], 'line_id'));
        $result = $classification->apply($this->supplier, $this->period, $body, $preview['plan_hash'], 'Syntetické rozhodnutí', $this->actor);
        self::assertSame([1, 2], [$result['changed_lines'], $result['skipped_lines']]);
        [, $findings] = $this->paged(500);
        self::assertEqualsCanonicalizing(array_slice($pool, 1), array_values(array_unique(array_column(
            array_filter($findings, static fn (array $f): bool => str_starts_with($f['code'], 'missing_')), 'line_id'))));
        $this->assertSameAsLegacy(7);
    }

    public static function sourceDimensions(): array
    {
        return ['zdroj bez dimenzí' => [false], 'zdroj s dimenzemi' => [true]];
    }

    /**
     * Řádek alokace, který v deníku nesouhlasí s neměnnou alokací (zdroj, kompenzace i cíl), zachycení odmítne 409
     * stejně jako starší čtečka, ne chybou serveru ani tichým převzetím změněné částky.
     */
    #[DataProvider('changedRoles')]
    public function testCaptureRefusesAllocationLineChangedInLedger(string $role): void
    {
        $source = $this->post('100.00', false);
        $batch = $this->allocate($source, 'apply');
        if ($role === 'cancellation_compensation') $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $compensations = $this->allocationLines($batch, 'compensation');
        $line = ['source' => $source, 'compensation' => $compensations[0], 'cancellation_compensation' => $compensations[1] ?? 0,
            'target' => $this->allocationLines($batch, 'target')[0]][$role];
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount-1 WHERE id=? AND supplier_id=?')->execute([$line, $this->supplier]);
        $this->assertBothRefuseJointChanged();
    }

    /** Dávka s nárokem bez alokačního zápisu (allocation_incomplete): obě čtečky ji přeskočí a zdroj čtou běžně. */
    public function testClaimedBatchWithoutEntryIsSkippedLikeLegacyReader(): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->pdo->prepare('UPDATE joint_allocation_batches SET journal_entry_id=NULL WHERE supplier_id=? AND id=?')->execute([$this->supplier, $batch['id']]);
        $this->assertSameAsLegacy(4);
    }

    /** Chybějící řádek neměnného alokačního zápisu: obě čtečky 409, stránkovaná dřív 500 (výjimka modulu alokací). */
    public function testCaptureRefusesMissingAllocationLine(): void
    {
        $batch = $this->allocate($this->post('100.00', false), 'apply');
        $target = $this->allocationLines($batch, 'target')[0];
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=?')->execute([$this->supplier, $target]);
        $this->pdo->prepare('DELETE FROM journal_entry_lines WHERE supplier_id=? AND id=?')->execute([$this->supplier, $target]);
        $this->assertBothRefuseJointChanged();
        // Veřejná hlavička podkladů i souhrn období čtou stránkovanou čtečkou, čtení podkladů starší (všude OpenAPI 409).
        foreach (['source', 'summary', ''] as $route) {
            [$status, $body] = $this->http('GET', rtrim('/periods/' . $this->period . '/nonprofit-tax/' . $route, '/'));
            self::assertSame([409, 'nonprofit_tax_joint_changed'], [$status, $body['error']['code'] ?? null], $route);
        }
    }

    /**
     * Známý limit (shodně se starší čtečkou v masteru): po zrušení alokace modul alokací dovolí zdrojový zápis odúčtovat, přepsat
     * i změnit, zrušená dávka ale v období zůstává a původ jejích cílů pak nejde doložit. Zachycení odmítne 409, nepočítá tiše.
     */
    #[DataProvider('changedSourceOfCancelledAllocation')]
    public function testChangedSourceOfCancelledAllocationIsRefusedLikeLegacyReader(bool $purge, bool $rebook = false, bool $rewrite = false): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        if ($rewrite) {
            // Přeúčtování zdrojového dokladu (PostingService::rewriteExisting): zápis zůstane, řádky dostanou nová id.
            $entry = $this->pdo->query("SELECT e.* FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id={$source}")->fetch(PDO::FETCH_ASSOC);
            $dimensions = [];
            foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) $dimensions[$this->catalog[$axis]['id']] = $this->cells[0][$axis];
            $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)->replace((int) $entry['id'], ['supplier_id' => $this->supplier,
                'period_id' => (int) $entry['period_id'], 'entry_date' => $entry['entry_date'], 'description' => $entry['description'],
                'source_type' => $entry['source_type'], 'posted_at' => $entry['posted_at']],
                [['account_id' => $this->accounts['518'], 'side' => 'debit', 'amount' => '100.00', 'dimensions' => $dimensions,
                    'dimension_origins' => array_fill_keys(array_keys($dimensions), ['origin' => 'explicit', 'ref' => null])],
                    ['account_id' => $this->accounts['221'], 'side' => 'credit', 'amount' => '100.00']]);
            self::assertFalse($this->pdo->query("SELECT 1 FROM journal_entry_lines WHERE id={$source}")->fetchColumn(), 'Přepis zápisu dává řádkům nová id.');
            $this->assertBothRefuseJointChanged();
            return;
        }
        if ($rebook) {
            // Přeúčtování zdroje službou deníku: guard alokací po zrušení (bez nároku) změnu pustí.
            $entry = $this->pdo->query("SELECT e.id, e.row_version FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id={$source}")->fetch(PDO::FETCH_ASSOC);
            $other = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code LIKE '5%'
                AND id<>{$this->accounts['518']} AND is_active=1 ORDER BY account_code LIMIT 1")->fetchColumn();
            self::assertGreaterThan(0, $other);
            $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)->reassignLineAccounts((int) $entry['id'], $this->supplier,
                (int) $entry['row_version'], [$source], $other);
            $this->assertBothRefuseJointChanged();
            return;
        }
        if (!$purge) {
            $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)')
                ->execute([$this->supplier, $source]);
            $this->assertBothRefuseJointChanged();
            return;
        }
        $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id={$source}")->fetchColumn();
        $this->container->get(\MyInvoice\Service\Accounting\DocumentJournalPurge::class)->purgeEntry($this->supplier, $entry, 'manual', null,
            ['user_id' => $this->actor], 'Syntetická oprava dokladu', false, static function (): void {});
        self::assertFalse($this->pdo->query("SELECT 1 FROM journal_entry_lines WHERE id={$source}")->fetchColumn(), 'Zdroj zrušené alokace jde odúčtovat.');
        $this->assertBothRefuseJointChanged();
    }

    public static function changedSourceOfCancelledAllocation(): array
    {
        return ['odúčtování' => [true], 'změna částky' => [false], 'přeúčtování na jiný účet' => [false, true],
            'přepis zápisu s novými id' => [false, false, true]];
    }

    public static function changedRoles(): array
    {
        return ['zdroj' => ['source'], 'kompenzace' => ['compensation'], 'kompenzace zrušení' => ['cancellation_compensation'], 'cíl' => ['target']];
    }

    /**
     * Zdroj na účtu, jehož definice k datu zdroje ještě neplatí, filtr definic účtů vyřadí, takže původ cílů
     * nejde doložit: obě čtečky zachycení odmítnou 409. Dřív stránkovaná čtečka spadla na chybějícím řádku poolu
     * chybou typu a původ cíle by tiše převzala z cíle samotného.
     */
    public function testSourceWithoutEffectiveAccountDefinitionIsRefusedLikeLegacyReader(): void
    {
        $source = $this->post('100.00', true);
        $this->allocate($source, 'apply');
        $this->defineAccountFrom('518', '2026-06-15');
        $this->assertBothRefuseJointChanged();
    }

    private function defineAccountFrom(string $code, string $from): void
    {
        $row = $this->pdo->query("SELECT * FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='{$code}'")->fetch(PDO::FETCH_ASSOC);
        $definition = AccountDefinitionRepository::definition($row);
        $this->pdo->prepare('INSERT INTO accounting_account_definition_history (supplier_id, account_id, effective_from, name, normal_side, tax_deductibility, is_active, definition_json, definition_hash, evidence, recorded_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))')->execute([
            $this->supplier, (int) $row['id'], $from, ...array_values($definition),
            AccountDefinitionRepository::encode($definition),
            AccountDefinitionRepository::definitionHash($this->supplier, (int) $row['id'], $from, $definition), 'Syntetický test',
        ]);
    }

    private function assertBothRefuseJointChanged(): void
    {
        foreach (['paged' => fn () => $this->paged(500), 'paged po řádku' => fn () => $this->paged(1), 'legacy' => fn () => $this->legacy()] as $reader => $read) {
            try {
                $read();
                self::fail($reader . ': zachycení muselo alokaci odmítnout.');
            } catch (NonprofitTaxAssessmentException $e) {
                self::assertSame(['nonprofit_tax_joint_changed', 409], [$e->errorCode, $e->httpStatus], $reader);
            }
        }
    }

    /** @return list<int> řádky alokačního zápisu (kompenzace = první řádek, cíle = ostatní) a zrušení, pokud existuje */
    private function allocationLines(array $batch, string $role): array
    {
        $out = [];
        $stmt = $this->pdo->prepare('SELECT entry_id, line_no, id FROM journal_entry_lines WHERE supplier_id=? AND entry_id IN (?, ?) ORDER BY id');
        $stmt->execute([$this->supplier, $batch['journal_entry_id'], $this->cancellationEntry($batch['id']) ?? 0]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) if (((int) $line['line_no'] === 0) === ($role === 'compensation')) $out[] = (int) $line['id'];
        return $out;
    }

    private function cancellationEntry(int $batch): ?int
    {
        $stmt = $this->pdo->prepare('SELECT reversal_entry_id FROM joint_allocation_cancellations WHERE supplier_id=? AND batch_id=?');
        $stmt->execute([$this->supplier, $batch]);
        $entry = $stmt->fetchColumn();
        return $entry === false || $entry === null ? null : (int) $entry;
    }

    /**
     * Stejné řádky (id, částka, činnost, druh, režim, neuznatelnost, původ) a zjištění jako starší čtečka, při celé stránce
     * i po jednom řádku; otisk faktů řádku (J6SourceFactProjection) nezávisí na hranici stránky.
     */
    private function assertSameAsLegacy(int $expectedRows, ?int $period = null): void
    {
        [$legacyRows, $legacyFindings] = $this->legacy($period);
        self::assertCount($expectedRows, $legacyRows);
        $hashes = [];
        foreach ([500, 1] as $limit) {
            [$rows, $findings] = $this->paged($limit, $period);
            self::assertSame($legacyRows, array_map(self::facts(...), $rows), 'Řádky, limit stránky ' . $limit);
            self::assertSame($legacyFindings, $findings, 'Zjištění, limit stránky ' . $limit);
            $hashes[$limit] = array_map(J6SourceFactProjection::hash(...), $rows);
        }
        self::assertSame($hashes[500], $hashes[1], 'Otisk faktů řádku nezávisí na stránce.');
    }

    private static function facts(array $row): array
    {
        $facts = array_intersect_key($row, array_flip(['id', 'amount_cents', 'activity', 'activity_kind_id', 'tax_regime', 'mandatory_non_deductible']));
        $facts['origin'] = (int) $row['origin']['line_id'];
        ksort($facts);
        return $facts;
    }

    /** @return array{0: array<string,array>, 1: list<array{line_id:int,code:string}>} */
    private function paged(int $limit, ?int $period = null): array
    {
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $rows = $findings = [];
        $cursor = null;
        do {
            $page = $reader->page($this->supplier, $period ?? $this->period, $cursor, $limit);
            foreach ($page->rows as $row) $rows[$row['id']] = $row;
            foreach ($page->findings as $finding) $findings[] = ['line_id' => (int) $finding['line_id'], 'code' => $finding['code']];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted($findings)];
    }

    private function legacy(?int $period = null): array
    {
        $snapshot = $this->container->get(NonprofitTaxAssessmentService::class)->read($this->supplier, $period ?? $this->period)['snapshot'];
        $rows = [];
        foreach ($snapshot['sources'] as $row) $rows[$row['id']] = self::facts($row);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted(array_map(static fn (array $f): array => ['line_id' => (int) $f['line_id'], 'code' => $f['code']], $snapshot['findings']))];
    }

    private static function sorted(array $findings): array
    {
        usort($findings, static fn (array $a, array $b): int => [$a['line_id'], $a['code']] <=> [$b['line_id'], $b['code']]);
        return $findings;
    }

    /** Zaúčtovaný náklad 518 proti 221; řádek 518 s dimenzemi (hlavní činnost, druh, předmět daně) nebo bez nich. */
    private function post(string $amount, bool $dimensions, string $date = '2026-06-01'): int
    {
        // Přímo, bez kontroly povinných dimenzí při zaúčtování: zdroj bez dimenzí je typický převzatý společný náklad.
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description) VALUES(?,?,?,'manual','Syntetický společný náklad')")
            ->execute([$this->supplier, $date < '2026-01-01' ? $this->previous : ($date < '2027-01-01' ? $this->period : $this->next), $date]);
        $entry = (int) $this->pdo->lastInsertId();
        $line = 0;
        foreach ([['518', 'debit'], ['221', 'credit']] as $no => [$account, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $no, $this->accounts[$account], $side, $amount]);
            if ($no === 0) $line = (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
        if ($dimensions) {
            foreach (['activity' => $this->cells[0]['activity'], 'activity_kind' => $this->cells[0]['activity_kind'],
                'tax_regime' => $this->cells[0]['tax_regime']] as $axis => $value) {
                $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                    ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
            }
        }
        return $line;
    }

    /** Společná alokace zdroje 3 : 2 do hlavní a hospodářské činnosti skutečnou službou. */
    private function allocate(int|array $source, string $idempotency, string $date = '2026-06-30'): array
    {
        $this->key ??= (new JointAllocationKeyRepository($this->db))->create($this->supplier, 'SYN', 'Syntetický klíč', [
            'valid_from' => '2025-01-01', 'valid_to' => '2028-01-01', 'basis' => 'fixed', 'explanation' => 'Syntetický klíč', 'cells' => $this->cells,
        ])['id'];
        $sources = (array) $source;
        $preview = $this->preview->preview($this->supplier, $this->key, $date, $sources);
        return $this->allocations->apply($this->supplier, ['key_version_id' => $this->key, 'target_date' => $date, 'source_line_ids' => $sources,
            'preview_hash' => $preview['preview_hash'], 'idempotency_key' => $idempotency, 'reason' => 'Syntetická alokace']);
    }

    private function http(string $method, string $path, array $body = []): array
    {
        $app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $this->container);
        \MyInvoice\Routes::register($app);
        $app->add($this->container->get(CsrfMiddleware::class));
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/accounting' . $path)
            ->withParsedBody($body)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-j6-joint-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(123, 'Synthetic J6', 'staff', true,
                ['accounting' => 1, 'accounting.periods.close' => 2]))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')->withHeader('X-CSRF-Token', 'synthetic-j6-joint-csrf');
        $response = $app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
