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
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Service\Tenant\TenantDomainContext;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\J6GoldenNormalizer;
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
     * po dávce by vrátil kompenzaci zrušené dávky a její zrušení jako dva řádky k rozhodnutí. Podle pravidel
     * fund-gifts.v1 (potvrzené revize) vstupují cíle zrušené dávky i jejich zrušení; nejnovější pravidla zrušenou
     * dávku vyřadí celou (vyrovná se v téže buňce), zůstanou cíle nového provedení.
     */
    #[DataProvider('rules')]
    public function testReallocationAfterCancellationMatchesLegacyReader(string $rules): void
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
        $earlier = !J6SourceRules::cancelledAllocations($rules);
        [$rows, $findings] = $this->paged(500, null, $rules);
        self::assertSame([], $findings);
        self::assertSame($earlier ? ['target', 'target', 'cancellation_target', 'cancellation_target', 'target', 'target'] : ['target', 'target'],
            array_values(array_map(static fn (array $row): string => $row['allocation']['role'], $rows)));
        if (!$earlier) self::assertSame([6000, 4000], array_values(array_column($rows, 'amount_cents')));
        $this->assertSameAsLegacy($earlier ? 6 : 2, null, $rules);
    }

    /**
     * Alokace loňského nákladu provedená v prosinci, zrušená (starší data) a znovu provedená v lednu: v tomto roce je z poolu zdroje
     * jen zrušení kompenzace a nová kompenzace (součet nula), takže nevstupují. Stránka s novou kompenzací zrušenou
     * dávku sama nenačte; bez jejího dohledání by kompenzace vstoupila jako řádek a zrušení ne (podle hranice stránky).
     */
    public function testReallocationAcrossYearEndMatchesLegacyReader(): void
    {
        $source = $this->post('100.00', false, '2025-06-01');
        $first = $this->allocate($source, 'apply-first', '2025-12-31');
        $this->cancelInNextYear($first['id'], 'cancel-first', '2025-12-31', '2026-01-05', $this->period);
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
        $this->cancelInNextYear($batch['id'], 'cancel');
        [$rows] = $this->paged(1);
        self::assertArrayNotHasKey('line:' . $source, $rows);
        $this->assertSameAsLegacy(2);
        // V roce zrušení je jen zrušení kompenzace (pool bez zdroje, nenulový) a zrušení cílů: vstupují jako řádky.
        $this->assertSameAsLegacy(3, $this->next);
    }

    /**
     * Zdroj alokace zrušené v dalším roce, který se po zrušení stornoval v roce alokace: v roce alokace zdroj s kompenzací
     * tvoří neutrální pool, takže pár zdroje a jeho storna neutrální není (J6ReversedPairs vylučuje zdroj zrušené dávky).
     * Zrcadlo zdroje zůstává řádkem a rok se čte stejně jako podle předchozí verze pravidel; jinak by se náklad odečetl.
     */
    public function testReversedSourceOfAllocationCancelledNextYearIsNotNeutralPair(): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->cancelInNextYear($batch['id'], 'cancel');
        $entry = (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . $source)->fetchColumn();
        $this->container->get(\MyInvoice\Service\Accounting\PostingService::class)->reverseManual($this->supplier, $entry,
            ['entry_date' => '2026-12-31', 'posted_by' => $this->actor, 'user_id' => $this->actor]);

        $this->assertSameAsLegacy(3);
        self::assertSame($this->legacy(null, J6SourceRules::CANCELLED_ALLOCATIONS), $this->legacy());
    }

    /**
     * Řádek storna z uzavřeného roku alokovaný až v dalším roce (a alokace pak zrušená): podklady roku páru se nemění, pár
     * zůstává neutrální. Potvrzené posouzení by jinak zastaralo kvůli zápisu z dalšího roku.
     */
    public function testPairAllocatedNextYearStaysNeutral(): void
    {
        $source = $this->post('100.00', true);
        $entry = (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . $source)->fetchColumn();
        $reversal = $this->container->get(\MyInvoice\Service\Accounting\PostingService::class)->reverseManual($this->supplier, $entry,
            ['entry_date' => '2026-12-31', 'posted_by' => $this->actor, 'user_id' => $this->actor]);
        $mirror = (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id={$reversal} AND account_id={$this->accounts['518']}")->fetchColumn();
        $this->assertSameAsLegacy(0);
        $before = [$this->paged(500), $this->legacySnapshot()['input_hash']];

        $batch = $this->allocate($mirror, 'apply', '2027-01-05');
        $this->assertSameAsLegacy(0);
        self::assertSame($before, [$this->paged(500), $this->legacySnapshot()['input_hash']]);
        $this->assertSameAsLegacy(3, $this->next);

        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2027-02-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $this->assertSameAsLegacy(0);
        self::assertSame($before, [$this->paged(500), $this->legacySnapshot()['input_hash']]);
        $this->assertSameAsLegacy(0, $this->next);
    }

    /**
     * Starší data: zdroj bez dimenzí alokovaný v roce 2026 a alokace zrušená v roce 2027. V roce zrušení vstupuje
     * zrušení kompenzace s dimenzemi převzatými ze zdroje (prázdnými), zjištění missing_* nese řádek protizápisu.
     * Nejnovější pravidla ho čtou stejně jako fund-gifts.v1 (dávka zrušená v jiném období se nevyrovná); nové takové
     * zrušení modul alokací odmítne.
     */
    public function testAllocationOfUndimensionedSourceCancelledNextYearReadsAsEarlierRules(): void
    {
        $source = $this->post('100.00', false);
        $batch = $this->allocate($source, 'apply');
        $this->cancelInNextYear($batch['id'], 'cancel');
        $mirror = $this->cancellationEntry($batch['id']);
        [$rows, $findings] = $this->paged(500, $this->next);
        self::assertSame([$mirror], array_values(array_unique(array_map(fn (array $f): int => (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . (int) $f['line_id'])->fetchColumn(), $findings))));
        self::assertContains('missing_activity', array_column($findings, 'code'));
        self::assertSame([array_map(self::facts(...), $rows), $findings],
            [array_map(self::facts(...), $this->paged(500, $this->next, J6SourceRules::FUND_GIFTS)[0]), $this->paged(500, $this->next, J6SourceRules::FUND_GIFTS)[1]]);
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
     * Nejnovější pravidla zrušenou dávku vyřadí celou: zůstane druhý zdroj jako běžný řádek a cíle nového provedení prvního.
     */
    #[DataProvider('rules')]
    public function testBatchWithTwoSourcesReallocatingOneMatchesLegacyReader(string $rules): void
    {
        $first = $this->post('100.00', false);
        $second = $this->post('50.00', true);
        $batch = $this->allocate([$first, $second], 'apply-both');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-both']);
        $this->allocate($first, 'apply-first', '2026-07-02');
        [$rows] = $this->paged(1, null, $rules);
        self::assertArrayNotHasKey('line:' . $first, $rows);
        self::assertArrayHasKey('line:' . $second, $rows);
        $this->assertSameAsLegacy(J6SourceRules::cancelledAllocations($rules) ? 3 : 13, null, $rules);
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
     * Tak čtou období pravidla fund-gifts.v1, podle kterých se dál ověřují dříve potvrzené revize.
     */
    #[DataProvider('sourceDimensions')]
    public function testCancelledAllocationReadsPoolLinesLikeLegacyReader(bool $dimensions): void
    {
        $rules = J6SourceRules::FUND_GIFTS;
        $source = $this->post('100.00', $dimensions);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows, $findings] = $this->paged(500, null, $rules);
        self::assertArrayHasKey('line:' . $source, $rows);
        self::assertNotContains('joint_dimensions_changed', array_column($findings, 'code'));
        $expected = [];
        if (!$dimensions) foreach ([$source, ...$this->allocationLines($batch, 'compensation')] as $line) {
            foreach (['missing_activity', 'missing_activity_kind', 'missing_tax_regime'] as $code) $expected[] = ['line_id' => $line, 'code' => $code];
        }
        self::assertSame(self::sorted($expected), self::sorted(array_values(array_filter($findings, static fn (array $f): bool => str_starts_with($f['code'], 'missing_')))));
        // Řádky poolu nesou původ členění z vlastních dimenzí (vstupuje do otisku faktu) stejně jako ve starší čtečce.
        $legacy = array_column($this->legacySnapshot(null, $rules)['sources'], null, 'id');
        foreach ([$source, ...$this->allocationLines($batch, 'compensation')] as $line) {
            self::assertSame(J6SourceFactProjection::of($legacy['line:' . $line])['provenance'], J6SourceFactProjection::of($rows['line:' . $line])['provenance']);
        }
        $this->assertSameAsLegacy(7, null, $rules);
    }

    /**
     * Alokace zrušená v témže období bez nového provedení: řádky alokačního zápisu a jejich zrcadla ve zrušení se vyrovnají
     * v téže buňce, takže podle nejnovějších pravidel do podkladu nevstupují. Zůstane jen zdroj jako běžný řádek s vlastními
     * dimenzemi; bez dimenzí nese zjištění jen on (dřív i kompenzace v neměnném alokačním zápisu, které opravit nejde).
     */
    #[DataProvider('sourceDimensions')]
    public function testCancelledAllocationLeavesOnlyItsSource(bool $dimensions): void
    {
        $source = $this->post('100.00', $dimensions);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows, $findings] = $this->paged(500);
        self::assertSame(['line:' . $source], array_keys($rows));
        self::assertSame([10000, null], [$rows['line:' . $source]['amount_cents'], $rows['line:' . $source]['allocation']]);
        $expected = [];
        if (!$dimensions) foreach (['activity', 'activity_kind', 'tax_regime'] as $axis) {
            array_push($expected, ['line_id' => $source, 'code' => 'missing_' . $axis], ['line_id' => $source, 'code' => 'unknown_' . $axis . '_origin']);
        }
        self::assertSame(self::sorted($expected), $findings);
        self::assertEqualsCanonicalizing(array_merge($this->allocationLines($batch, 'compensation'), $this->allocationLines($batch, 'target')),
            $this->legacySnapshot()['neutral_line_ids']);
        $this->assertSameAsLegacy(1);
    }

    /**
     * Alokace loňského nákladu provedená a zrušená letos: zdroj je mimo období, páry alokace a zrušení se letos vyrovnají,
     * takže podle nejnovějších pravidel letos nevstupuje nic (dřív cíle a jejich zrušení s původem loňského zdroje).
     */
    #[DataProvider('sourceDimensions')]
    public function testLastYearSourceAllocatedAndCancelledThisYearIsNeutral(bool $dimensions): void
    {
        $source = $this->post('100.00', $dimensions, '2025-12-15');
        $batch = $this->allocate($source, 'apply', '2026-01-06');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        // Dřív: kompenzace a její zrušení tvoří nulový pool, cíle a jejich zrušení vstupují (původ loňského zdroje).
        $this->assertSameAsLegacy(4, null, J6SourceRules::FUND_GIFTS);
        [$rows, $findings] = $this->paged(1);
        self::assertSame([[], []], [$rows, $findings]);
        $this->assertSameAsLegacy(0);
    }

    /**
     * Řádek zrušené dávky s ručně změněným členěním (zrcadlo zrušení v jiné činnosti než řádek alokace) se se svým párem
     * nevyrovná v téže buňce: dávka se nevyřadí a období se čte jako podle dřívějších pravidel, se zjištěním u změněného řádku.
     */
    public function testCancelledAllocationWithChangedCellIsReadLikeEarlierRules(): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $mirror = $this->allocationLines($batch, 'target')[2];
        $this->pdo->prepare('UPDATE journal_entry_line_dimensions SET dimension_value_id=? WHERE supplier_id=? AND line_id=? AND dimension_type_id=?')
            ->execute([$this->otherActivity($mirror), $this->supplier, $mirror, $this->catalog['activity']['id']]);
        [$earlier, $earlierFindings] = $this->paged(500, null, J6SourceRules::FUND_GIFTS);
        [$rows, $findings] = $this->paged(500);
        self::assertSame(array_map(self::facts(...), $earlier), array_map(self::facts(...), $rows));
        self::assertSame($earlierFindings, $findings);
        self::assertContains(['line_id' => $mirror, 'code' => 'joint_dimensions_changed'], $findings);
        $this->assertSameAsLegacy(7);
    }

    /**
     * Zdroj s rozpadem činnosti (60 : 40), alokovaný a zrušený v témže období: kompenzace přebírá rozpad zdroje a zrcadlo
     * zrušení rozpad kompenzace, dvojice se tedy vyrovná a dávka do podkladu nevstupuje. Zůstane zdroj se zjištěními
     * k rozpadu. Se změněným rozpadem zrcadla se dvojice nevyrovná a období se čte jako podle dřívějších pravidel.
     */
    #[DataProvider('changedSplit')]
    public function testCancelledAllocationOfSplitSourceComparesSplits(bool $changeMirror): void
    {
        $source = $this->post('100.00', true);
        $activity = $this->catalog['activity']['id'];
        $this->pdo->prepare('DELETE FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=? AND dimension_type_id=?')->execute([$this->supplier, $source, $activity]);
        foreach ([[$this->cells[0]['activity'], '0.6'], [$this->cells[1]['activity'], '0.4']] as [$value, $share]) {
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimension_splits(line_id,dimension_type_id,dimension_value_id,supplier_id,share) VALUES(?,?,?,?,?)')
                ->execute([$source, $activity, $value, $this->supplier, $share]);
        }
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $compensations = $this->allocationLines($batch, 'compensation');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM journal_entry_line_dimension_splits WHERE supplier_id=? AND line_id=?');
        foreach ($compensations as $line) {
            $stmt->execute([$this->supplier, $line]);
            self::assertSame(2, (int) $stmt->fetchColumn(), 'Kompenzace i její zrušení nesou rozpad zdroje.');
        }
        if ($changeMirror) {
            $this->pdo->prepare('UPDATE journal_entry_line_dimension_splits SET share=0.5 WHERE supplier_id=? AND line_id=?')
                ->execute([$this->supplier, $compensations[1]]);
            [$earlier, $earlierFindings] = $this->paged(500, null, J6SourceRules::FUND_GIFTS);
            [$rows, $findings] = $this->paged(500);
            self::assertSame([array_map(self::facts(...), $earlier), $earlierFindings], [array_map(self::facts(...), $rows), $findings]);
            $this->assertSameAsLegacy(7);
            return;
        }
        [$rows, $findings] = $this->paged(1);
        self::assertSame(['line:' . $source], array_keys($rows));
        self::assertSame([$source], array_values(array_unique(array_column($findings, 'line_id'))));
        self::assertContains(['line_id' => $source, 'code' => 'joint_allocation_required'], $findings);
        $this->assertSameAsLegacy(1);
    }

    public static function changedSplit(): array
    {
        return ['shodný rozpad' => [false], 'změněný rozpad zrcadla' => [true]];
    }

    /** Hodnota činnosti řádku zaměněná za druhou buňku klíče (hlavní ↔ hospodářská). */
    private function otherActivity(int $line): int
    {
        $stmt = $this->pdo->prepare('SELECT dimension_value_id FROM journal_entry_line_dimensions WHERE supplier_id=? AND line_id=? AND dimension_type_id=?');
        $stmt->execute([$this->supplier, $line, $this->catalog['activity']['id']]);
        $current = (int) $stmt->fetchColumn();
        return $current === $this->cells[0]['activity'] ? $this->cells[1]['activity'] : $this->cells[0]['activity'];
    }

    /**
     * Zdroj zrušené alokace bez dimenzí je běžný řádek (`allocation` null), takže ho hromadná klasifikace zdrojů nabídne a doplní.
     * Kompenzace a její zrušení (zápisy modulu alokace, které klasifikace změnit nesmí) podle nejnovějších pravidel do podkladu
     * nevstupují, takže je nenabídne a žádné neopravitelné zjištění po klasifikaci nezůstane. Podle fund-gifts.v1 (ověření
     * dříve potvrzených revizí) zůstávají zdroj i kompenzace běžnými řádky a zjištění u kompenzací trvá jako dřív.
     */
    public function testCancelledAllocationSourceCanBeClassifiedInBulk(): void
    {
        $this->pdo->prepare('UPDATE supplier SET dimensions_enabled=1 WHERE id=?')->execute([$this->supplier]);
        $source = $this->post('100.00', false);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        [$rows] = $this->paged(500);
        self::assertSame(['line:' . $source], array_keys($rows));
        self::assertNull($rows['line:' . $source]['allocation']);
        $classification = $this->container->get(NonprofitSourceClassificationService::class);
        $body = ['filter' => ['accounts' => ['518']], 'values' => array_intersect_key($this->cells[0], array_flip(['activity', 'activity_kind', 'tax_regime']))];
        $preview = $classification->preview($this->supplier, $this->period, $body);
        self::assertSame([$source], array_column($preview['sample'], 'line_id'));
        $result = $classification->apply($this->supplier, $this->period, $body, $preview['plan_hash'], 'Syntetické rozhodnutí', $this->actor);
        self::assertSame([1, 0], [$result['changed_lines'], $result['skipped_lines']]);
        [, $findings] = $this->paged(500);
        self::assertSame([], $findings);
        $this->assertSameAsLegacy(1);
        [$earlier, $earlierFindings] = $this->paged(500, rules: J6SourceRules::FUND_GIFTS);
        $pool = [$source, ...$this->allocationLines($batch, 'compensation')];
        foreach ($pool as $line) self::assertNull($earlier['line:' . $line]['allocation']);
        self::assertEqualsCanonicalizing(array_slice($pool, 1), array_values(array_unique(array_column(
            array_filter($earlierFindings, static fn (array $f): bool => str_starts_with($f['code'], 'missing_')), 'line_id'))));
        $this->assertSameAsLegacy(7, rules: J6SourceRules::FUND_GIFTS);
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

    /**
     * Zdroje zrušených dávek období čte stránkovaná čtečka z neměnného snímku jen jednou na dávku, ne na každé stránce; id
     * zrušených dávek ale čte znovu, takže zrušení provedené po předchozím čtení najde. Výsledek je stejný jako starší čtečky.
     */
    public function testCancelledBatchSourcesAreParsedOncePerBatch(): void
    {
        $first = $this->post('100.00', true);
        $batch = (int) $this->allocate($first, 'apply')['id'];
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $sources = new \ReflectionMethod($reader, 'cancelledBatchSources');
        $stmt = $this->pdo->prepare('SELECT starts_on, ends_on FROM accounting_periods WHERE supplier_id=? AND id=?');
        $stmt->execute([$this->supplier, $this->period]);
        $period = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertSame([$batch => [$first]], $sources->invoke($reader, $this->supplier, $period));
        // Snímek se po zápisu nemění; kdyby ho čtečka parsovala znovu, umělá změna v databázi by se projevila.
        $original = $this->pdo->query("SELECT snapshot_json FROM joint_allocation_batches WHERE id={$batch}")->fetchColumn();
        $this->pdo->prepare("UPDATE joint_allocation_batches SET snapshot_json=JSON_SET(snapshot_json, '$.plan.sources[0].source_line_id', 0)
            WHERE supplier_id=? AND id=?")->execute([$this->supplier, $batch]);
        self::assertSame([$batch => [$first]], $sources->invoke($reader, $this->supplier, $period));
        $this->pdo->prepare('UPDATE joint_allocation_batches SET snapshot_json=? WHERE supplier_id=? AND id=?')->execute([$original, $this->supplier, $batch]);
        $second = $this->post('50.00', true);
        $other = (int) $this->allocate($second, 'apply-2')['id'];
        $this->allocations->cancel($this->supplier, ['batch_id' => $other, 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-2']);
        self::assertSame([$batch => [$first], $other => [$second]], $sources->invoke($reader, $this->supplier, $period),
            'Pozdější zrušení se najde.');
        $stmt->execute([$this->supplier, $this->next]);
        self::assertSame([], $sources->invoke($reader, $this->supplier, $stmt->fetch(PDO::FETCH_ASSOC)), 'Zapamatované dávky jiného období se nevrací.');
        $pool = new \ReflectionMethod($reader, 'poolBatchIds');
        self::assertSame([$other], $pool->invoke($reader, $this->supplier, [$second], $period, false), 'Jen dávky daného zdroje.');
        $this->assertSameAsLegacy(2);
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
     * Po zrušení alokace modul alokací dovolí zdrojový zápis odúčtovat, změnit, přeúčtovat i přepsat (přepis dává řádkům nová
     * id, PostingService::rewriteExisting). Podle nejnovějších pravidel se dávka zrušená v témže období vyrovná a původ jejích
     * cílů se nedokládá: zachycení projde se zdrojem tak, jak je dnes v deníku. Podle pravidel fund-gifts.v1 (ověření dříve
     * potvrzených revizí) obě čtečky dál odmítnou 409, takže revize potvrzená před změnou zdroje zastará a potvrdí se znovu
     * podle nových pravidel.
     */
    #[DataProvider('changedSourceOfCancelledAllocation')]
    public function testChangedSourceOfCancelledAllocationIsCaptured(bool $purge, bool $rebook = false, bool $rewrite = false): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel']);
        // Cílená sonda J6RevisionRules (místo čtení celého období): beze změny zdroje revize podle dřívějších pravidel platí.
        $probe = fn (): bool => $this->container->get(NonprofitTaxSnapshotBatchReader::class)->cancelledSourcesChanged($this->supplier, [$batch['id']], false);
        self::assertFalse($probe());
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
            $expected = ['line:' . (int) $this->pdo->query("SELECT id FROM journal_entry_lines WHERE entry_id={$entry['id']} AND account_id={$this->accounts['518']}")->fetchColumn() => 10000];
        } elseif ($rebook) {
            // Přeúčtování zdroje službou deníku: guard alokací po zrušení (bez nároku) změnu pustí.
            $entry = $this->pdo->query("SELECT e.id, e.row_version FROM journal_entries e JOIN journal_entry_lines l ON l.entry_id=e.id WHERE l.id={$source}")->fetch(PDO::FETCH_ASSOC);
            $other = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code LIKE '5%'
                AND id<>{$this->accounts['518']} AND is_active=1 ORDER BY account_code LIMIT 1")->fetchColumn();
            self::assertGreaterThan(0, $other);
            $this->container->get(\MyInvoice\Repository\JournalEntryRepository::class)->reassignLineAccounts((int) $entry['id'], $this->supplier,
                (int) $entry['row_version'], [$source], $other);
            $expected = ['line:' . $source => 10000];
        } elseif (!$purge) {
            $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)')
                ->execute([$this->supplier, $source]);
            $expected = ['line:' . $source => 10100];
        } else {
            $entry = (int) $this->pdo->query("SELECT entry_id FROM journal_entry_lines WHERE id={$source}")->fetchColumn();
            $this->container->get(\MyInvoice\Service\Accounting\DocumentJournalPurge::class)->purgeEntry($this->supplier, $entry, 'manual', null,
                ['user_id' => $this->actor], 'Syntetická oprava dokladu', false, static function (): void {});
            self::assertFalse($this->pdo->query("SELECT 1 FROM journal_entry_lines WHERE id={$source}")->fetchColumn(), 'Zdroj zrušené alokace jde odúčtovat.');
            $expected = [];
        }
        $this->assertBothRefuseJointChanged(J6SourceRules::FUND_GIFTS);
        self::assertTrue($probe(), 'Sonda pozná změnu, kvůli které čtečky podle fund-gifts.v1 odmítnou 409.');
        [$rows, $findings] = $this->paged(500);
        self::assertSame([], $findings);
        self::assertSame($expected, array_column($rows, 'amount_cents', 'id'));
        if ($rebook) self::assertSame([(int) $other], array_values(array_map(static fn (array $row): int => (int) $row['account_id'], $rows)), 'Přeúčtovaný zdroj má nový účet z deníku, ne účet ze snímku zrušené dávky.');
        $this->assertSameAsLegacy(count($expected));
        [$status, $body] = $this->http('POST', '/periods/' . $this->period . '/nonprofit-tax/draft', ['profile' => ['kind' => 'narrow_vpp', 'evidence' => 'Syntetické stanovy']]);
        self::assertSame(200, $status, json_encode($body));
    }

    /**
     * Potvrzené revize podle pravidel fund-gifts.v1 se ověřují proti podkladům sestaveným podle téže verze: výstup obou čteček
     * podle ní musí zůstat shodný s kódem před zavedením nejnovějších pravidel, jinak by revize v obdobích se zrušenou alokací
     * zastaraly. Fixtura je výstup čtečky z revize 693b23608 (před nejnovějšími pravidly) nad stejnými syntetickými daty;
     * vygenerovat ji jde jen tamním kódem: tento test s `J6_GOLDEN_WRITE=<soubor>`. Id jsou nahrazena pořadím výskytu.
     *
     * Data: zrušení bez nového provedení (zdroj bez dimenzí), zrušení a nové provedení, platná alokace, zrušení v dalším roce,
     * loňský zdroj alokovaný a zrušený letos; rok alokace i rok zrušení, stránky po jednom a po třech řádcích.
     */
    public function testEarlierRulesReadCancelledAllocationsAsBefore(): void
    {
        $cancelled = $this->allocate($this->post('100.00', false), 'golden-a');
        $this->allocations->cancel($this->supplier, ['batch_id' => $cancelled['id'], 'target_date' => '2026-07-01', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'golden-a-cancel']);
        $reallocated = $this->post('50.00', true);
        $first = $this->allocate($reallocated, 'golden-b');
        $this->allocations->cancel($this->supplier, ['batch_id' => $first['id'], 'target_date' => '2026-07-01', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'golden-b-cancel']);
        $this->allocate($reallocated, 'golden-b2', '2026-07-02');
        $this->allocate($this->post('80.00', true), 'golden-c');
        $nextYear = $this->allocate($this->post('30.00', true), 'golden-d');
        $this->cancelInNextYear($nextYear['id'], 'golden-d-cancel');
        $lastYear = $this->allocate($this->post('40.00', false, '2025-12-15'), 'golden-e', '2026-01-06');
        $this->allocations->cancel($this->supplier, ['batch_id' => $lastYear['id'], 'target_date' => '2026-07-01', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'golden-e-cancel']);
        $this->post('20.00', true);

        $rules = J6SourceRules::FUND_GIFTS;
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $actual = [];
        foreach (['2026' => $this->period, '2027' => $this->next] as $year => $period) {
            $actual[$year] = ['header' => $reader->header($this->supplier, $period, false, $rules)->data];
            foreach ([1, 3] as $limit) {
                $cursor = null;
                do {
                    $page = $reader->page($this->supplier, $period, $cursor, $limit, rules: $rules);
                    $actual[$year]['pages_' . $limit][] = ['rows' => $page->rows, 'findings' => $page->findings, 'next' => $page->nextCursor?->toArray()];
                    $cursor = $page->nextCursor;
                } while ($cursor !== null);
            }
            $actual[$year]['legacy'] = array_intersect_key($this->legacySnapshot($period, $rules),
                array_flip(['sources', 'findings', 'neutral_line_ids', 'source_rules']));
        }
        $legacy = $actual['2026']['legacy'];
        $json = json_encode(J6GoldenNormalizer::normalize($actual), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $write = getenv('J6_GOLDEN_WRITE');
        if (is_string($write) && $write !== '') {
            file_put_contents($write, $json);
            self::markTestIncomplete('Fixtura zapsána do ' . $write);
        }
        self::assertSame($rules, $actual['2026']['header'][J6SourceRules::KEY]);
        self::assertGreaterThan(10, count($legacy['sources']), 'Data musí dát řádky zrušených alokací, jinak test nic neověřuje.');
        self::assertSame(file_get_contents(__DIR__ . '/../../Fixtures/nonprofit-tax/j6-fund-gifts-cancelled-allocations-golden.json'), $json,
            'Podklady podle pravidel fund-gifts.v1 se liší od verze před nejnovějšími pravidly.');
    }

    /**
     * Období bez zrušené alokace (platná alokace a běžný náklad): nejnovější pravidla vrátí stejné stránky i snímek starší
     * čtečky jako fund-gifts.v1, liší se jen verze v hlavičce. Vyřazení se týká jen zrušených dávek.
     */
    public function testPeriodWithoutCancelledAllocationReadsTheSameUnderLatestRules(): void
    {
        $this->allocate($this->post('100.00', false), 'apply');
        $this->post('20.00', true);
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $read = function (string $rules) use ($reader): array {
            $pages = [];
            $cursor = null;
            do {
                $page = $reader->page($this->supplier, $this->period, $cursor, 2, rules: $rules);
                $pages[] = [$page->rows, $page->findings, $page->nextCursor?->toArray()];
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
            $header = $reader->header($this->supplier, $this->period, false, $rules)->data;
            $legacy = $this->legacySnapshot(null, $rules);
            unset($header[J6SourceRules::KEY], $legacy[J6SourceRules::KEY], $legacy['input_hash']);
            return [$pages, $header, $legacy];
        };
        self::assertSame($read(J6SourceRules::FUND_GIFTS), $read(J6SourceRules::LATEST));
        self::assertSame(J6SourceRules::LATEST, $reader->header($this->supplier, $this->period, false)->data[J6SourceRules::KEY]);
    }

    /**
     * Zdroj změněný mezi zrušením a novým provedením v témže období: snímek zrušené dávky nese původní částku, nová dávka
     * změněnou. Zrušená dávka se vyrovná a zdroj se proti jejímu snímku neověřuje ani na stránce, která zdroj nemá a dávky
     * jeho poolu dohledává (kompenzace nového provedení). Pool zdroje s novou kompenzací je nulový, vstupují jen nové cíle.
     * Podle pravidel fund-gifts.v1 obě čtečky odmítnou 409 (původ cílů zrušené dávky nesouhlasí).
     */
    public function testSourceChangedBetweenCancellationAndReallocation(): void
    {
        $source = $this->post('100.00', true);
        $first = $this->allocate($source, 'apply-first');
        $this->allocations->cancel($this->supplier, ['batch_id' => $first['id'], 'target_date' => '2026-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-first']);
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)')
            ->execute([$this->supplier, $source]);
        $this->allocate($source, 'apply-second', '2026-07-02');
        $this->assertBothRefuseJointChanged(J6SourceRules::FUND_GIFTS);
        [$rows, $findings] = $this->paged(1);
        self::assertSame([], $findings);
        self::assertSame([6060, 4040], array_values(array_column($rows, 'amount_cents')));
        $this->assertSameAsLegacy(2);
    }

    /**
     * Rozhodnutí: alokace zrušená až v dalším období (starší data, dnes modul alokací zrušení mimo období alokace odmítne)
     * se nevyrovná v žádném z nich. V roce alokace platila (cíle s původem zdroje), zrušení je událostí dalšího roku; obě
     * období čtou nejnovější pravidla stejně jako fund-gifts.v1. Zdroj změněný po takovém zrušení obě období odmítnou 409
     * stejně jako u platné alokace (nová taková zrušení modul alokací nepřipustí).
     */
    public function testCancellationInNextYearKeepsBothYearsAsEarlierRules(): void
    {
        $source = $this->post('100.00', true);
        $batch = $this->allocate($source, 'apply');
        try {
            $this->allocations->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2027-01-05',
                'reason' => 'Syntetická oprava', 'idempotency_key' => 'cancel-next']);
            self::fail('Zrušení k datu v dalším roce modul alokací odmítá.');
        } catch (\MyInvoice\Service\Accounting\Allocation\JointAllocationException $refused) {
            self::assertSame(['allocation_cancel_period', 409], [$refused->errorCode, $refused->httpStatus]);
        }
        $this->cancelInNextYear($batch['id'], 'cancel');
        foreach ([$this->period => 2, $this->next => 3] as $period => $count) {
            [$earlier, $earlierFindings] = $this->paged(500, $period, J6SourceRules::FUND_GIFTS);
            self::assertSame([array_map(self::facts(...), $earlier), $earlierFindings],
                [array_map(self::facts(...), $this->paged(500, $period)[0]), $this->paged(500, $period)[1]]);
            $this->assertSameAsLegacy($count, $period);
        }
        $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=(SELECT entry_id FROM (SELECT entry_id FROM journal_entry_lines WHERE id=?) x)')
            ->execute([$this->supplier, $source]);
        $this->assertBothRefuseJointChanged();
        $this->assertBothRefuseJointChanged(period: $this->next);
    }

    public static function changedSourcesOfNextYearCancellation(): array
    {
        return ['přeúčtovaný zdroj' => ['account', 'rebook'], 'změněná částka' => ['amount', 'support'], 'smazaný zápis zdroje' => ['missing', 'support']];
    }

    /**
     * Zdroj alokace zrušené v dalším roce (starší data), změněný dřív, než ho pojistka zamkla: obě období odmítnou 409
     * a hláška pojmenuje alokaci (datum, důvod, zrušení) a zdrojový zápis (popis, datum, účet, strana a částka v alokaci
     * a v deníku) bez interních id; id nese `error.joint` pro odkazy. Přeúčtovaný zdroj jde vrátit přeúčtováním zpět
     * (náprava `rebook`) a obě období se pak sestaví; změněnou částku ani smazaný řádek vrátit nejde (`support`).
     */
    #[DataProvider('changedSourcesOfNextYearCancellation')]
    public function testChangedSourceOfNextYearCancellationNamesAllocationAndRemedy(string $reason, string $remedy): void
    {
        $source = $this->post('100.00', true);
        $entry = (int) $this->pdo->query('SELECT entry_id FROM journal_entry_lines WHERE id=' . $source)->fetchColumn();
        $batch = $this->allocate($source, 'apply');
        $this->cancelInNextYear($batch['id'], 'cancel');
        $other = (int) $this->pdo->query("SELECT id FROM chart_of_accounts WHERE supplier_id={$this->supplier} AND account_code='501'")->fetchColumn();
        self::assertGreaterThan(0, $other, 'Osnova 504 musí mít účet 501.');
        match ($reason) {
            'account' => $this->pdo->prepare('UPDATE journal_entry_lines SET account_id=? WHERE supplier_id=? AND id=?')->execute([$other, $this->supplier, $source]),
            'amount' => $this->pdo->prepare('UPDATE journal_entry_lines SET amount=amount+1 WHERE supplier_id=? AND entry_id=?')->execute([$this->supplier, $entry]),
            'missing' => $this->deleteEntry($entry),
        };
        $expected = match ($remedy) {
            'rebook' => \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6JointChangeDetails::MESSAGE_REBOOK,
            default => $reason === 'missing' ? \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6JointChangeDetails::MESSAGE_MISSING
                : \MyInvoice\Service\Tax\Nonprofit\Snapshot\J6JointChangeDetails::MESSAGE_CHANGED,
        };
        foreach ([$this->period, $this->next] as $period) foreach (['source', 'summary', ''] as $route) {
            [$status, $body] = $this->http('GET', rtrim('/periods/' . $period . '/nonprofit-tax/' . $route, '/'));
            $error = $body['error'] ?? [];
            self::assertSame([409, 'nonprofit_tax_joint_changed'], [$status, $error['code'] ?? null], $route . ': ' . json_encode($body));
            $message = (string) $error['message'];
            self::assertStringStartsWith($expected, $message, $route);
            self::assertStringContainsString('alokace ze dne 30. 6. 2026 (Syntetická alokace), zrušená ke dni 5. 1. 2027', $message);
            self::assertStringContainsString('zdrojový zápis Syntetický společný náklad ze dne 1. 6. 2026', $message);
            self::assertStringContainsString('v alokaci účet 518 MD 100,00 Kč', $message);
            self::assertStringNotContainsString((string) $source, preg_replace('/\d+[,.]\d{2}|\d{1,2}\. \d{1,2}\. \d{4}|účet \d+/u', '', $message), 'Hláška bez interních id.');
            self::assertNotSame($message, \MyInvoice\I18n\ErrorCatalog::lookup($message, 'en'));
            $joint = $error['joint'] ?? [];
            self::assertSame([$reason, $remedy, 'source', $batch['id'], '2026-06-30', '2027-01-05', $source, $reason === 'missing' ? null : $entry, '518'],
                [$joint['reason'] ?? null, $joint['remedy'] ?? null, $joint['role'] ?? null, $joint['batch_id'] ?? null, $joint['allocation_date'] ?? null,
                    $joint['cancellation_date'] ?? null, $joint['line_id'] ?? null, array_key_exists('entry_id', $joint) ? $joint['entry_id'] : 'chybí', $joint['expected']['account_code'] ?? null]);
            self::assertSame(match ($reason) { 'account' => ['account_code' => '501', 'side' => 'debit', 'amount' => '100.00'],
                'amount' => ['account_code' => '518', 'side' => 'debit', 'amount' => '101.00'], 'missing' => null }, array_key_exists('actual', $joint) ? $joint['actual'] : 'chybí');
        }
        if ($remedy !== 'rebook') return;
        $journal = $this->container->get(JournalEntryRepository::class);
        $version = (int) $this->pdo->query('SELECT row_version FROM journal_entries WHERE id=' . $entry)->fetchColumn();
        $journal->reassignLineAccounts($entry, $this->supplier, $version, [$source], $this->accounts['518']);
        $this->assertSameAsLegacy(2);
        $this->assertSameAsLegacy(3, $this->next);
    }

    private function deleteEntry(int $entry): void
    {
        foreach (['DELETE d FROM journal_entry_line_dimensions d JOIN journal_entry_lines l ON l.id=d.line_id WHERE l.supplier_id=? AND l.entry_id=?',
            'DELETE FROM journal_entry_lines WHERE supplier_id=? AND entry_id=?', 'DELETE FROM journal_entries WHERE supplier_id=? AND id=?'] as $sql) {
            $this->pdo->prepare($sql)->execute([$this->supplier, $entry]);
        }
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

    private function assertBothRefuseJointChanged(string $rules = J6SourceRules::LATEST, ?int $period = null): void
    {
        foreach (['paged' => fn () => $this->paged(500, $period, $rules), 'paged po řádku' => fn () => $this->paged(1, $period, $rules),
            'legacy' => fn () => $this->legacy($period, $rules)] as $reader => $read) {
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

    /**
     * Starší data: alokace zrušená k datu v dalším roce (dnes modul alokací zrušení mimo období alokace odmítne). Zrušení
     * proběhne v roce alokace a protizápis se pak v datech posune do dalšího roku.
     */
    private function cancelInNextYear(int $batch, string $idempotency, string $within = '2026-07-01', string $date = '2027-01-05', ?int $period = null): void
    {
        $this->allocations->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => $within,
            'reason' => 'Syntetická oprava', 'idempotency_key' => $idempotency]);
        $this->pdo->prepare('UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.supplier_id=e.supplier_id AND c.reversal_entry_id=e.id
            SET e.entry_date=?, e.period_id=? WHERE c.supplier_id=? AND c.batch_id=?')->execute([$date, $period ?? $this->next, $this->supplier, $batch]);
        $this->pdo->prepare('UPDATE joint_allocation_cancellations SET target_date=? WHERE supplier_id=? AND batch_id=?')
            ->execute([$date, $this->supplier, $batch]);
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
    private function assertSameAsLegacy(int $expectedRows, ?int $period = null, string $rules = J6SourceRules::LATEST): void
    {
        [$legacyRows, $legacyFindings] = $this->legacy($period, $rules);
        self::assertCount($expectedRows, $legacyRows);
        $hashes = [];
        foreach ([500, 1] as $limit) {
            [$rows, $findings] = $this->paged($limit, $period, $rules);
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
    private function paged(int $limit, ?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        $reader = $this->container->get(NonprofitTaxSnapshotBatchReader::class);
        $rows = $findings = [];
        $cursor = null;
        do {
            $page = $reader->page($this->supplier, $period ?? $this->period, $cursor, $limit, rules: $rules);
            foreach ($page->rows as $row) $rows[$row['id']] = $row;
            foreach ($page->findings as $finding) $findings[] = ['line_id' => (int) $finding['line_id'], 'code' => $finding['code']];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted($findings)];
    }

    private function legacy(?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        $snapshot = $this->legacySnapshot($period, $rules);
        $rows = [];
        foreach ($snapshot['sources'] as $row) $rows[$row['id']] = self::facts($row);
        ksort($rows, SORT_NATURAL);
        return [$rows, self::sorted(array_map(static fn (array $f): array => ['line_id' => (int) $f['line_id'], 'code' => $f['code']], $snapshot['findings']))];
    }

    /** Snímek starší čtečky podle dané verze pravidel (potvrzená revize se ověřuje ve své verzi). */
    private function legacySnapshot(?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        return $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $period ?? $this->period, false, $rules);
    }

    /** Pravidla potvrzených revizí před zavedením zrušené alokace a nejnovější pravidla. */
    public static function rules(): array
    {
        return ['pravidla fund-gifts.v1' => [J6SourceRules::FUND_GIFTS], 'nejnovější pravidla' => [J6SourceRules::LATEST]];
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
