<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxDraftRepository;
use MyInvoice\Repository\NonprofitTaxPeriodRecordRepository;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Uložení fondů a vazeb financování k období (#402 bod 8): kontroly tabulky a původ v konceptu. Syntetická data. */
final class J6FundingPeriodRecordStorageTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const string POSTURE = 'rules:non_vpp';

    private PDO $pdo;
    private NonprofitTaxDraftRepository $drafts;
    private NonprofitTaxPeriodRecordRepository $records;
    private int $supplier;
    private int $period;
    private int $actor;
    private int $draft;

    protected function setUp(): void
    {
        $db = Bootstrap::buildContainer()->get(Connection::class);
        $this->pdo = $db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->pdo->beginTransaction();
        $this->pdo->exec("SET SESSION sql_mode=CONCAT(@@sql_mode,',STRICT_ALL_TABLES')");
        $this->supplier = $this->createIsolatedSupplier($this->pdo, (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
        $this->period = (new AccountingPeriodRepository($db))->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->actor = (int) $this->pdo->query('SELECT MIN(id) FROM users')->fetchColumn();
        $this->drafts = new NonprofitTaxDraftRepository($db);
        $this->records = new NonprofitTaxPeriodRecordRepository($db);
        $this->draft = $this->drafts->open($this->supplier, $this->period, str_repeat('a', 64), [], $this->actor)['id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    public function testFundingKindsTakeTheLongestKey(): void
    {
        $key = str_repeat('s', 160) . '|' . str_repeat('c', 160);
        foreach (['pool', 'link'] as $kind) {
            $this->save($kind, $key, ['evidence' => 'Syntetický podklad']);
            self::assertSame([$key], array_keys($this->records->latest($this->supplier, $this->period, self::POSTURE, $kind, [$key])));
        }
    }

    /** Pojmenovaná kontrola druhu z 2537 nahradila jen svou předchůdkyni, ostatní kontroly tabulky platí dál. */
    #[DataProvider('invalidRows')]
    public function testTableStillRefuses(string $kind, int $version, string $state, ?string $fact, string $constraint): void
    {
        $insert = $this->pdo->prepare("INSERT INTO nonprofit_tax_period_records(supplier_id,period_id,posture_key,record_kind,record_key,version_no,state,
            payload_json,record_hash,fact_hash,row_json) VALUES(?,?,?,?,'revenue|line:1',?,?,'{}',?,?,?)");
        try {
            $insert->execute([$this->supplier, $this->period, self::POSTURE, $kind, $version, $state, str_repeat('b', 64), $fact, $fact === null ? null : '{}']);
            self::fail('Neplatný řádek prošel.');
        } catch (\PDOException $refused) {
            self::assertSame(4025, $refused->errorInfo[1]);
            self::assertStringContainsString($constraint, $refused->getMessage());
        }
    }

    public static function invalidRows(): iterable
    {
        $hash = str_repeat('f', 64);
        yield 'neznámý druh' => ['fund', 1, 'active', $hash, 'chk_ntpr_kind'];
        yield 'nulová verze' => ['pool', 0, 'active', $hash, 'CONSTRAINT_1'];
        yield 'neznámý stav' => ['pool', 1, 'deleted', $hash, 'CONSTRAINT_3'];
        yield 'rozhodnutí bez otisku' => ['decision', 1, 'active', null, 'CONSTRAINT_4'];
        yield 'fond bez opor' => ['pool', 1, 'active', null, 'chk_ntpr_funding'];
        yield 'vazba bez opor' => ['link', 1, 'active', null, 'chk_ntpr_funding'];
    }

    public function testCopiedPoolReplacesItsMembersAndLeavesOtherPools(): void
    {
        $this->pool('revenue', 'line:1', ['line:1', 'line:9']);
        $this->pool('revenue', 'line:5', ['line:5', 'line:6']);
        $this->pool('expense', 'line:1', ['line:1']);
        $id = $this->save('pool', 'revenue|line:1', $payload = ['payload' => ['evidence' => 'Uložený podklad'], 'members' => ['line:1', 'line:2']]);

        $this->copy(['pool' => ['revenue|line:1' => ['id' => $id, 'payload' => $payload]]]);

        self::assertSame(['revenue|line:1' => ['line:1', 'line:2'], 'revenue|line:5' => ['line:5', 'line:6'], 'expense|line:1' => ['line:1']],
            $this->members());
        self::assertSame(['revenue|line:1' => $id, 'revenue|line:5' => null, 'expense|line:1' => null], $this->origins());

        $this->copy([], ['pool' => ['revenue|line:1']]);
        self::assertSame(['revenue|line:1' => [], 'revenue|line:5' => ['line:5', 'line:6'], 'expense|line:1' => ['line:1']], $this->members());
    }

    public function testRemovedLinkLeavesOtherCostsOfTheSource(): void
    {
        foreach (['line:7', 'line:8'] as $cost) $this->patch('link', ['source_id' => 'line:1', 'cost_id' => $cost, 'payload' => ['amount_cents' => 100]]);
        $this->copy([], ['link' => ['line:1|line:7']]);
        self::assertSame(['line:1|line:8'], array_keys($this->drafts->records($this->supplier, $this->draft, 'link', ['line:1|line:7', 'line:1|line:8'])));
    }

    /** Otisk fondu v konceptu členy nenese, proto původ po jejich úpravě nesmí zůstat. */
    public function testChangedMembersClearOnlyTheOriginOfTheirPool(): void
    {
        $ids = [];
        foreach (['line:1', 'line:5'] as $anchor) {
            $this->pool('revenue', $anchor, [$anchor]);
            $ids["revenue|{$anchor}"] = $this->save('pool', "revenue|{$anchor}", []);
        }
        $this->drafts->linkPeriodRecords($this->supplier, $this->draft, 'pool', $ids);
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', ['line:2'], []);
        self::assertSame(['revenue|line:1' => null, 'revenue|line:5' => $ids['revenue|line:5']], array_slice($this->origins(), 0, 2));
    }

    /** Kotva je členem fondu od uložení a odebrání členů ji nechá; zanikne jen s fondem. */
    public function testAnchorIsAlwaysAMember(): void
    {
        $this->patch('pool', ['pool_kind' => 'revenue', 'anchor' => 'line:1', 'payload' => ['evidence' => 'Syntetický podklad']]);
        self::assertSame(['line:1'], $this->members()['revenue|line:1']);
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', ['line:2'], []);
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', [], ['line:1', 'line:2']);
        self::assertSame(['line:1'], $this->members()['revenue|line:1']);
        // Záznam období bez kotvy.
        $this->copy(['pool' => ['revenue|line:5' => ['id' => null, 'payload' => ['payload' => ['evidence' => 'Starší podklad'], 'members' => ['line:6']]]]]);
        self::assertSame(['line:5', 'line:6'], $this->members()['revenue|line:5']);
        $this->drafts->patchRecords($this->supplier, $this->draft, $this->revision(), 'pool', [], [['pool_kind' => 'revenue', 'anchor' => 'line:1']]);
        self::assertSame([], $this->members()['revenue|line:1']);
    }

    /** Opakované přidání kotvy ani pokus ji odebrat obsah fondu nemění, původ z období proto zůstane. */
    public function testUnchangedMembersKeepTheOriginOfTheirPool(): void
    {
        $this->pool('revenue', 'line:1', ['line:2']);
        $id = $this->save('pool', 'revenue|line:1', []);
        $this->drafts->linkPeriodRecords($this->supplier, $this->draft, 'pool', ['revenue|line:1' => $id]);
        $revision = $this->revision();
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', ['line:1', 'line:2'], []);
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', [], ['line:1']);
        self::assertSame($revision, $this->revision());
        self::assertSame(['revenue|line:1' => $id], array_slice($this->origins(), 0, 1));
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), 'revenue', 'line:1', [], ['line:2']);
        self::assertSame($revision + 1, $this->revision());
        self::assertSame(['revenue|line:1' => null], array_slice($this->origins(), 0, 1));
    }

    /** Kotvu doplní migrace každému fondu zvlášť podle druhu, i když ji jako člena drží jiný fond; ostatní členy nemění. */
    public function testMigrationAddsAnAnchorHeldByAnotherFund(): void
    {
        $this->pool('revenue', 'line:1', ['line:2']);
        $this->pool('revenue', 'line:5', ['line:1']);
        $this->pool('expense', 'line:1', []);
        $this->pdo->prepare("DELETE FROM nonprofit_tax_draft_funding_members WHERE supplier_id=? AND draft_id=? AND member_id=anchor AND anchor='line:1' AND pool_kind='revenue'")
            ->execute([$this->supplier, $this->draft]);
        $this->pdo->exec((string) file_get_contents(dirname(__DIR__, 4) . '/db/migrations/2541_nonprofit_tax_draft_pool_anchor_members.sql'));
        self::assertSame(['revenue|line:1' => ['line:1', 'line:2'], 'revenue|line:5' => ['line:1', 'line:5'], 'expense|line:1' => ['line:1']], $this->members());
    }

    private function save(string $kind, string $key, array $payload): int
    {
        return $this->records->append($this->supplier, $this->period, self::POSTURE, $kind, $key,
            ['payload' => $payload, 'record_hash' => str_repeat('b', 64), 'fact_hash' => str_repeat('c', 64), 'row' => []], null, $this->actor);
    }

    private function pool(string $kind, string $anchor, array $members): void
    {
        $this->patch('pool', ['pool_kind' => $kind, 'anchor' => $anchor, 'payload' => ['evidence' => 'Syntetický podklad']]);
        $this->drafts->patchMembers($this->supplier, $this->draft, $this->revision(), $kind, $anchor, $members, []);
    }

    private function patch(string $kind, array $item): void
    {
        $this->drafts->patchRecords($this->supplier, $this->draft, $this->revision(), $kind, [$item], []);
    }

    private function copy(array $writes, array $deletes = []): void
    {
        $this->drafts->copyPeriodRecords($this->supplier, $this->draft, $this->revision(), $writes, $deletes);
    }

    private function revision(): int { return $this->drafts->find($this->supplier, $this->draft)['revision_no']; }

    private function members(): array
    {
        return $this->drafts->poolMembers($this->supplier, $this->draft, ['revenue|line:1', 'revenue|line:5', 'expense|line:1']);
    }

    /** @return array<string,?int> */
    private function origins(): array
    {
        $found = $this->drafts->records($this->supplier, $this->draft, 'pool', ['revenue|line:1', 'revenue|line:5', 'expense|line:1']);
        return array_map(static fn (string $key): ?int => $found[$key]['period_record_id'] ?? null,
            array_combine($keys = ['revenue|line:1', 'revenue|line:5', 'expense|line:1'], $keys));
    }
}
