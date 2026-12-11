<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Import\Takeover\TakeoverTabularImportService;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationReferenceTotals;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationReferenceTotalsWriter;
use MyInvoice\Service\Payroll\Migration\PayrollMigrationTakeoverFacts;
use MyInvoice\Service\Payroll\PayrollPersonCreateService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Převzaté mzdy ze sestavy Money S3 „Vyúčtování mezd".
 *
 * Money vede mzdy osob v šifrované databázi, převod ze zálohy proto bere jen
 * firemní úhrny. Sestava „Vyúčtování mezd" nese úhrny po zaměstnancích; tytéž
 * endpointy převzatých mezd ji poznají podle obsahu a zapíší pod zdrojem
 * `money_s3`. Syntetická fixture: Výroba (dva zaměstnanci), Správa (jeden).
 */
#[Group('integration')]
final class PayrollTakeoverMoneyStatementImportTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const FIXTURE = __DIR__ . '/../../Fixtures/MoneyS3/payroll-statement/vyuctovani-mezd-03-2026';
    private const XML_NAME = 'vyuctovani-mezd-03-2026.xml';
    private const CSV_NAME = 'vyuctovani-mezd-03-2026.csv';

    private Connection $db;
    private TakeoverTabularImportService $imports;
    private PayrollPersonCreateService $people;
    private PayrollMigrationReferenceTotalsWriter $writer;
    private int $supplierId = 0;
    /** @var array<string,array{employee_id:int,employment_id:int}> */
    private array $persons = [];

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build()
            ?? throw new \RuntimeException('DI kontejner není dostupný.');
        $this->db = $container->get(Connection::class);
        $this->imports = $container->get(TakeoverTabularImportService::class);
        $this->people = $container->get(PayrollPersonCreateService::class);
        $this->writer = $container->get(PayrollMigrationReferenceTotalsWriter::class);
        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        if ($source === 0) {
            self::markTestSkipped('Chybí výchozí firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$this->supplierId]);
        $pdo->prepare(
            'INSERT INTO payroll_offices (supplier_id, code, name, social_security_variable_symbol, is_active)
             VALUES (?, "IMP", "Syntetická účtárna", "1234567890", 1)',
        )->execute([$this->supplierId]);
        $pdo->prepare('INSERT INTO payroll_employer_settings (supplier_id, default_office_id, social_security_office_code) VALUES (?, ?, "P")')
            ->execute([$this->supplierId, (int) $pdo->lastInsertId()]);
        $pdo->prepare(
            'INSERT INTO payroll_module_state (supplier_id, status, start_period)
             VALUES (?, "active", "2026-08-01")
             ON DUPLICATE KEY UPDATE status = VALUES(status), start_period = VALUES(start_period)'
        )->execute([$this->supplierId]);

        $this->persons['jana'] = $this->person('Jana', 'Vzorová', '1991-06-14', '9156140004', '2020-02-01');
        $this->persons['petr'] = $this->person('Petr', 'Pokusný', '1985-03-15', '8503150007', '2026-03-16');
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

    /**
     * Náhled pozná sestavu podle obsahu (zvolený zdroj „jiný systém"), vezme
     * období z názvu souboru, spáruje osoby podle rodného čísla a osobu, která
     * ve firmě není, ohlásí — a zápis s ní neprojde.
     */
    public function testPreviewRecognizesStatementAndReportsUnknownPerson(): void
    {
        $preview = $this->imports->preview($this->supplierId, 'other', 'xml', self::XML_NAME, self::content('xml'));

        self::assertSame('money_s3', $preview['source']);
        self::assertSame('xml', $preview['format']);
        self::assertSame('2026-03', $preview['period']);
        self::assertSame(3, $preview['row_count']);
        self::assertCount(1, $preview['errors']);
        self::assertSame('person_unmatched', $preview['errors'][0]['error_code']);
        self::assertStringContainsString('Karel Nenalezený', $preview['errors'][0]['error_message']);
        self::assertStringContainsString('00103', $preview['errors'][0]['error_message']);
        self::assertSame([['period' => '2026-03', 'row_count' => 2, 'gross_minor' => 5_500_000]], $preview['periods']);
        self::assertCount(2, $preview['people']);

        try {
            $this->imports->apply($this->supplierId, 'other', 'xml', self::XML_NAME, self::content('xml'));
            self::fail('Sestava s nespárovanou osobou se nesmí zapsat.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nezapisuje', $e->getMessage());
        }
        self::assertSame(0, $this->storedCount('money_s3'));
    }

    /**
     * Měsíc vztahu převzatý z jiného zdroje (hlášení JMHZ) se nezdvojí:
     * náhled ho ukáže jako přeskočený s důvodem a zápis ho vynechá. Ostatní
     * vztahy se zapíší pod `money_s3` s částkami podle kódů polí sestavy.
     */
    public function testApplyWritesMoneyRowsAndSkipsMonthTakenFromOtherSource(): void
    {
        $karel = $this->person('Karel', 'Nenalezený', '1980-02-02', '8002020004', '2018-09-01');
        $this->writer->store($this->supplierId, 'jmhz', [new PayrollMigrationReferenceTotals(
            '2026-03', 'employee:' . $karel['employee_id'], 'employment:' . $karel['employment_id'],
            $karel['employee_id'], $karel['employment_id'], 3_000_000, 2_459_000, 3_000_000, 0,
            213_000, 135_000, 744_000, 270_000, 193_000, 0, 0,
            new PayrollMigrationTakeoverFacts(relationshipStartDate: '2018-09-01', relationType: 'employment',
                activityCode: '1', insuranceDays: 31, excludedDays: 2),
        )], 'jmhz-import');

        $preview = $this->imports->preview($this->supplierId, 'money_s3', 'csv', self::CSV_NAME, self::content('csv'));

        self::assertSame([], $preview['errors']);
        self::assertSame('csv', $preview['format']);
        self::assertCount(1, $preview['skipped']);
        self::assertSame('2026-03', $preview['skipped'][0]['period']);
        self::assertStringContainsString('„jmhz“', $preview['skipped'][0]['reason']);
        self::assertSame([['period' => '2026-03', 'row_count' => 2, 'gross_minor' => 5_500_000]], $preview['periods']);

        $result = $this->imports->apply($this->supplierId, 'money_s3', 'csv', self::CSV_NAME, self::content('csv'));

        self::assertSame('money_s3', $result['source']);
        self::assertSame(2, $result['written']);
        self::assertSame(['2026-03'], $result['periods']);
        self::assertCount(1, $result['skipped']);
        self::assertSame(2, $this->storedCount('money_s3'));
        self::assertSame(1, $this->storedCount('jmhz'), 'Převzetí z hlášení zůstane, jak bylo.');
        self::assertNull($this->stored('money_s3', $karel['employment_id']));

        $jana = $this->stored('money_s3', $this->persons['jana']['employment_id']);
        self::assertNotNull($jana);
        self::assertSame($this->persons['jana']['employee_id'], (int) $jana['employee_id']);
        self::assertEquals([
            'gross_minor' => 4_000_000,
            'net_minor' => 3_193_000,
            'social_base_minor' => 4_000_000,
            'health_base_minor' => 4_000_000,
            'employee_social_minor' => 284_000,
            'employee_health_minor' => 180_000,
            'employer_social_minor' => 992_000,
            'employer_health_minor' => 360_000,
            'advance_tax_minor' => 343_000,
            'withholding_tax_minor' => 0,
            'tax_bonus_minor' => 0,
            'deductions_minor' => 100_000,
            'net_payable_minor' => 3_093_000,
            'insurance_days' => 31,
            'excluded_days' => 0,
            'worked_days_hundredths' => 2_200,
            'worked_minutes' => 176 * 60,
            'pension_participation' => 1,
        ], array_map(intval(...), array_intersect_key($jana, array_flip([
            'gross_minor', 'net_minor', 'social_base_minor', 'health_base_minor', 'employee_social_minor',
            'employee_health_minor', 'employer_social_minor', 'employer_health_minor', 'advance_tax_minor',
            'withholding_tax_minor', 'tax_bonus_minor', 'deductions_minor', 'net_payable_minor',
            'insurance_days', 'excluded_days', 'worked_days_hundredths', 'worked_minutes', 'pension_participation',
        ]))));
        self::assertSame('1', $jana['activity_code']);
        self::assertSame('2020-02-01', $jana['relationship_start_date']);
        self::assertSame('employment', $jana['relation_type']);
        self::assertNull($jana['payout_date']);

        // Nástup v polovině měsíce: dny pojištění jsou trvání vztahu podle evidence.
        $petr = $this->stored('money_s3', $this->persons['petr']['employment_id']);
        self::assertNotNull($petr);
        self::assertSame(16, (int) $petr['insurance_days']);
        self::assertSame(1_500_000, (int) $petr['gross_minor']);

        // XML téže sestavy zapíše tytéž řádky; opakovaný import nic nezdvojí.
        $this->imports->apply($this->supplierId, 'other', 'xml', self::XML_NAME, self::content('xml'));
        self::assertSame(2, $this->storedCount('money_s3'));
    }

    /** Měsíc, který už počítá MyÚčto, se ze sestavy nepřevezme (stejně jako u hlášení JMHZ). */
    public function testMonthComputedByMyUctoIsSkipped(): void
    {
        $preview = $this->imports->preview(
            $this->supplierId, 'money_s3', 'xml', self::XML_NAME, self::content('xml'), '2026-08',
        );

        self::assertSame('2026-08', $preview['period']);
        self::assertSame([], $preview['periods']);
        self::assertNotEmpty($preview['skipped']);
        self::assertStringContainsString('počítá MyÚčto', $preview['skipped'][0]['reason']);
    }

    /** Sestava pod jiným pojmenovaným zdrojem by se tvářila jako převod z jiného programu. */
    public function testStatementCannotBeImportedUnderForeignSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Money S3');
        $this->imports->preview($this->supplierId, 'pamica', 'xml', self::XML_NAME, self::content('xml'));
    }

    /** @return array{employee_id:int,employment_id:int} */
    private function person(string $first, string $last, string $birthDate, string $birthNumber, string $start): array
    {
        $person = $this->people->create($this->supplierId, [
            'full_name' => "{$first} {$last}", 'first_name' => $first, 'last_name' => $last, 'birth_date' => $birthDate,
            'birth_number' => $birthNumber, 'relation_type' => 'employment', 'planned_start_on' => $start,
        ], null, null, null);
        $employeeId = (int) $person['id'];
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'UPDATE payroll_employments SET status = "active", start_date = ?, actual_start_date = ?
              WHERE supplier_id = ? AND employee_id = ?'
        )->execute([$start, $start, $this->supplierId, $employeeId]);
        $statement = $pdo->prepare('SELECT id FROM payroll_employments WHERE supplier_id = ? AND employee_id = ?');
        $statement->execute([$this->supplierId, $employeeId]);

        return ['employee_id' => $employeeId, 'employment_id' => (int) $statement->fetchColumn()];
    }

    private function storedCount(string $source): int
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT COUNT(*) FROM payroll_migration_reference_totals WHERE supplier_id = ? AND source = ?'
        );
        $statement->execute([$this->supplierId, $source]);

        return (int) $statement->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    private function stored(string $source, int $employmentId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT * FROM payroll_migration_reference_totals
              WHERE supplier_id = ? AND source = ? AND employment_id = ? AND period_start = "2026-03-01"'
        );
        $statement->execute([$this->supplierId, $source, $employmentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private static function content(string $extension): string
    {
        $content = file_get_contents(self::FIXTURE . '.' . $extension);
        self::assertIsString($content);

        return $content;
    }
}
