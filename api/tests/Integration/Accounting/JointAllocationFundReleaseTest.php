<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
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
    /** @var array<int,int> */
    private array $dimensions = [];

    protected function setUp(): void
    {
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        $pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $pdo->query('SELECT DATABASE()')->fetchColumn());
        $pdo->beginTransaction();
        $seed = (int) $pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        self::assertGreaterThan(0, $seed, 'Synthetic CI seed is required.');
        $this->supplier = $this->createIsolatedSupplier($pdo, $seed);
        $pdo->prepare("UPDATE supplier SET accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier);
        $periods = new AccountingPeriodRepository($this->db);
        $this->period = $periods->create($this->supplier, 2096, '2096-01-01', '2096-12-31');
        $stmt = $pdo->prepare('SELECT account_code, id FROM chart_of_accounts WHERE supplier_id = ?');
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        foreach (['911' => 'equity', '648' => 'revenue', '221' => 'asset', '518' => 'expense'] as $code => $type) {
            if (isset($this->accounts[$code])) continue;
            $pdo->prepare('INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO supplier_accounting_frameworks (supplier_id, effective_from, accounting_framework) VALUES (?, '1900-01-01', 'cz_504')")->execute([$this->supplier]);
        $catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2096-01-01');
        $kindType = ['id' => $catalog['activity_kind']['id'], 'supplier_id' => $this->supplier, 'supplier_group_id' => null];
        $sport = (new DimensionRepository($this->db))->createValue($kindType, ['code' => 'SPORT', 'name' => 'Syntetický sport']);
        $subject = $catalog['tax_regime']['values']['subject'];
        $this->dimensions = [$catalog['activity']['id'] => $catalog['activity']['values']['main'],
            $catalog['activity_kind']['id'] => $sport, $catalog['tax_regime']['id'] => $subject];
        $this->keyVersion = (new JointAllocationKeyRepository($this->db))->create($this->supplier, 'HOURS', 'Syntetické hodiny', [
            'valid_from' => '2096-01-01', 'valid_to' => '2097-01-01', 'basis' => 'hours', 'explanation' => 'Syntetický klíč',
            'cells' => [
                ['activity' => $catalog['activity']['values']['main'], 'activity_kind' => $sport, 'tax_regime' => $subject, 'weight' => '3'],
                ['activity' => $catalog['activity']['values']['economic'], 'activity_kind' => $sport, 'tax_regime' => $subject, 'weight' => '2'],
            ]])['id'];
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
        }
    }

    /** @param list<array{0:string,1:string,2:string,3:?int}> $lines */
    private function entry(array $lines): int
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
        $header = ['supplier_id' => $this->supplier, 'period_id' => $this->period, 'entry_date' => '2096-04-01',
            'source_type' => 'manual', 'posted_at' => '2096-04-01 12:00:00', 'description' => 'Syntetické zúčtování'];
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
        foreach (['joint_allocation_batches', 'joint_allocation_source_claims', 'journal_entries'] as $table) {
            $stmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
            $stmt->execute([$this->supplier]);
            $out[$table] = (int) $stmt->fetchColumn();
        }
        return $out;
    }
}
