<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\NonprofitTaxSourceRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\Dimension\SystemDimensionCatalog;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6SourceFactProjection;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotBatchReader;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Řetězec storen v podkladech J6: stránkovaná čtečka musí dát stejné řádky a zjištění jako starší čtečka při celé
 * stránce i po jednom řádku. Syntetická data, rok 2026, rámec 504.
 */
final class J6ReversedPairTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \DI\Container $container;
    private Connection $db;
    private PDO $pdo;
    private int $supplier;
    private int $period;
    private int $next;
    private int $actor;
    private array $catalog;
    private int $kind;
    private array $accounts = [];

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
        $this->pdo->prepare("UPDATE supplier SET accounting_mode='double_entry',taxpayer_type='po' WHERE id=?")->execute([$this->supplier]);
        $periods = new AccountingPeriodRepository($this->db);
        $this->period = $periods->create($this->supplier, 2026, '2026-01-01', '2026-12-31');
        $this->next = $periods->create($this->supplier, 2027, '2027-01-01', '2027-12-31');
        $this->pdo->prepare("INSERT INTO supplier_accounting_frameworks(supplier_id,effective_from,accounting_framework) VALUES(?,'1900-01-01','cz_504')")->execute([$this->supplier]);
        (new ChartOfAccountsSeeder($this->db))->seedForSupplier($this->supplier, '2026-01-01');
        $this->catalog = (new SystemDimensionCatalog($this->db))->ensureForFramework($this->supplier, '2026-01-01');
        $this->pdo->prepare('INSERT INTO dimension_values(type_id,supplier_id,code,name) VALUES(?,?,?,?)')
            ->execute([$this->catalog['activity_kind']['id'], $this->supplier, 'SYN', 'Syntetický druh činnosti']);
        $this->kind = (int) $this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare("SELECT account_code,id FROM chart_of_accounts WHERE supplier_id=? AND account_code IN ('211','221','518','602','648','911')");
        $stmt->execute([$this->supplier]);
        $this->accounts = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
        self::assertCount(6, $this->accounts, 'Osnova 504 musí mít účty 211, 221, 518, 602, 648 a 911.');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) $this->pdo->rollBack();
    }

    /** Řetězec A → B → C (storno storna) zůstává celý jako v hlavní knize. */
    public function testReversalChainStaysWhole(): void
    {
        $a = $this->post('2026-02-01', '518', '100.00', true);
        $b = $this->reverse($a, '2026-02-10');
        $c = $this->reverse($b, '2026-02-20');

        $this->assertSameAsLegacy(array_map(fn (int $entry): string => 'line:' . $this->line($entry, '518'), [$a, $b, $c]));
    }

    /** @param list<string> $expectedIds */
    private function assertSameAsLegacy(array $expectedIds, ?int $period = null, string $rules = J6SourceRules::LATEST): void
    {
        [$legacyRows, $legacyFindings] = $this->legacy($period, $rules);
        sort($expectedIds, SORT_NATURAL);
        self::assertSame($expectedIds, array_keys($legacyRows), 'Řádky starší čtečky');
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
            $page = $reader->page($this->supplier, $period ?? $this->period, $cursor, $limit, $limit === 1, $rules);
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

    private function legacySnapshot(?int $period = null, string $rules = J6SourceRules::LATEST): array
    {
        return $this->container->get(NonprofitTaxSourceRepository::class)->snapshot($this->supplier, $period ?? $this->period, false, $rules);
    }

    private static function sorted(array $findings): array
    {
        usort($findings, static fn (array $a, array $b): int => [$a['line_id'], $a['code']] <=> [$b['line_id'], $b['code']]);
        return $findings;
    }

    /**
     * Zaúčtovaný zápis: výnos 6xx na straně Dal proti 221, náklad 5xx na straně Má dáti proti 221 (s `$debit` jiná
     * protistrana). Řádek 5/6 s dimenzemi (hlavní činnost, druh, předmět daně) nebo bez nich. S `$reverses` je zápis
     * stornem daného zápisu (červené storno: stejné strany, záporné částky).
     */
    private function post(string $date, string $account, string $amount, bool $dimensions, ?string $debit = null, ?int $reverses = null, bool $red = false): int
    {
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type,description) VALUES(?,?,?,'manual','Syntetický zápis')")
            ->execute([$this->supplier, $date < '2027-01-01' ? $this->period : $this->next, $date]);
        $entry = (int) $this->pdo->lastInsertId();
        $revenue = str_starts_with($account, '6');
        $lines = $revenue ? [[$debit ?? '221', 'debit'], [$account, 'credit']] : [[$account, 'debit'], [$debit ?? '221', 'credit']];
        foreach ($lines as $no => [$code, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount,is_red_storno) VALUES(?,?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $no + 1, $this->accounts[$code], $side, $amount, $red ? 1 : 0]);
            $line = (int) $this->pdo->lastInsertId();
            if ($dimensions && $code === $account) {
                foreach (['activity' => $this->catalog['activity']['values']['main'], 'activity_kind' => $this->kind,
                    'tax_regime' => $this->catalog['tax_regime']['values']['subject']] as $axis => $value) {
                    $this->pdo->prepare("INSERT INTO journal_entry_line_dimensions(supplier_id,line_id,dimension_type_id,dimension_value_id,assignment_origin) VALUES(?,?,?,?,'explicit')")
                        ->execute([$this->supplier, $line, $this->catalog[$axis]['id'], $value]);
                }
            }
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
        if ($reverses !== null) $this->pdo->prepare('UPDATE journal_entries SET reversed_by=? WHERE supplier_id=? AND id=?')->execute([$entry, $this->supplier, $reverses]);
        return $entry;
    }

    /** Ruční storno celého zápisu službou (zrcadlo převezme dimenze originálu). */
    private function reverse(int $entry, string $date): int
    {
        return $this->container->get(PostingService::class)->reverseManual($this->supplier, $entry,
            ['entry_date' => $date, 'posted_by' => $this->actor, 'user_id' => $this->actor]);
    }

    private function line(int $entry, string $account): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM journal_entry_lines WHERE supplier_id=? AND entry_id=? AND account_id=?');
        $stmt->execute([$this->supplier, $entry, $this->accounts[$account]]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(1, $ids);
        return (int) $ids[0];
    }
}
