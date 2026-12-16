<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Report\PayrollMigrationReconciliationService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Kontrola převzatých mezd proti účetnictví po měsících: leden sedí (i přes
 * úhrady, vratky přeplatků z banky a pokladny, daňový bonus, storno dvojici,
 * počáteční stav a haléřové zaokrouhlení),
 * únor má v nákladech mezd náhradu mzdy navíc a březen není zaúčtovaný vůbec.
 */
#[Group('integration')]
final class PayrollTakeoverAccountingCheckTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollMigrationReconciliationService $reconciliation;
    private int $supplierId = 0;
    private int $periodId = 0;
    /** @var array<string,int> */
    private array $accounts = [];

    protected function setUp(): void
    {
        try {
            $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
            $this->db = $container->get(Connection::class);
            $this->reconciliation = $container->get(PayrollMigrationReconciliationService::class);
        } catch (\Throwable $exception) {
            self::markTestSkipped('DI/DB nedostupné: ' . $exception->getMessage());
        }
        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        if ($source === 0) {
            self::markTestSkipped('Chybí výchozí firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare('INSERT INTO payroll_module_state (supplier_id, status, start_period) VALUES (?, "active", "2026-08-01")')
            ->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
             VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")',
        )->execute([$this->supplierId]);
        $this->periodId = (int) $pdo->lastInsertId();
        // Analytiky 336 schválně obráceně proti výchozí kontaci (sociální na .200):
        // porovnává se na syntetice, převzatý deník je může mít po svém.
        foreach ([
            '521.000' => 'expense', '524.100' => 'expense', '524.200' => 'expense',
            '331' => 'liability', '336.100' => 'liability', '336.200' => 'liability',
            '342' => 'liability', '221' => 'asset',
        ] as $code => $type) {
            $pdo->prepare('INSERT INTO chart_of_accounts (supplier_id, account_code, name, account_type) VALUES (?, ?, ?, ?)')
                ->execute([$this->supplierId, $code, 'Syntetický účet ' . $code, $type]);
            $this->accounts[$code] = (int) $pdo->lastInsertId();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->rollBack();
            }
            $this->db->close();
        }
    }

    public function testMonthlyTakeoverIsComparedWithJournalTurnovers(): void
    {
        // Dva syntetické pracovní poměry v lednu a únoru, jeden v březnu.
        $this->takeover('2026-01', 'R-1', 30_000_00, 2_130_00, 1_350_00, 7_440_00, 2_700_00, 2_500_00);
        $this->takeover('2026-01', 'R-2', 20_000_00, 1_420_00, 900_00, 4_960_00, 1_800_00, 1_500_00);
        $this->takeover('2026-02', 'R-1', 32_000_00, 2_272_00, 1_440_00, 7_936_00, 2_880_00, 2_800_00);
        $this->takeover('2026-02', 'R-2', 20_000_00, 1_420_00, 900_00, 4_960_00, 1_800_00, 1_500_00);
        $this->takeover('2026-03', 'R-1', 30_000_00, 2_130_00, 1_350_00, 7_440_00, 2_700_00, 2_500_00);

        // Leden: předpis mezd, pojistného a daně ke konci měsíce mzdy.
        $this->entry('2026-01-31', 'manual', [
            ['521.000', 'debit', '50000.00'], ['331', 'credit', '50000.00'],
            ['524.100', 'debit', '12400.00'], ['336.200', 'credit', '12400.00'],
            ['524.200', 'debit', '4500.00'], ['336.100', 'credit', '4500.00'],
            ['331', 'debit', '5800.00'], ['336.200', 'credit', '3550.00'], ['336.100', 'credit', '2250.00'],
            // Záloha o 40 haléřů jinak: zaokrouhlení, ne rozdíl.
            ['331', 'debit', '4000.40'], ['342', 'credit', '4000.40'],
        ]);
        // Úhrada pojistného a daňový bonus: MD závazkových účtů předpis nemění.
        $this->entry('2026-01-20', 'bank', [['336.100', 'debit', '9000.00'], ['221', 'credit', '9000.00']]);
        $this->entry('2026-01-31', 'manual', [['342', 'debit', '500.00'], ['331', 'credit', '500.00']]);
        // Vratka přeplatku od finančního úřadu a od pojišťovny: peněžní pohyb na
        // straně Dal závazku, žádný předpis mezd.
        $this->entry('2026-01-25', 'bank', [['221', 'debit', '3000.00'], ['342', 'credit', '3000.00']]);
        $this->entry('2026-01-26', 'cash', [['221', 'debit', '250.00'], ['336.100', 'credit', '250.00']]);
        $this->entry('2026-01-27', 'manual', [['221', 'debit', '700.00'], ['342', 'credit', '700.00']]);
        $this->entry('2026-01-28', 'manual', [['221', 'debit', '180.00'], ['336.100', 'credit', '180.00']]);
        // Stornovaný zápis a jeho storno (až v únoru) se nepočítají ani v jednom měsíci.
        $original = $this->entry('2026-01-31', 'manual', [['521.000', 'debit', '10000.00'], ['331', 'credit', '10000.00']]);
        $storno = $this->entry('2026-02-05', 'manual', [['521.000', 'debit', '10000.00', true], ['331', 'credit', '10000.00', true]]);
        $this->db->pdo()->prepare('UPDATE journal_entries SET reversed_by = ? WHERE supplier_id = ? AND id = ?')
            ->execute([$storno, $this->supplierId, $original]);
        // Počáteční stav se nepočítá.
        $this->entry('2026-01-01', 'opening', [['221', 'debit', '7777.00'], ['336.100', 'credit', '7777.00']]);

        // Únor: v nákladech mezd je navíc náhrada mzdy, kterou převzetí nemá.
        $this->entry('2026-02-28', 'manual', [
            ['521.000', 'debit', '60000.00'], ['331', 'credit', '60000.00'],
            ['524.100', 'debit', '12896.00'], ['336.200', 'credit', '12896.00'],
            ['524.200', 'debit', '4680.00'], ['336.100', 'credit', '4680.00'],
            ['331', 'debit', '6032.00'], ['336.200', 'credit', '3692.00'], ['336.100', 'credit', '2340.00'],
            ['331', 'debit', '4300.00'], ['342', 'credit', '4300.00'],
        ]);

        $check = $this->reconciliation->report($this->supplierId, 2026)['accounting_check'];

        self::assertSame(
            ['gross_employment', 'employer_insurance', 'insurance_payable', 'tax_payable'],
            array_column($check['metrics'], 'metric'),
        );
        self::assertSame(['521'], $check['metrics'][0]['accounts']);
        self::assertSame(['336'], $check['metrics'][2]['accounts']);
        self::assertSame(['2026-01', '2026-02', '2026-03'], array_column($check['months'], 'period'));
        [$january, $february, $march] = $check['months'];

        self::assertSame('match', $january['status']);
        self::assertSame(5_000_000, $january['metrics']['gross_employment']['accounting_minor']);
        self::assertSame(1_690_000, $january['metrics']['employer_insurance']['accounting_minor']);
        self::assertSame(2_270_000, $january['metrics']['insurance_payable']['reference_minor']);
        self::assertSame(2_270_000, $january['metrics']['insurance_payable']['accounting_minor']);
        self::assertSame(-40, $january['metrics']['tax_payable']['difference_minor']);
        self::assertSame('match', $january['metrics']['tax_payable']['status']);

        self::assertSame('differs', $february['status']);
        self::assertSame(5_200_000, $february['metrics']['gross_employment']['reference_minor']);
        self::assertSame(6_000_000, $february['metrics']['gross_employment']['accounting_minor']);
        self::assertSame(-800_000, $february['metrics']['gross_employment']['difference_minor']);
        self::assertSame('accounting_higher', $february['metrics']['gross_employment']['hint']);
        self::assertSame('match', $february['metrics']['insurance_payable']['status']);
        self::assertSame('match', $february['metrics']['tax_payable']['status']);

        self::assertSame('not_posted', $march['status']);
        self::assertSame(0, $march['metrics']['gross_employment']['accounting_minor']);
        self::assertSame('not_posted', $march['metrics']['gross_employment']['hint']);

        self::assertSame(13_200_000, $check['totals']['gross_employment']['reference_minor']);
        self::assertSame(11_000_000, $check['totals']['gross_employment']['accounting_minor']);
    }

    public function testYearWithoutTakeoverHasNoAccountingCheck(): void
    {
        $this->entry('2026-01-31', 'manual', [['521.000', 'debit', '1000.00'], ['331', 'credit', '1000.00']]);

        $check = $this->reconciliation->report($this->supplierId, 2026)['accounting_check'];

        self::assertSame([], $check['months']);
    }

    private function takeover(
        string $period,
        string $relationship,
        int $gross,
        int $employeeSocial,
        int $employeeHealth,
        int $employerSocial,
        int $employerHealth,
        int $advanceTax,
    ): void {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_migration_reference_totals
                (supplier_id, source, period_start, external_person_ref, external_relationship_ref, relation_type,
                 gross_minor, employee_social_minor, employee_health_minor, employer_social_minor,
                 employer_health_minor, advance_tax_minor, withholding_tax_minor, tax_bonus_minor)
             VALUES (?, "jmhz", ?, ?, ?, "employment", ?, ?, ?, ?, ?, ?, 0, 0)',
        )->execute([
            $this->supplierId, $period . '-01', 'P-' . $relationship, $relationship,
            $gross, $employeeSocial, $employeeHealth, $employerSocial, $employerHealth, $advanceTax,
        ]);
    }

    /** @param list<array{0:string,1:string,2:string,3?:bool}> $lines */
    private function entry(string $date, string $sourceType, array $lines): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO journal_entries (supplier_id, period_id, entry_date, document_no, description, source_type, posted_at)
             VALUES (?, ?, ?, ?, "Syntetický zápis", ?, NOW())',
        )->execute([$this->supplierId, $this->periodId, $date, 'SYN-' . bin2hex(random_bytes(4)), $sourceType]);
        $entryId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare(
            'INSERT INTO journal_entry_lines (entry_id, supplier_id, account_id, side, amount, is_red_storno, line_no)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($lines as $index => $line) {
            $insert->execute([
                $entryId, $this->supplierId, $this->accounts[$line[0]], $line[1], $line[2],
                ($line[3] ?? false) ? 1 : 0, $index + 1,
            ]);
        }

        return $entryId;
    }
}
