<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\DimensionRepository;
use MyInvoice\Repository\JointAllocationKeyRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Service\Accounting\Allocation\JointAllocationCandidateService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationException;
use MyInvoice\Service\Accounting\Allocation\JointAllocationJournalAdapter;
use MyInvoice\Service\Accounting\Allocation\JointAllocationPreviewService;
use MyInvoice\Service\Accounting\Allocation\JointAllocationService;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Ruční zúčtování fondu (výnos 648 s řádkem fondu 911 na opačné straně téže dvojice, bez dvojice v zápisu) společná
 * alokace nealokuje: přeúčtování na stejném účtu by cílům vzalo vazbu na fond a J6 by výnos z osvobozeného daru
 * posoudil jako běžný výnos podle buňky klíče. Kritérium je stejné jako párování zúčtování v J6.
 */
#[Group('integration')]
final class JointAllocationFundReleaseTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private \Psr\Container\ContainerInterface $container;
    private int $supplier;
    private int $period;
    /** @var array<string,int> */
    private array $accounts = [];
    private int $keyVersion;
    /** @var list<array<string,int|string>> */
    private array $keyCells = [];
    /** @var array<int,int> */
    private array $dimensions = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        self::assertStringEndsWith('_test', (string) $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn());
        $this->db->pdo()->beginTransaction();
        $this->fixture();
    }

    private function fixture(): void
    {
        $pdo = $this->db->pdo();
        $seed = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Synthetic CI seed is required.');
        $this->supplier = $this->createIsolatedSupplier($pdo, $seed);
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier);
        $periods = new AccountingPeriodRepository($this->db);
        $periods->create($this->supplier, 2095, '2095-01-01', '2095-12-31');
        $this->period = $periods->create($this->supplier, 2096, '2096-01-01', '2096-12-31');
        $periods->create($this->supplier, 2097, '2097-01-01', '2097-12-31');
        $stmt = $pdo->prepare('SELECT account_code, id FROM chart_of_accounts WHERE supplier_id = ?');
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        foreach (['911' => 'equity', '648' => 'revenue', '649' => 'revenue', '221' => 'asset', '261' => 'asset', '518' => 'expense', '501' => 'expense'] as $code => $type) {
            if (isset($this->accounts[$code])) continue;
            $pdo->prepare('INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '1900-01-01', 'cz_504')")->execute([$this->supplier]);
        (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2095-01-01');
        (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2097-01-01');
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2096-01-01');
        $kindType = ['id' => $catalog['activity_kind']['id'], 'supplier_id' => $this->supplier, 'supplier_group_id' => null];
        $sport = (new DimensionRepository($this->db))->createValue($kindType, ['code' => 'SPORT', 'name' => 'Syntetický sport']);
        $subject = $catalog['tax_regime']['values']['subject'];
        $this->dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
            $catalog['activity_kind']['id'] => $sport, $catalog['tax_regime']['id'] => $subject];
        $this->keyCells = [
            ['activity' => $catalog['activity']['values']['main'], 'activity_kind' => $sport, 'tax_regime' => $subject, 'weight' => '3'],
            ['activity' => $catalog['activity']['values']['economic'], 'activity_kind' => $sport, 'tax_regime' => $subject, 'weight' => '2'],
        ];
        $this->keyVersion = (new JointAllocationKeyRepository($this->db))->create($this->supplier, 'HOURS', 'Syntetické hodiny', [
            'valid_from' => '2096-01-01', 'valid_to' => '2097-01-01', 'basis' => 'hours', 'explanation' => 'Syntetický klíč',
            'cells' => $this->keyCells])['id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    /**
     * @return array<string,array{0:list<array{0:string,1:string,2:string,3:?int}>,1:list<bool>}>
     *   řádky zápisu (účet, strana, částka, dvojice) a u každého řádku 648 v pořadí, zda je zúčtováním fondu
     */
    public static function releases(): array
    {
        return [
            'zúčtování ve dvojici' => [[['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1]], [true]],
            'zúčtování bez dvojice' => [[['911', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], [true]],
            'bez dvojice, fond jen část debetu' => [[['911', 'debit', '300.00', null], ['221', 'debit', '200.00', null], ['648', 'credit', '500.00', null]], [true]],
            'vrácení zúčtování D 648 / C 911' => [[['648', 'debit', '300.00', 1], ['911', 'credit', '300.00', 1]], [true]],
            'složený zápis: dvojice fondu a dvojice jiného výnosu' => [[
                ['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['221', 'debit', '200.00', 2], ['648', 'credit', '200.00', 2]], [true, false]],
            'výnos 648 bez řádku fondu' => [[['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], [false]],
            'fond na téže straně jako 648' => [[['221', 'debit', '600.00', null], ['911', 'credit', '300.00', null], ['648', 'credit', '300.00', null]], [false]],
        ];
    }

    /** @param list<array{0:string,1:string,2:string,3:?int}> $lines @param list<bool> $expected */
    #[DataProvider('releases')]
    public function testFundReleaseIsRefusedByPreviewApplyAndCandidates(array $lines, array $expected): void
    {
        $releaseLines = $this->linesOn($this->entry($lines), '648');
        self::assertCount(count($expected), $releaseLines);
        foreach ($releaseLines as $i => $line) {
            $this->assertAllocation($line, $expected[$i]);
        }
    }

    public function testReversalOfManualFundReleaseIsRefused(): void
    {
        $entry = $this->entry([['911', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]);
        $reversal = $this->container->get(PostingService::class)->reverse($this->supplier, $entry,
            ['entry_date' => '2096-05-01', 'description' => 'Syntetické storno']);
        $lines = $this->linesOn($reversal, '648');
        self::assertCount(1, $lines);
        $this->assertAllocation($lines[0], true);
    }

    /** Storno dvojice zúčtování: zrcadlo dostane nové číslo dvojice a řádek 648 proti kreditu fondu v ní. */
    public function testPairReversalOfFundReleaseIsRefused(): void
    {
        $entry = $this->entry([['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1], ['221', 'debit', '200.00', 2], ['648', 'credit', '200.00', 2]]);
        $reversal = $this->container->get(PostingService::class)->reversePairs($this->supplier, $entry, [1],
            ['entry_date' => '2096-05-01', 'description' => 'Syntetické storno dvojice']);
        $lines = $this->linesOn($reversal, '648');
        self::assertCount(1, $lines);
        $this->assertAllocation($lines[0], true);
        [, $other] = $this->linesOn($entry, '648');
        $this->assertAllocation($other, false);
    }

    /** Červené storno zúčtování (záporné částky na stranách originálu) je zúčtováním se záporným znaménkem. */
    public function testRedReversalOfFundReleaseIsRefused(): void
    {
        $entry = $this->entry([['911', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET is_red_storno = 1 WHERE supplier_id = ? AND entry_id = ?')->execute([$this->supplier, $entry]);
        [$line] = $this->linesOn($entry, '648');
        $this->assertAllocation($line, true);
    }

    /** Požadavek s více zdroji odmítne celý a vrátí jen řádky zúčtování. */
    public function testRequestWithOneFundReleaseAmongSourcesIsRefusedWhole(): void
    {
        [$release] = $this->linesOn($this->entry([['911', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]), '648');
        [$revenue] = $this->linesOn($this->entry([['221', 'debit', '200.00', null], ['648', 'credit', '200.00', null]]), '648');
        $before = $this->allocationRows();
        try {
            (new JointAllocationPreviewService($this->db))->preview($this->supplier, $this->keyVersion, '2096-06-30', [$revenue, $release]);
            self::fail('Zúčtování fondu nesmí jít alokovat.');
        } catch (JointAllocationException $e) {
            self::assertSame(['allocation_source_fund_release', 409, ['line_ids' => [$release]]], [$e->errorCode, $e->httpStatus, $e->details]);
        }
        self::assertSame($before, $this->allocationRows());
    }

    /**
     * Alokace zúčtování fondu provedená před touto kontrolou (simulovaná změnou účtu protistrany v datech) jde dál zrušit:
     * zrušení zdroj znovu neposuzuje. Uvolněný řádek se pak mezi zdroji nenabízí a náhled ho odmítne.
     */
    public function testEarlierAllocationOfFundReleaseCanBeCancelled(): void
    {
        $entry = $this->entry([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]);
        [$line] = $this->linesOn($entry, '648');
        $preview = new JointAllocationPreviewService($this->db);
        $service = new JointAllocationService($this->db, new JointAllocationJournalAdapter($this->container->get(JournalEntryRepository::class)));
        $batch = $service->apply($this->supplier, ['key_version_id' => $this->keyVersion, 'target_date' => '2096-06-30', 'source_line_ids' => [$line],
            'preview_hash' => $preview->preview($this->supplier, $this->keyVersion, '2096-06-30', [$line])['preview_hash'],
            'idempotency_key' => 'synthetic-earlier', 'reason' => 'Syntetická alokace']);
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET account_id = ? WHERE supplier_id = ? AND entry_id = ? AND id <> ?')
            ->execute([$this->accounts['911'], $this->supplier, $entry, $line]);
        $cancelled = $service->cancel($this->supplier, ['batch_id' => $batch['id'], 'target_date' => '2096-07-01',
            'reason' => 'Syntetická oprava', 'idempotency_key' => 'synthetic-earlier-cancel']);
        self::assertSame('cancelled', $cancelled['status']);
        $this->assertAllocation($line, true);
    }

    /**
     * @return array<string,array{0:list<array{0:string,1:string,2:string,3:?int}>,1:int,2:?int}>
     *   řádky zápisu, pořadí alokovaného řádku a pořadí řádku protistrany, který se po alokaci změní na fond (null = zůstane)
     */
    public static function earlierReleases(): array
    {
        return [
            'zúčtování bez dvojice' => [[['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, 0],
            'zúčtování ve dvojici' => [[['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1]], 1, 0],
            'vrácení zúčtování D 648 / C 911' => [[['648', 'debit', '300.00', 1], ['221', 'credit', '300.00', 1]], 0, 1],
            'složený zápis: alokovaná dvojice fondu' => [[
                ['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['221', 'debit', '200.00', 2], ['648', 'credit', '200.00', 2]], 1, 0],
            // Výnos na 648 se zúčtováním fondu může stát až po zrušení (protistrana přeúčtovaná na fond).
            'výnos 648 bez fondu' => [[['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, null],
            'složený zápis: dvojice jiného výnosu na 648 vedle dvojice fondu' => [[
                ['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['221', 'debit', '200.00', 2], ['648', 'credit', '200.00', 2]], 3, null],
        ];
    }

    /**
     * Alokaci výnosu na 648 (zúčtování fondu i běžný výnos, který se zúčtováním může stát) jde zrušit jen ke dni
     * v období alokace. Zrušení v dalším roce by v J6 nechalo cíle a řádky zrušení v obou letech bez vazby na fond
     * natrvalo odmítnuté.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     */
    #[DataProvider('earlierReleases')]
    public function testEarlierFundReleaseAllocationCancelsOnlyInAllocationPeriod(array $lines, int $allocated, ?int $toFund): void
    {
        $batch = $this->earlierAllocation($lines, $allocated, $toFund, '2096-06-30');
        $this->refusedCancel($batch, '2097-01-15');
        $this->refusedCancel($batch, '2097-01-01');
        self::assertSame('cancelled', $this->cancel($batch, '2096-12-31')['status']);
    }

    /** @return array<string,array{?int}> */
    public static function previousYearSources(): array
    {
        return ['zúčtování fondu' => [0], 'výnos 648 bez fondu' => [null]];
    }

    /** Zdroj na 648 z minulého roku alokovaný letos: rozhoduje období alokace, ne období zdroje. */
    #[DataProvider('previousYearSources')]
    public function testEarlierAllocationOfPreviousYearReleaseCancelsInAllocationYear(?int $toFund): void
    {
        $batch = $this->earlierAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, $toFund, '2096-06-30', '2095-11-01');
        $this->refusedCancel($batch, '2097-01-15');
        self::assertSame('cancelled', $this->cancel($batch, '2096-07-01')['status']);
    }

    /** @return array<string,array{0:list<array{0:string,1:string,2:string,3:?int}>,1:int}> */
    public static function ordinarySources(): array
    {
        return [
            'výnos na jiném účtu (649)' => [[['221', 'debit', '300.00', null], ['649', 'credit', '300.00', null]], 1],
            'náklad' => [[['518', 'debit', '300.00', null], ['221', 'credit', '300.00', null]], 0],
            'náklad proti kreditu fondu' => [[['518', 'debit', '300.00', null], ['911', 'credit', '300.00', null]], 0],
            'složený zápis: dvojice výnosu 649 vedle dvojice fondu' => [[
                ['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['221', 'debit', '200.00', 2], ['649', 'credit', '200.00', 2]], 3],
        ];
    }

    /**
     * I alokaci zdroje na jiném účtu než 648 jde zrušit jen ke dni v období alokace (obecná hláška bez 648): zrušení
     * v dalším roce by v roce alokace nechalo platnou alokaci se zdrojem uvolněným ke změně a J6 by je nevyrovnalo.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     */
    #[DataProvider('ordinarySources')]
    public function testOrdinaryAllocationCancelsOnlyInAllocationPeriod(array $lines, int $allocated): void
    {
        $batch = $this->earlierAllocation($lines, $allocated, null, '2096-06-30');
        $this->refusedCancel($batch, '2097-01-15', 'allocation_cancel_period');
        self::assertSame('cancelled', $this->cancel($batch, '2096-12-31')['status']);
    }

    /** Hranice období: alokaci ke dni konce i začátku období jde zrušit týž den, první den dalšího období už ne. */
    public function testFundReleaseCancelPeriodIncludesBothPeriodEnds(): void
    {
        $lines = [['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]];
        $end = $this->earlierAllocation($lines, 1, 0, '2096-12-31');
        $this->refusedCancel($end, '2097-01-01');
        self::assertSame('cancelled', $this->cancel($end, '2096-12-31')['status']);
        $start = $this->earlierAllocation($lines, 1, 0, '2096-01-01', '2095-11-01');
        self::assertSame('cancelled', $this->cancel($start, '2096-01-01')['status']);
    }

    /**
     * Rozhoduje účetní období, ne kalendářní rok: v prodlouženém prvním období 1. 1. 2098 – 30. 6. 2099 jde alokaci
     * z prosince zrušit v únoru dalšího kalendářního roku, ale ne 1. 7., kdy začíná hospodářský rok 1. 7. – 30. 6.
     */
    public function testFundReleaseCancelPeriodFollowsFiscalYear(): void
    {
        $periods = new AccountingPeriodRepository($this->db);
        $periods->create($this->supplier, 2098, '2098-01-01', '2099-06-30');
        $periods->create($this->supplier, 2099, '2099-07-01', '2100-06-30');
        foreach (['2098-01-01', '2099-07-01'] as $date) {
            (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, $date);
        }
        $key = (new JointAllocationKeyRepository($this->db))->create($this->supplier, 'HOURS-FY', 'Syntetické hodiny HR', [
            'valid_from' => '2098-01-01', 'valid_to' => '2100-07-01', 'basis' => 'hours', 'explanation' => 'Syntetický klíč',
            'cells' => $this->keyCells])['id'];
        $lines = [['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]];
        $winter = $this->earlierAllocation($lines, 1, 0, '2098-12-15', '2098-03-01', $key);
        self::assertSame('cancelled', $this->cancel($winter, '2099-02-01')['status']);
        $next = $this->earlierAllocation($lines, 1, 0, '2099-06-30', '2098-03-01', $key);
        $this->refusedCancel($next, '2099-07-01');
    }

    /** Náhled přes HTTP upozorní na zdroje na 648, jejichž alokaci půjde zrušit jen v období alokace; otisk náhledu to nemění. */
    public function testHttpPreviewMarksSourcesOn648WhoseCancellationIsRestricted(): void
    {
        [$release] = $this->linesOn($this->entry([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]), '648');
        [$other] = $this->linesOn($this->entry([['221', 'debit', '200.00', null], ['649', 'credit', '200.00', null]]), '649');
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/accounting/joint-allocations/preview')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody(['key_version_id' => $this->keyVersion, 'target_date' => '2096-06-30', 'source_line_ids' => [$other, $release]]);
        $response = $this->container->get(\MyInvoice\Action\Accounting\JointAllocationAction::class)->preview($http, new \Slim\Psr7\Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        $preview = $body['data'] ?? $body;
        self::assertSame([$release], $preview['cancel_period_restricted_line_ids']);
        self::assertSame('applied', $this->service()->apply($this->supplier, ['key_version_id' => $this->keyVersion, 'target_date' => '2096-06-30',
            'source_line_ids' => [$other, $release], 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'synthetic-marked',
            'reason' => 'Syntetická alokace'])['status']);
    }

    /** Detail dávky (i přes /api/v1) u formuláře zrušení upozorní na zdroj na 648, u jiného zdroje ne. */
    public function testHttpDetailMarksBatchWhoseCancellationIsRestricted(): void
    {
        $restricted = $this->earlierAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, null, '2096-06-30');
        $free = $this->earlierAllocation([['221', 'debit', '300.00', null], ['649', 'credit', '300.00', null]], 1, null, '2096-06-30');
        $action = $this->container->get(\MyInvoice\Action\Accounting\JointAllocationAction::class);
        foreach ([$restricted => 1, $free => 0] as $batch => $count) {
            $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/api/accounting/joint-allocations/batches/' . $batch)
                ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
                ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session');
            $response = $action->detail($http, new \Slim\Psr7\Response(), ['id' => (string) $batch]);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $body = json_decode((string) $response->getBody(), true);
            self::assertCount($count, ($body['data'] ?? $body)['cancel_period_restricted_line_ids']);
        }
        // Zrušenou dávku už zrušit nejde: upozornění zmizí.
        $this->cancel($restricted, '2096-07-01');
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/api/accounting/joint-allocations/batches/' . $restricted)
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session');
        $body = json_decode((string) $action->detail($http, new \Slim\Psr7\Response(), ['id' => (string) $restricted])->getBody(), true);
        self::assertSame([], ($body['data'] ?? $body)['cancel_period_restricted_line_ids']);
    }

    /**
     * Detail dávky nese konec účetního období alokace (horní mez data zrušení ve formuláři): zrušit ke dni konce období
     * jde, ke dni po něm ne.
     */
    public function testHttpDetailReturnsEndOfAllocationPeriod(): void
    {
        $batch = $this->earlierAllocation([['518', 'debit', '300.00', null], ['221', 'credit', '300.00', null]], 0, null, '2096-06-30');
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/api/accounting/joint-allocations/batches/' . $batch)
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session');
        $response = $this->container->get(\MyInvoice\Action\Accounting\JointAllocationAction::class)->detail($http, new \Slim\Psr7\Response(), ['id' => (string) $batch]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('2096-12-31', ($body['data'] ?? $body)['period_ends_on'] ?? null);
        $this->refusedCancel($batch, '2097-01-01', 'allocation_cancel_period');
        self::assertSame('cancelled', $this->cancel($batch, '2096-12-31')['status']);
    }

    /** Dávka s více zdroji: stačí jeden zdroj na 648. */
    public function testBatchWithFundReleaseAmongSourcesCancelsOnlyInAllocationPeriod(): void
    {
        [$revenue] = $this->linesOn($this->entry([['221', 'debit', '200.00', null], ['649', 'credit', '200.00', null]]), '649');
        $release = $this->entryLines($this->entry([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]));
        $batch = $this->allocate([$revenue, $release[1]], '2096-06-30');
        $this->toFund($release[0]);
        $this->refusedCancel($batch, '2097-01-15');
        self::assertSame('cancelled', $this->cancel($batch, '2096-07-01')['status']);
    }

    /** Kontrolu nese i ověření zapisovače: zrušení založené mimo službu se v jiném období nezaúčtuje. */
    public function testJournalWriterRefusesFundReleaseCancellationInLaterPeriod(): void
    {
        $batch = $this->earlierAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, 0, '2096-06-30');
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO joint_allocation_cancellations (supplier_id, batch_id, target_date, reason, idempotency_key, request_hash) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->supplier, $batch, '2097-01-15', 'Syntetická oprava', 'synthetic-writer', str_repeat('b', 64)]);
        $cancellation = (int) $pdo->lastInsertId();
        try {
            $this->container->get(JournalEntryRepository::class)->reverseCurrentAllocation($this->supplier, $cancellation);
            self::fail('Zapisovač zaúčtoval zrušení alokace zúčtování fondu v jiném období.');
        } catch (JointAllocationException $e) {
            self::assertSame('allocation_fund_release_cancel_period', $e->errorCode);
        }
    }

    public function testHttpCancelOfEarlierFundReleaseAllocationInLaterYearIsRefused(): void
    {
        $batch = $this->earlierAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, 0, '2096-06-30');
        $action = $this->container->get(\MyInvoice\Action\Accounting\JointAllocationAction::class);
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/accounting/joint-allocations/batches/' . $batch . '/cancel')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody(['target_date' => '2097-01-15', 'reason' => 'Syntetická oprava', 'idempotency_key' => 'synthetic-http-cancel']);
        $before = $this->allocationRows();
        $response = $action->cancel($http, new \Slim\Psr7\Response(), ['id' => (string) $batch]);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('allocation_fund_release_cancel_period', json_decode((string) $response->getBody(), true)['error']['code'] ?? null, (string) $response->getBody());
        self::assertSame($before, $this->allocationRows());
        self::assertSame('applied', $this->batchStatus($batch));
    }

    /**
     * Starší data: alokace zrušená v jiném období (před omezením data zrušení). Zrušení proběhne ve stejném období
     * a jeho datum se pak v datech posune do dalšího roku.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     * @return array{int,list<int>} zápis zdroje a jeho řádky
     */
    private function legacyCancelledAllocation(array $lines, int $allocated, bool $crossPeriod): array
    {
        $entry = $this->entry($lines);
        $ids = $this->entryLines($entry);
        $batch = $this->allocate([$ids[$allocated]], '2096-06-30');
        $this->cancel($batch, '2096-07-01');
        if ($crossPeriod) {
            // Jen zápis zrušení do dalšího roku: období zrušení se posuzuje podle něj, stejně jako v J6.
            $this->db->pdo()->prepare("UPDATE journal_entries e JOIN joint_allocation_cancellations c ON c.supplier_id = e.supplier_id AND c.reversal_entry_id = e.id
                JOIN accounting_periods p ON p.supplier_id = e.supplier_id AND p.starts_on = '2097-01-01'
                SET e.entry_date = '2097-01-15', e.period_id = p.id WHERE c.supplier_id = ? AND c.batch_id = ?")->execute([$this->supplier, $batch]);
        }
        return [$entry, $ids];
    }

    private function rowVersion(int $entry): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT row_version FROM journal_entries WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$this->supplier, $entry]);
        return (int) $stmt->fetchColumn();
    }

    private function refusedFundChange(callable $work): void
    {
        try {
            $work();
            self::fail('Zápis zdroje alokace zrušené v jiném období nesmí dostat řádek fondu.');
        } catch (\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame(['allocation_legacy_cancellation_fund_change', 409], [$e->errorCode, $e->httpStatus], $e->getMessage());
            self::assertArrayHasKey('entry_id', $e->context);
            self::assertNotSame($e->getMessage(), ErrorCatalog::lookup($e->getMessage(), 'en'), $e->getMessage());
        }
    }

    /**
     * Výnos 648 alokovaný v roce 2096 a alokace zrušená v roce 2097 starší verzí: přeúčtování protistrany na fond
     * by z něj udělalo zúčtování fondu a J6 by oba roky natrvalo odmítlo. Přeúčtování i výměna řádků to odmítnou.
     */
    public function testLegacyCrossPeriodCancellationBlocksFundCounterLine(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $this->refusedFundChange(fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['911']));
        $this->refusedFundChange(fn () => $journal->replaceSomeLines($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]],
            [['account_id' => $this->accounts['911'], 'side' => 'debit', 'amount' => '300.00']]));
        $current = $journal->findForUpdate($entry, $this->supplier);
        $lines = array_map(fn (array $l): array => (int) $l['id'] === $ids[0] ? ['account_id' => $this->accounts['911']] + $l : $l, $current['lines']);
        $this->refusedFundChange(fn () => $journal->replace($entry, $current, $lines));
        $stmt = $this->db->pdo()->prepare('SELECT account_id FROM journal_entry_lines WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$this->supplier, $ids[0]]);
        self::assertSame($this->accounts['221'], (int) $stmt->fetchColumn());
    }

    /**
     * Obchvat po krocích: výnos 648 na 649, protistrana na fond, výnos zpět na 648. Rozhoduje výsledný stav,
     * poslední krok udělá zúčtování fondu a odmítne se. Přeúčtování zdroje na 649 odmítne už zámek zdroje; zdroj
     * přeúčtovaný na 649 dřív (starší data, mimo pojistky) se smí vrátit na 648 jen bez fondu v protistraně.
     */
    public function testLegacyCrossPeriodCancellationBlocksStepwiseRelease(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $this->refusedSourceChange(fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[1]], $this->accounts['649']));
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET account_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$this->accounts['649'], $this->supplier, $ids[1]]);
        $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['911']);
        $this->refusedFundChange(fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[1]], $this->accounts['648']));
    }

    /** @return array<string,array{0:list<array{0:string,1:string,2:string,3:?int}>,1:int,2:int,3:string}> */
    public static function changesKeepingSourceNotReleased(): array
    {
        return [
            'protistrana mimo fond' => [[['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, 0, '261'],
            'řádek fondu v jiné dvojici než 648' => [[['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['911', 'debit', '200.00', 2], ['221', 'credit', '200.00', 2]], 1, 3, '261'],
            'nový řádek fondu v jiné dvojici než 648' => [[['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['261', 'debit', '200.00', 2], ['221', 'credit', '200.00', 2]], 1, 2, '911'],
            'zúčtování fondu se změnou ruší' => [[['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
                ['221', 'debit', '200.00', 2], ['648', 'credit', '200.00', 2]], 3, 0, '221'],
        ];
    }

    /**
     * Změna, po které zdroj alokace zrušené v jiném období není nově zúčtováním fondu, prochází.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     */
    #[DataProvider('changesKeepingSourceNotReleased')]
    public function testLegacyCrossPeriodCancellationAllowsChangeKeepingSourceNotReleased(array $lines, int $allocated, int $changed, string $account): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation($lines, $allocated, true);
        $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[$changed]], $this->accounts[$account]);
        self::assertContains($ids[$changed], $this->linesOn($entry, $account));
    }

    /** Zdroj, který už zúčtováním fondu je (starší data), změna jiného řádku nově nevytváří: prochází. */
    public function testLegacyCrossPeriodCancellationAllowsChangeOfAlreadyReleasedSource(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null],
            ['518', 'debit', '50.00', null], ['221', 'credit', '50.00', null]], 1, true);
        $this->toFund($ids[0]);
        $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[3]], $this->accounts['261']);
        self::assertSame([$ids[3]], $this->linesOn($entry, '261'));
    }

    /** Změna, která řádky fondu nemění, zůstává povolená i u zdroje alokace zrušené v jiném období. */
    public function testLegacyCrossPeriodCancellationAllowsChangeWithoutFundLines(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['261']);
        self::assertSame([$ids[0]], $this->linesOn($entry, '261'));
    }

    /** @return array<string,array{0:list<array{0:string,1:string,2:string,3:?int}>,1:int,2:bool}> */
    public static function allowedFundCounterLines(): array
    {
        return [
            'zrušení ve stejném období' => [[['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, false],
            'zdroj na 649 zrušený v jiném období' => [[['221', 'debit', '300.00', null], ['649', 'credit', '300.00', null]], 1, true],
        ];
    }

    /**
     * Obchvat přes nová `id`: přepis zápisu bez věcné změny (řádky bez `id`, jak je posílá PostingService), pak
     * protistrana na fond. Přepis by zdroj nahradil řádkem s novým `id`, odmítne ho zámek zdroje; protistrana
     * na fond se pak odmítne jako zúčtování fondu.
     */
    public function testLegacyCrossPeriodCancellationBlocksReleaseAfterRewrite(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $this->refusedSourceChange(fn () => $journal->replace($entry, $journal->findForUpdate($entry, $this->supplier), $this->withoutIds($entry)));
        self::assertSame($ids, $this->entryLines($entry));
        $this->refusedFundChange(fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['911']));
    }

    /** Prohození protistran dvou dvojic s 648 v jednom kroku: počet zúčtování se nemění, zdroj se ale zúčtováním stane. */
    public function testLegacyCrossPeriodCancellationBlocksSwapWithEqualRelease(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
            ['911', 'debit', '300.00', 2], ['648', 'credit', '300.00', 2]], 1, true);
        $this->refusedFundChange(fn () => $this->container->get(JournalEntryRepository::class)->replaceSomeLines(
            $entry, $this->supplier, $this->rowVersion($entry), [$ids[0], $ids[2]], [
                ['account_id' => $this->accounts['911'], 'side' => 'debit', 'amount' => '300.00', 'pair_no' => 1],
                ['account_id' => $this->accounts['221'], 'side' => 'debit', 'amount' => '300.00', 'pair_no' => 2],
            ]));
    }

    /**
     * Sloučení zdroje se zúčtováním do jedné dvojice: počet řádků zúčtování se nemění (1 → 1), jeho částka ale
     * přibude o výnos zdroje (100 → 400). Rozhoduje i součet částek.
     */
    public function testLegacyCrossPeriodCancellationBlocksMergeIntoExistingRelease(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
            ['911', 'debit', '100.00', 2], ['648', 'credit', '100.00', 2]], 1, true);
        $this->refusedFundChange(fn () => $this->container->get(JournalEntryRepository::class)->replaceSomeLines(
            $entry, $this->supplier, $this->rowVersion($entry), $ids, [
                ['account_id' => $this->accounts['911'], 'side' => 'debit', 'amount' => '400.00', 'pair_no' => 1],
                ['account_id' => $this->accounts['648'], 'side' => 'credit', 'amount' => '400.00', 'pair_no' => 1, 'dimensions' => $this->dimensions,
                    'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])],
            ]));
    }

    /**
     * Přepis celého zápisu (všechna `id` nová) s prohozením protistran dvojic s různou částkou: zúčtováním se stane
     * větší výnos zdroje (100 → 300), počet řádků zúčtování zůstává 1.
     */
    public function testLegacyCrossPeriodCancellationBlocksRewriteSwapWithDifferentAmounts(): void
    {
        [$entry] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
            ['911', 'debit', '100.00', 2], ['648', 'credit', '100.00', 2]], 1, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $lines = $this->withoutIds($entry);
        $accounts = array_map(static fn (array $l): int => (int) $l['account_id'], $lines);
        foreach ($lines as $i => $line) {
            if ($accounts[$i] === $this->accounts['221']) $lines[$i]['account_id'] = $this->accounts['911'];
            elseif ($accounts[$i] === $this->accounts['911']) $lines[$i]['account_id'] = $this->accounts['221'];
        }
        $this->refusedFundChange(fn () => $journal->replace($entry, $journal->findForUpdate($entry, $this->supplier), $lines));
    }

    /**
     * Pojistka hlídá celý zápis zdroje: zúčtování fondu nepřibude ani v jiné dvojici s 648 (po přepisu se zdroj
     * podle `id` nepozná, proto rozsah zápisu).
     */
    public function testLegacyCrossPeriodCancellationBlocksReleaseInOtherPairOfEntry(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1],
            ['221', 'debit', '100.00', 2], ['648', 'credit', '100.00', 2]], 1, true);
        $this->refusedFundChange(fn () => $this->container->get(JournalEntryRepository::class)->reassignLineAccounts(
            $entry, $this->supplier, $this->rowVersion($entry), [$ids[2]], $this->accounts['911']));
    }

    /**
     * Oprava částky zúčtování fondu, které už v zápisu je, výměnou řádků: zúčtování nepřibývá, výměna by ale zdroj
     * nahradila řádkem s jinou částkou a novým `id` (J6 by obě období odmítlo), odmítne ji zámek zdroje.
     */
    public function testLegacyCrossPeriodCancellationRefusesAmountCorrectionOfReleaseSource(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $this->toFund($ids[0]);
        $this->refusedSourceChange(fn () => $this->container->get(JournalEntryRepository::class)->replaceSomeLines($entry, $this->supplier, $this->rowVersion($entry), [$ids[0], $ids[1]], [
            ['account_id' => $this->accounts['911'], 'side' => 'debit', 'amount' => '280.00'],
            ['account_id' => $this->accounts['648'], 'side' => 'credit', 'amount' => '280.00', 'dimensions' => $this->dimensions,
                'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])],
        ]));
        self::assertSame($ids, $this->entryLines($entry));
    }

    /** Pojistka se týká jen zápisu zdroje: jiný zápis s výnosem 648 smí dostat protistranu na fondu. */
    public function testLegacyCrossPeriodCancellationDoesNotAffectOtherEntries(): void
    {
        $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $other = $this->entry([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]]);
        $ids = $this->entryLines($other);
        $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($other, $this->supplier, $this->rowVersion($other), [$ids[0]], $this->accounts['911']);
        self::assertSame([$ids[0]], $this->linesOn($other, '911'));
    }

    /**
     * Přepis zápisu, který už zúčtováním je, bez věcné změny zúčtování: zúčtování nepřibývá (pojistka 648 projde),
     * přepis ale zakládá nová `id` a zdroj by v deníku nebyl, odmítne ho zámek zdroje.
     */
    public function testLegacyCrossPeriodCancellationRefusesRewriteOfAlreadyReleasedSource(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $this->toFund($ids[0]);
        $journal = $this->container->get(JournalEntryRepository::class);
        $this->refusedSourceChange(fn () => $journal->replace($entry, $journal->findForUpdate($entry, $this->supplier), $this->withoutIds($entry)));
        self::assertSame($ids, $this->entryLines($entry));
    }

    /** @return list<array<string,mixed>> řádky zápisu bez `id`, jak je pro přepis posílá PostingService */
    private function withoutIds(int $entry): array
    {
        $lines = $this->container->get(JournalEntryRepository::class)->findForUpdate($entry, $this->supplier)['lines'];
        $codes = array_flip($this->accounts);
        return array_map(function (array $l) use ($codes): array {
            unset($l['id']);
            if (in_array(((string) $codes[(int) $l['account_id']])[0], ['5', '6'], true)) {
                $l['dimensions'] = $this->dimensions;
                $l['dimension_origins'] = array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null]);
            }
            return $l;
        }, $lines);
    }

    /**
     * Zdroj na 649 zrušený v jiném období: přeúčtování na 648 proti fondu není přírůstkem zúčtování podle pojistky 648
     * (zdroj na 648 nebyl), změnou účtu zdroje by ale J6 obě období odmítlo; odmítne ho zámek zdroje.
     */
    public function testLegacyCrossPeriodCancellationOf649SourceRefusesRebookTo648(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['911', 'debit', '300.00', null], ['649', 'credit', '300.00', null]], 1, true);
        $this->refusedSourceChange(fn () => $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[1]], $this->accounts['648']));
        self::assertSame([$ids[1]], $this->linesOn($entry, '649'));
    }

    /** @return array<string,array{0:string}> */
    public static function sourceChanges(): array
    {
        return ['přeúčtování zdroje' => ['rebook'], 'výměna zdroje s jinou částkou' => ['amount'],
            'přepis zápisu' => ['rewrite'], 'smazání zápisu' => ['delete']];
    }

    /**
     * Zdroj alokace zrušené v jiném období starší verzí na kterémkoli účtu (tady náklad 518): v období alokace alokace
     * dál platí a J6 v obou obdobích ověřuje zdroj podle `id`, účtu, strany a částky. Změna účtu, výměna řádku s jinou
     * částkou, přepis i smazání zápisu by obě období trvale zablokovaly (409 nonprofit_tax_joint_changed); odmítnou se.
     */
    #[DataProvider('sourceChanges')]
    public function testLegacyCrossPeriodCancellationLocksSourceOnAnyAccount(string $change): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['518', 'debit', '300.00', null], ['221', 'credit', '300.00', null]], 0, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $before = $this->lineStates($entry);
        if ($change === 'delete') {
            $response = $this->deleteEntry($entry);
            self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('allocation_legacy_cancellation_source_locked', json_decode((string) $response->getBody(), true)['error']['code'] ?? null, (string) $response->getBody());
        } else {
            $this->refusedSourceChange(match ($change) {
                'rebook' => fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['501']),
                'amount' => fn () => $journal->replaceSomeLines($entry, $this->supplier, $this->rowVersion($entry), $ids, [
                    ['account_id' => $this->accounts['518'], 'side' => 'debit', 'amount' => '280.00', 'dimensions' => $this->dimensions,
                        'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])],
                    ['account_id' => $this->accounts['221'], 'side' => 'credit', 'amount' => '280.00']]),
                'rewrite' => fn () => $journal->replace($entry, $journal->findForUpdate($entry, $this->supplier), $this->withoutIds($entry)),
            });
        }
        self::assertSame($before, $this->lineStates($entry));
    }

    /**
     * Změny, které zdroj alokace zrušené v jiném období ponechají, projdou: přeúčtování protistrany, storno zápisu
     * (doporučená oprava zdroje) i vrácení zdroje změněného dřív (starší data) přeúčtováním zpět na účet z alokace.
     */
    public function testLegacyCrossPeriodCancellationAllowsChangesKeepingSource(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['518', 'debit', '300.00', null], ['221', 'credit', '300.00', null]], 0, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[1]], $this->accounts['261']);
        self::assertSame([$ids[1]], $this->linesOn($entry, '261'));
        // Zdroj přeúčtovaný ještě před zámkem: vrácení na účet z alokace projde, další změna účtu ne.
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET account_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$this->accounts['501'], $this->supplier, $ids[0]]);
        $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[1]], $this->accounts['221']);
        $this->refusedSourceChange(fn () => $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['649']));
        $journal->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['518']);
        self::assertSame([$ids[0]], $this->linesOn($entry, '518'));
        $reversal = $this->container->get(PostingService::class)->reverseManual($this->supplier, $entry, ['entry_date' => '2097-02-01']);
        self::assertGreaterThan(0, $reversal);
        self::assertSame($ids, $this->entryLines($entry));
    }

    /** Zdroj alokace zrušené v témže období je volný: změna částky výměnou řádků i přepis zápisu projdou. */
    public function testSamePeriodCancellationLeavesSourceFree(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['518', 'debit', '300.00', null], ['221', 'credit', '300.00', null]], 0, false);
        $journal = $this->container->get(JournalEntryRepository::class);
        $journal->replaceSomeLines($entry, $this->supplier, $this->rowVersion($entry), $ids, [
            ['account_id' => $this->accounts['518'], 'side' => 'debit', 'amount' => '280.00', 'dimensions' => $this->dimensions,
                'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])],
            ['account_id' => $this->accounts['221'], 'side' => 'credit', 'amount' => '280.00']]);
        $journal->replace($entry, $journal->findForUpdate($entry, $this->supplier), $this->withoutIds($entry));
        self::assertCount(1, $this->linesOn($entry, '518'));
        self::assertNotContains($ids[0], $this->entryLines($entry));
    }

    private function refusedSourceChange(callable $work): void
    {
        try {
            $work();
            self::fail('Zdroj alokace zrušené v jiném období nesmí jít změnit.');
        } catch (\MyInvoice\Service\Accounting\PostingException $e) {
            self::assertSame(['allocation_legacy_cancellation_source_locked', 409], [$e->errorCode, $e->httpStatus], $e->getMessage());
            self::assertNotEmpty($e->context['line_ids'] ?? []);
            self::assertNotSame($e->getMessage(), ErrorCatalog::lookup($e->getMessage(), 'en'), $e->getMessage());
        }
    }

    /** @return list<array{id:int,account_id:int,side:string,amount:string}> */
    private function lineStates(int $entry): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, account_id, side, amount FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY id');
        $stmt->execute([$this->supplier, $entry]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function deleteEntry(int $entry): \Psr\Http\Message\ResponseInterface
    {
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('DELETE', '/api/accounting/journal/' . $entry)
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session');
        return $this->container->get(\MyInvoice\Action\Accounting\JournalAction::class)->delete($http, new \Slim\Psr7\Response(), ['id' => (string) $entry]);
    }

    /** Výměna zdroje 648 i protistrany za nový řádek 648 proti fondu: nové `id` pojistku neobejde. */
    public function testLegacyCrossPeriodCancellationBlocksReplacedSourceLine(): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation([['221', 'debit', '300.00', null], ['648', 'credit', '300.00', null]], 1, true);
        $journal = $this->container->get(JournalEntryRepository::class);
        $this->refusedFundChange(fn () => $journal->replaceSomeLines($entry, $this->supplier, $this->rowVersion($entry), [$ids[0], $ids[1]], [
            ['account_id' => $this->accounts['911'], 'side' => 'debit', 'amount' => '300.00'],
            ['account_id' => $this->accounts['648'], 'side' => 'credit', 'amount' => '300.00'],
        ]));
        self::assertSame($ids, $this->entryLines($entry));
    }

    /**
     * Přeúčtování protistrany na fond jde, když je zrušení ve stejném období nebo zdroj není na 648.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     */
    #[DataProvider('allowedFundCounterLines')]
    public function testFundCounterLineIsAllowedOtherwise(array $lines, int $allocated, bool $crossPeriod): void
    {
        [$entry, $ids] = $this->legacyCancelledAllocation($lines, $allocated, $crossPeriod);
        $this->container->get(JournalEntryRepository::class)->reassignLineAccounts($entry, $this->supplier, $this->rowVersion($entry), [$ids[0]], $this->accounts['911']);
        self::assertSame([$ids[0]], $this->linesOn($entry, '911'));
    }

    /** Kritérium platí jen pro výnos 648: náklad proti kreditu fondu zúčtováním není a alokovat jde. */
    public function testExpenseAgainstFundCreditIsNotFundRelease(): void
    {
        $lines = $this->linesOn($this->entry([['518', 'debit', '300.00', null], ['911', 'credit', '300.00', null]]), '518');
        self::assertCount(1, $lines);
        $this->assertAllocation($lines[0], false);
    }

    public function testHttpPreviewAndApplyRefuseFundRelease(): void
    {
        [$line] = $this->linesOn($this->entry([['911', 'debit', '300.00', 1], ['648', 'credit', '300.00', 1]]), '648');
        $action = $this->container->get(\MyInvoice\Action\Accounting\JointAllocationAction::class);
        $input = ['key_version_id' => $this->keyVersion, 'target_date' => '2096-06-30', 'source_line_ids' => [$line],
            'preview_hash' => str_repeat('a', 64), 'idempotency_key' => 'synthetic-http', 'reason' => 'Syntetická alokace'];
        $http = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/api/accounting/joint-allocations')
            ->withAttribute(\MyInvoice\Middleware\SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_USER, ['id' => 1, 'role' => 'admin'])
            ->withAttribute(\MyInvoice\Middleware\AuthMiddleware::ATTR_METHOD, 'session')
            ->withParsedBody($input);
        $before = $this->allocationRows();
        foreach (['preview', 'apply'] as $operation) {
            $response = $action->$operation($http, new \Slim\Psr7\Response());
            self::assertSame(409, $response->getStatusCode(), $operation);
            self::assertSame('allocation_source_fund_release', json_decode((string) $response->getBody(), true)['error']['code'] ?? null, $operation . ': ' . $response->getBody());
        }
        self::assertSame($before, $this->allocationRows());
    }

    private function assertAllocation(int $line, bool $fundRelease): void
    {
        $candidates = (new JointAllocationCandidateService($this->db))->list($this->supplier, ['target_date' => '2096-06-30']);
        self::assertSame(!$fundRelease, in_array($line, array_column($candidates['items'], 'id'), true), 'kandidát ' . $line);
        $preview = new JointAllocationPreviewService($this->db);
        $service = new JointAllocationService($this->db, new JointAllocationJournalAdapter($this->container->get(JournalEntryRepository::class)));
        $request = ['key_version_id' => $this->keyVersion, 'target_date' => '2096-06-30', 'source_line_ids' => [$line],
            'idempotency_key' => 'synthetic-' . $line, 'reason' => 'Syntetická alokace'];
        if (!$fundRelease) {
            $hash = $preview->preview($this->supplier, $this->keyVersion, '2096-06-30', [$line])['preview_hash'];
            self::assertSame('applied', $service->apply($this->supplier, $request + ['preview_hash' => $hash])['status']);
            return;
        }
        $before = $this->allocationRows();
        $this->refused(fn () => $preview->preview($this->supplier, $this->keyVersion, '2096-06-30', [$line]));
        $this->refused(fn () => $service->apply($this->supplier, $request + ['preview_hash' => str_repeat('a', 64)]));
        self::assertSame($before, $this->allocationRows());
    }

    private function refused(callable $work): void
    {
        try {
            $work();
            self::fail('Zúčtování fondu nesmí jít alokovat.');
        } catch (JointAllocationException $e) {
            self::assertSame(['allocation_source_fund_release', 409], [$e->errorCode, $e->httpStatus]);
            self::assertTranslated($e);
        }
    }

    /**
     * Alokace provedená před kontrolou zdroje: alokuje se běžný řádek a protistrana se pak v datech změní na fond.
     * @param list<array{0:string,1:string,2:string,3:?int}> $lines
     */
    private function earlierAllocation(array $lines, int $allocated, ?int $toFund, string $targetDate, ?string $entryDate = null, ?int $keyVersion = null): int
    {
        $ids = $this->entryLines($this->entry($lines, $entryDate));
        $batch = $this->allocate([$ids[$allocated]], $targetDate, $keyVersion);
        if ($toFund !== null) {
            $this->toFund($ids[$toFund]);
        }
        return $batch;
    }

    /** @param list<int> $lines */
    private function allocate(array $lines, string $targetDate, ?int $keyVersion = null): int
    {
        $keyVersion ??= $this->keyVersion;
        return $this->service()->apply($this->supplier, ['key_version_id' => $keyVersion, 'target_date' => $targetDate, 'source_line_ids' => $lines,
            'preview_hash' => (new JointAllocationPreviewService($this->db))->preview($this->supplier, $keyVersion, $targetDate, $lines)['preview_hash'],
            'idempotency_key' => 'synthetic-earlier-' . implode('-', $lines), 'reason' => 'Syntetická alokace'])['id'];
    }

    /** Simulace dat před kontrolou zdroje: protistrana alokovaného výnosu se po alokaci změní na fond. */
    private function toFund(int $line): void
    {
        $this->db->pdo()->prepare('UPDATE journal_entry_lines SET account_id = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$this->accounts['911'], $this->supplier, $line]);
    }

    private function cancel(int $batch, string $date, ?string $token = null): array
    {
        return $this->service()->cancel($this->supplier, ['batch_id' => $batch, 'target_date' => $date,
            'reason' => 'Syntetická oprava', 'idempotency_key' => $token ?? 'synthetic-cancel-' . $batch . '-' . $date]);
    }

    /** Zrušení ke dni mimo období alokace odmítne bez zápisu zrušení a dávka zůstane provedená. */
    private function refusedCancel(int $batch, string $date, string $code = 'allocation_fund_release_cancel_period'): void
    {
        $before = $this->allocationRows();
        try {
            $this->cancel($batch, $date);
            self::fail('Zrušení alokace mimo období alokace musí být odmítnuto.');
        } catch (JointAllocationException $e) {
            self::assertSame([$code, 409], [$e->errorCode, $e->httpStatus], $e->getMessage());
            self::assertTranslated($e);
        }
        self::assertSame($before, $this->allocationRows());
        self::assertSame('applied', $this->batchStatus($batch));
    }

    /** Hláška výjimky má anglický překlad, UI ji ukazuje v jazyce uživatele. */
    private static function assertTranslated(JointAllocationException $e): void
    {
        self::assertNotSame($e->getMessage(), ErrorCatalog::lookup($e->getMessage(), 'en'), $e->getMessage());
    }

    private function batchStatus(int $batch): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM joint_allocation_cancellations WHERE supplier_id = ? AND batch_id = ?');
        $stmt->execute([$this->supplier, $batch]);
        return (int) $stmt->fetchColumn() === 0 ? 'applied' : 'cancelled';
    }

    private function service(): JointAllocationService
    {
        return new JointAllocationService($this->db, new JointAllocationJournalAdapter($this->container->get(JournalEntryRepository::class)));
    }

    /** @return list<int> */
    private function entryLines(int $entry): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? ORDER BY id');
        $stmt->execute([$this->supplier, $entry]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<array{0:string,1:string,2:string,3:?int}> $lines */
    private function entry(array $lines, ?string $date = null): int
    {
        $prepared = [];
        foreach ($lines as [$account, $side, $amount, $pair]) {
            $line = ['account_id' => $this->accounts[$account], 'side' => $side, 'amount' => $amount] + ($pair === null ? [] : ['pair_no' => $pair]);
            if ($account[0] === '5' || $account[0] === '6') {
                $line += ['dimensions' => $this->dimensions,
                    'dimension_origins' => array_fill_keys(array_keys($this->dimensions), ['origin' => 'explicit', 'ref' => null])];
            }
            $prepared[] = $line;
        }
        $date ??= '2096-04-01';
        $period = $this->db->pdo()->prepare('SELECT id FROM accounting_periods WHERE supplier_id = ? AND starts_on <= ? AND ends_on >= ?');
        $period->execute([$this->supplier, $date, $date]);
        $header = ['supplier_id' => $this->supplier, 'period_id' => (int) $period->fetchColumn(), 'entry_date' => $date,
            'source_type' => 'manual', 'posted_at' => $date . ' 12:00:00', 'description' => 'Syntetické zúčtování'];
        if (array_filter($lines, static fn (array $l): bool => $l[3] !== null) !== []) {
            // Dvojice nese jen zápis firmy účtující jednoduchou formou.
            $this->db->pdo()->prepare("INSERT IGNORE INTO accounting_entry_form_history (supplier_id, valid_from, entry_form) VALUES (?, '1900-01-01', 'single')")
                ->execute([$this->supplier]);
            $header['pair_status'] = 'paired';
        }
        return $this->container->get(JournalEntryRepository::class)->insert($header, $prepared);
    }

    /** @return list<int> */
    private function linesOn(int $entry, string $account): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ? AND account_id = ? ORDER BY id');
        $stmt->execute([$this->supplier, $entry, $this->accounts[$account]]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function allocationRows(): array
    {
        $out = [];
        foreach (['joint_allocation_batches', 'joint_allocation_source_claims', 'joint_allocation_cancellations', 'journal_entries'] as $table) {
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
            $stmt->execute([$this->supplier]);
            $out[$table] = (int) $stmt->fetchColumn();
        }
        return $out;
    }
}
