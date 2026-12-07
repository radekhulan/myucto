<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\FinancialStatementService;
use MyInvoice\Service\Accounting\Reports\StatementOverrideService;
use MyInvoice\Service\Report\CrossCheckSuite;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Výkaz bez zadaného dne a zápisy s datem po dnešku.
 *
 * Vzor: syntetika výnosových úroků s několika analytikami, z nichž jedna vznikla později
 * a má jediný zápis ke konci období, výjimka jedné analytiky nákladových úroků (J.1.)
 * a období uzavřené před jeho koncem. Výkaz bez dne vycházel k dnešku, takže zápis
 * ke konci období v něm chyběl, zatímco hlavní kniha i předvaha ho měly: VH ve VZZ
 * se lišil od VH z hlavní knihy a kontroly výkazu přesto hlásily shodu.
 *
 * Období leží v budoucnosti (2099), takže dnešek je vždy před jeho koncem.
 */
#[Group('integration')]
final class StatementLaterEntriesTest extends TestCase
{
    private const YEAR = 2099;
    private const ENDS_ON = self::YEAR . '-12-31';

    private Connection $db;
    private PostingService $posting;
    private FinancialStatementService $statements;
    private StatementOverrideService $overrides;
    private CrossCheckSuite $crossCheck;
    private AccountingPeriodRepository $periods;

    private int $supplierId = 0;
    private int $userId = 0;
    private int $periodId = 0;
    private bool $inTx = false;

    protected function setUp(): void
    {
        $rootDir = dirname(__DIR__, 4);
        if (!is_file($rootDir . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje — test vyžaduje DB connection.');
        }
        $container = Bootstrap::buildContainer();
        $this->db         = $container->get(Connection::class);
        $this->posting    = $container->get(PostingService::class);
        $this->statements = $container->get(FinancialStatementService::class);
        $this->overrides  = $container->get(StatementOverrideService::class);
        $this->crossCheck = $container->get(CrossCheckSuite::class);
        $this->periods    = $container->get(AccountingPeriodRepository::class);
        $seeder           = $container->get(ChartOfAccountsSeeder::class);

        $pdo = $this->db->pdo();
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $currencyId   = (int) ($pdo->query("SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
        $vatRateId    = (int) ($pdo->query('SELECT id FROM vat_rates ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $czId         = (int) ($pdo->query("SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1")->fetchColumn() ?: 0);
        self::assertGreaterThan(0, $this->userId * $currencyId * $vatRateId * $czId, 'Chybí základní data testovací DB.');

        $pdo->beginTransaction();
        $this->inTx = true;

        $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id)
             VALUES (?, "Testovací 1", "Praha", "11000", ?, "pozdejsi-zapisy@example.com", ?, ?)'
        )->execute(['Pozdější zápisy test s.r.o.', $czId, $currencyId, $vatRateId]);
        $this->supplierId = (int) $pdo->lastInsertId();
        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $this->periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::ENDS_ON);
        $pdo->prepare(
            "INSERT INTO accounting_supplier_settings (supplier_id, statement_scope_override) VALUES (?, 'full')
             ON DUPLICATE KEY UPDATE statement_scope_override = 'full'"
        )->execute([$this->supplierId]);

        $this->analytic('662', '662.000', 'Úroky', 'revenue', 'credit');
        $this->analytic('662', '662.100', 'Úroky ze zápůjčky A', 'revenue', 'credit');
        $this->analytic('562', '562.000', 'Úroky ovládaná osoba', 'expense', 'debit');
        $this->analytic('562', '562.100', 'Úroky z úvěru', 'expense', 'debit');

        $version = (int) $pdo->query(
            "SELECT id FROM statement_versions WHERE statement_type = 'income_statement' AND version_code = 'vyhl500-2002/2024'"
        )->fetchColumn();
        self::assertGreaterThan(0, $version, 'Seed verze VZZ 500 chybí.');
        $this->overrides->save($this->supplierId, $version, [['account_prefix' => '562.000', 'row_code' => 'J.1.']], $this->userId);

        $this->post('221', '662.100', 523_888.78, self::YEAR . '-04-17');
        $this->post('562.000', '221', 1_603.00, self::YEAR . '-06-30');
        $this->post('562.100', '221', 901_306.57, self::YEAR . '-09-30');
        // Analytika založená později (vyšší id) s jediným zápisem ke konci období.
        $this->analytic('662', '662.200', 'Úroky ze zápůjčky B', 'revenue', 'credit');
        $this->post('221', '662.200', 766_512.00, self::ENDS_ON);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->inTx) {
            $pdo = $this->db->pdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->db->close();
        }
    }

    public function testClosedPeriodStatementWithoutDateIsAtPeriodEnd(): void
    {
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$this->periodId]);

        $vzz = $this->statements->incomeStatement($this->supplierId, $this->periodId, null, 'full');

        self::assertSame(self::ENDS_ON, $vzz['as_of']);
        $interest = $this->row($vzz['rows'], 'VI.2.');
        self::assertSame(129_040_078, self::cents($interest['amount']), 'Obě analytiky 662 ve VI.2., i ta založená později.');
        self::assertSame(160_300, self::cents($this->row($vzz['rows'], 'J.1.')['amount']), 'Výjimka 562.000 → J.1.');
        self::assertSame(90_130_657, self::cents($this->row($vzz['rows'], 'J.2.')['amount']), 'Zbytek 562 → J.2.');
        self::assertSame(38_749_121, self::cents($this->row($vzz['rows'], 'VH')['amount']));
        self::assertTrue($vzz['checks']['profit_matches']);
        self::assertSame([], $vzz['checks']['unmapped_accounts']);
        self::assertNull($vzz['checks']['later_entries']);

        $bs = $this->statements->balanceSheet($this->supplierId, $this->periodId, null, 'full');
        self::assertSame(self::ENDS_ON, $bs['as_of']);
        self::assertTrue($bs['checks']['balanced']);
        self::assertSame(38_749_121, self::cents($this->row($bs['liabilities'], 'P.A.V.')['amount']));

        $checks = [];
        foreach ($this->crossCheck->run($this->supplierId, self::YEAR) as $r) {
            $checks[$r['check']] = $r;
        }
        self::assertArrayHasKey('income_statement_vs_ledger', $checks);
        self::assertTrue($checks['income_statement_vs_ledger']['ok'], 'VZZ = hlavní kniha: rozdíl ' . $checks['income_statement_vs_ledger']['difference']);
        self::assertTrue($checks['profit_balance_vs_income']['ok']);
    }

    public function testStatementBeforePeriodEndReportsLaterEntries(): void
    {
        $asOf = self::YEAR . '-12-30';

        $vzz = $this->statements->incomeStatement($this->supplierId, $this->periodId, $asOf, 'full');
        self::assertSame(52_388_878, self::cents($this->row($vzz['rows'], 'VI.2.')['amount']));
        self::assertSame(-37_902_079, self::cents($this->row($vzz['rows'], 'VH')['amount']));
        self::assertSame([
            'entries' => 1,
            'profit_entries' => 1,
            'last_date' => self::ENDS_ON,
            'profit_effect' => 766_512.0,
            'period_ends_on' => self::ENDS_ON,
        ], $vzz['checks']['later_entries'], 'Zápis ke konci období ve výkazu k 30. 12. chybí a kontrola ho musí ohlásit.');

        $full = $this->statements->incomeStatement($this->supplierId, $this->periodId, self::ENDS_ON, 'full');
        self::assertSame(
            self::cents($this->row($vzz['rows'], 'VH')['amount']) + self::cents($vzz['checks']['later_entries']['profit_effect']),
            self::cents($this->row($full['rows'], 'VH')['amount']),
            'VH k dni výkazu + vliv pozdějších zápisů = VH ke konci období.',
        );

        $bs = $this->statements->balanceSheet($this->supplierId, $this->periodId, $asOf, 'full');
        self::assertSame(1, $bs['checks']['later_entries']['entries'] ?? null);
        $view = $this->statements->accountView($this->supplierId, $this->periodId, $asOf);
        self::assertSame(766_512.0, $view['checks']['later_entries']['profit_effect'] ?? null);
    }

    private function analytic(string $parent, string $code, string $name, string $type, string $side): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplierId, $parent]);
        $parentId = (int) $stmt->fetchColumn();
        self::assertGreaterThan(0, $parentId, 'Osnova musí mít účet ' . $parent . '.');
        $pdo->prepare(
            'INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active)
             VALUES (?, ?, ?, ?, ?, 0, ?, 1)'
        )->execute([$this->supplierId, $code, $name, $type, $side, $parentId]);
    }

    private function post(string $debit, string $credit, float $amount, string $date): void
    {
        $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => $debit, 'side' => 'debit', 'amount' => $amount],
            ['account_code' => $credit, 'side' => 'credit', 'amount' => $amount],
        ], [
            'entry_date'  => $date,
            'description' => 'Pozdější zápisy ' . $debit . '/' . $credit,
            'posted'      => true,
            'user_id'     => $this->userId,
        ]);
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function row(array $rows, string $code): array
    {
        foreach ($rows as $row) {
            if ((string) $row['row_code'] === $code) {
                return $row;
            }
        }
        self::fail('Řádek ' . $code . ' ve výkazu chybí.');
    }

    private static function cents(float|int $amount): int
    {
        return (int) round($amount * 100);
    }
}
