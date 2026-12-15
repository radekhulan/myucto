<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\Dimension\NonprofitActivitySetup;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Nastavení Činnosti spolku 504 (`api/bin/setup-nonprofit-activity.php`): náhled nic nezapíše,
 * provedení založí systémové dimenze, implikace podle předpon kódů střediska a doplní Činnost
 * zaúčtovaným řádkům s auditní stopou, opakovaný běh nic nezmění. Syntetický spolek, rok 2025.
 */
#[Group('integration')]
final class NonprofitActivitySetupTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PDO $pdo;
    private NonprofitActivitySetup $setup;
    private int $supplier;
    private int $actor;
    private int $period;
    private int $center;
    /** @var array<string,int> */
    private array $values = [];
    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->setup = $container->get(NonprofitActivitySetup::class);
        $dimensions = $container->get(DimensionService::class);
        $this->pdo->beginTransaction();
        $seed = (int) $this->pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn();
        $this->actor = (int) $this->pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $this->supplier = $this->createIsolatedSupplier($this->pdo, $seed);
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po',dimensions_enabled=1,supplier_group_id=NULL WHERE id=?")->execute([$this->supplier]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'2025-01-01','cz_504')")
            ->execute([$this->supplier]);
        $this->period = (new AccountingPeriodRepository($this->db))->create($this->supplier, 2025, '2025-01-01', '2025-12-31');
        foreach (['221' => 'asset', '501' => 'expense', '518' => 'expense', '602' => 'revenue'] as $code => $type) {
            $this->pdo->prepare('INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,?,?)')
                ->execute([$this->supplier, (string) $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[(string) $code] = (int) $this->pdo->lastInsertId();
        }
        $this->center = $dimensions->ensureDefaultTypes($this->supplier, ['stredisko'])['cost_center'];
        foreach (['100' => 'Sportovní oddíl', '200' => 'Pronájem', '010' => 'Správa', '900' => 'Nezařazené'] as $code => $name) {
            $this->values[(string) $code] = (int) $dimensions->createValue($this->supplier, $this->center, ['code' => (string) $code, 'name' => $name], $this->actor)['id'];
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testDryRunApplyAndRepeatedRunAreIdempotent(): void
    {
        $expense = $this->entry('2025-02-01', '501', 'debit', ['100' => 1.0]);
        $split = $this->entry('2025-03-01', '518', 'debit', ['100' => 0.5, '200' => 0.5]);
        $revenue = $this->entry('2025-04-01', '602', 'credit', ['200' => 1.0]);
        $admin = $this->entry('2025-05-01', '501', 'debit', ['010' => 1.0]);
        $early = $this->entry('2025-01-15', '501', 'debit', ['100' => 1.0]);
        $prefixes = ['1' => 'main', '2' => 'economic', '0' => 'main'];

        $preview = $this->setup->run($this->supplier, [], $prefixes, null, '2025-02-01', false, $this->actor);
        self::assertSame(['activity', 'activity_kind', 'tax_regime'], $preview['system']['created']);
        self::assertSame(['010' => 'set', '100' => 'set', '200' => 'set', '900' => 'skip'], $this->actions($preview));
        self::assertSame('preview', $preview['periods'][0]['status']);
        self::assertSame(4, $preview['periods'][0]['changed_lines']);
        self::assertNull($preview['check']);
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM dimension_types WHERE supplier_id=? AND system_key IS NOT NULL"), 'Náhled nic nezapíše.');
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM dimension_value_implications WHERE supplier_id=?'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?'));

        $applied = $this->setup->run($this->supplier, [], $prefixes, null, '2025-02-01', true, $this->actor);
        self::assertSame('applied', $applied['periods'][0]['status']);
        self::assertSame(4, $applied['periods'][0]['changed_lines']);
        self::assertNotNull($applied['periods'][0]['batch_id']);
        self::assertSame(0, $applied['check']['missing_lines'], 'Od data --from nezbyl řádek bez Činnosti.');
        self::assertSame([['period_id' => $this->period, 'ok' => false]], array_map(static fn (array $row): array => ['period_id' => $row['period_id'], 'ok' => $row['ok']], $applied['check']['periods']),
            'Řádek před --from zůstal bez Činnosti, výkaz celého období to ohlásí.');
        $activity = $this->activity();
        self::assertSame(['main', 'derived', 'j6_bulk:' . $applied['periods'][0]['batch_id'] . ':implication:' . $this->values['100']], $activity[$expense]);
        self::assertSame(['economic', 'derived'], array_slice($activity[$revenue], 0, 2));
        self::assertSame(['main', 'derived'], array_slice($activity[$admin], 0, 2));
        self::assertSame(['split', 'derived'], array_slice($activity[$split], 0, 2));
        self::assertArrayNotHasKey($early, $activity, 'Řádek před --from zůstal beze změny.');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM activity_log WHERE supplier_id=? AND action='dimension.nonprofit_activity_setup'"));

        $again = $this->setup->run($this->supplier, [], $prefixes, null, null, true, $this->actor);
        self::assertSame([], $again['system']['created']);
        self::assertSame(['010' => 'keep', '100' => 'keep', '200' => 'keep', '900' => 'skip'], $this->actions($again));
        self::assertSame('applied', $again['periods'][0]['status'], 'Bez --from se doplní i řádek z ledna.');
        self::assertSame(1, $again['periods'][0]['changed_lines']);
        self::assertSame(0, $again['check']['missing_lines']);
        self::assertTrue($again['check']['periods'][0]['ok'], 'Výkaz 504 se spočítá.');

        $third = $this->setup->run($this->supplier, [], $prefixes, null, null, true, $this->actor);
        self::assertSame('nothing', $third['periods'][0]['status'], 'Opakovaný běh nic nezmění.');
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM nonprofit_source_classification_batches WHERE supplier_id=?'));
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM dimension_value_implications WHERE supplier_id=?'));
    }

    public function testExactMapWinsAndUnknownCodeIsRefused(): void
    {
        $report = $this->setup->run($this->supplier, ['100' => 'economic'], ['1' => 'main'], null, null, false, $this->actor, 'main');
        self::assertSame(['010' => 'set', '100' => 'set', '200' => 'set', '900' => 'set'], $this->actions($report));
        self::assertSame('economic', array_column($report['implications'], 'activity', 'code')['100']);
        $this->expectException(\RuntimeException::class);
        $this->setup->run($this->supplier, ['XYZ' => 'main'], [], null, null, false, $this->actor);
    }

    /** @return array<string,string> */
    private function actions(array $report): array
    {
        $out = array_column($report['implications'], 'action', 'code');
        $out = array_combine(array_map('strval', array_keys($out)), $out);
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @return array<int,array{0:string,1:?string,2:?string}> zápis => [činnost nebo split, původ, odkaz] */
    private function activity(): array
    {
        $out = [];
        $stmt = $this->pdo->prepare("SELECT l.entry_id, v.semantic_key, d.assignment_origin, d.assignment_origin_ref FROM journal_entry_lines l
            JOIN journal_entry_line_dimensions d ON d.line_id = l.id JOIN dimension_types t ON t.id = d.dimension_type_id AND t.system_key = 'activity'
            JOIN dimension_values v ON v.id = d.dimension_value_id WHERE l.supplier_id = ?");
        $stmt->execute([$this->supplier]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['entry_id']] = [(string) $row['semantic_key'], $row['assignment_origin'], $row['assignment_origin_ref']];
        }
        $stmt = $this->pdo->prepare("SELECT DISTINCT l.entry_id, s.assignment_origin, s.assignment_origin_ref FROM journal_entry_lines l
            JOIN journal_entry_line_dimension_splits s ON s.line_id = l.id JOIN dimension_types t ON t.id = s.dimension_type_id AND t.system_key = 'activity'
            WHERE l.supplier_id = ?");
        $stmt->execute([$this->supplier]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['entry_id']] = ['split', $row['assignment_origin'], $row['assignment_origin_ref']];
        }
        return $out;
    }

    /** @param array<string,float> $centers kód střediska => podíl */
    private function entry(string $date, string $account, string $side, array $centers): int
    {
        $this->pdo->prepare('INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description,posted_at) VALUES(?,?,?,?,?,NOW())')
            ->execute([$this->supplier, $this->period, $date, 'manual', 'Syntetický zápis']);
        $entry = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,1,?,?,100),(?,?,2,?,?,100)')
            ->execute([$this->supplier, $entry, $this->accounts[$account], $side, $this->supplier, $entry, $this->accounts['221'], $side === 'debit' ? 'credit' : 'debit']);
        $line = $this->scalar('SELECT id FROM journal_entry_lines WHERE entry_id=' . $entry . ' AND line_no=1 AND supplier_id=?');
        if (count($centers) === 1) {
            $this->pdo->prepare('INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id) VALUES(?,?,?,?)')
                ->execute([$this->supplier, $line, $this->center, $this->values[(string) array_key_first($centers)]]);
        } else {
            foreach ($centers as $code => $share) {
                $this->pdo->prepare('INSERT INTO journal_entry_line_dimension_splits(supplier_id,line_id,dimension_type_id,dimension_value_id,share) VALUES(?,?,?,?,?)')
                    ->execute([$this->supplier, $line, $this->center, $this->values[(string) $code], $share]);
            }
        }
        return $entry;
    }

    private function scalar(string $sql): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->supplier]);
        return (int) $stmt->fetchColumn();
    }
}
