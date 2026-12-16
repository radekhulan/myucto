<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Time\PayrollJmhzWorkMonthSummaryBuilder;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Práce zapsaná do dne celodenní schválené nepřítomnosti.
 *
 * Obrazovka docházky dny nepřítomnosti při hromadném vyplnění přeskakuje,
 * server ale práci do dne DPN nebo rodičovské pustil a měsíc šel schválit.
 * Souhrn JMHZ pak vykázal za tytéž dny odpracované i neodpracované hodiny.
 * Září 2026, rozvrh pondělí až pátek po osmi hodinách.
 */
#[Group('integration')]
final class PayrollJmhzWorkOnAbsenceDayTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private PayrollJmhzWorkMonthSummaryBuilder $builder;
    private int $supplierId;
    private int $userId;
    private int $employmentId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje — test vyžaduje DB.');
        }
        try {
            $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
            $this->db = $container->get(Connection::class);
            $this->builder = $container->get(PayrollJmhzWorkMonthSummaryBuilder::class);
        } catch (\Throwable $e) {
            self::markTestSkipped('DI/DB nedostupné: ' . $e->getMessage());
        }
        foreach (['payroll_employments', 'payroll_absences', 'payroll_work_calendars'] as $table) {
            if (!$this->db->hasTable($table)) {
                self::markTestSkipped("Chybí integrační tabulka {$table}.");
            }
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($sourceSupplierId === 0 || $this->userId === 0) {
            self::markTestSkipped('Chybí výchozí firma nebo uživatel.');
        }

        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$this->supplierId]);
        $this->employmentId = $this->createEmployment();
        $this->createWorkCalendar();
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

    /** @return iterable<string,array{string}> */
    public static function fullDayAbsences(): iterable
    {
        yield 'DPN' => ['dpn'];
        yield 'rodičovská' => ['parental'];
        yield 'dovolená' => ['vacation'];
    }

    #[DataProvider('fullDayAbsences')]
    public function testWorkOnFullDayAbsenceBlocksApproval(string $absenceType): void
    {
        $this->absence($absenceType, '2026-09-01', '2026-09-30');
        $this->entry('2026-09-02');
        $this->entry('2026-09-03');

        $preview = $this->builder->preview($this->supplierId, $this->employmentId, '2026-09-01');

        $codes = array_column($preview['issues'], 'code');
        self::assertContains('work_on_absence_day', $codes);
        $issue = $preview['issues'][array_search('work_on_absence_day', $codes, true)];
        self::assertStringContainsString('2. 9., 3. 9.', $issue['message']);
    }

    public function testWorkOutsideAbsenceAndOnPartialFirstDayIsFine(): void
    {
        $this->absence('dpn', '2026-09-10', '2026-09-30', 240);
        // První den neschopnosti s částečnou směnou a práce před neschopností.
        $this->entry('2026-09-10', '10:00:00');
        $this->entry('2026-09-09');

        $preview = $this->builder->preview($this->supplierId, $this->employmentId, '2026-09-01');

        self::assertNotContains('work_on_absence_day', array_column($preview['issues'], 'code'));
    }

    public function testExcessMinutesOnPartialAbsenceDayBlockApproval(): void
    {
        $this->absence('vacation', '2026-09-10', '2026-09-10', 240);
        $this->absence('unpaid_leave', '2026-09-10', '2026-09-10', 120);
        $this->entry('2026-09-10', '10:00:00');

        $preview = $this->builder->preview($this->supplierId, $this->employmentId, '2026-09-01');
        self::assertContains('work_on_absence_day', array_column($preview['issues'], 'code'));
    }

    public function testRequestedAbsenceIsReportedOnlyAsNotFinal(): void
    {
        $this->absence('dpn', '2026-09-01', '2026-09-30', null, 'requested');
        $this->entry('2026-09-02');

        $preview = $this->builder->preview($this->supplierId, $this->employmentId, '2026-09-01');

        $codes = array_column($preview['issues'], 'code');
        self::assertNotContains('work_on_absence_day', $codes);
        self::assertContains('absence_not_final', $codes);
    }

    private function entry(string $day, string $end = '14:00:00'): void
    {
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_time_entries
                (supplier_id, employment_id, series_key, category, starts_at_utc, ends_at_utc,
                 timezone_name, source_kind, source_hash, status)
             VALUES (?, ?, ?, 'regular', ?, ?, 'Europe/Prague', 'manual', ?, 'draft')",
        )->execute([
            $this->supplierId,
            $this->employmentId,
            bin2hex(random_bytes(16)),
            $day . ' 06:00:00',
            $day . ' ' . $end,
            random_bytes(32),
        ]);
    }

    private function absence(
        string $type,
        string $from,
        string $to,
        ?int $partialFirstMinutes = null,
        string $status = 'approved',
    ): void {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_absences
                (supplier_id, employment_id, absence_type, date_from, date_to,
                 timezone_name, partial_first_minutes, compensation_policy, support_status, status, requested_by)
             VALUES (?, ?, ?, ?, ?, "Europe/Prague", ?, "none", "supported", ?, ?)'
        )->execute([$this->supplierId, $this->employmentId, $type, $from, $to, $partialFirstMinutes, $status, $this->userId]);
    }

    private function createWorkCalendar(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_work_calendars
                (supplier_id, employment_id, name, timezone_name, schedule_type,
                 week_pattern, weekly_minutes, valid_from, created_by)
             VALUES (?, ?, "Test", "Europe/Prague", "regular",
                     ?, 2400, "2026-01-01", ?)'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            '{"1":480,"2":480,"3":480,"4":480,"5":480,"6":0,"7":0}',
            $this->userId,
        ]);
    }

    private function createEmployment(): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, employment_type,
                 tax_declaration_signed, tax_credit_taxpayer, child_count,
                 monthly_gross, auto_post, is_active)
             VALUES (?, "Syntetická osoba PRACENEPR", "employee", "hpp", 1, 1, 0, 40000, 0, 1)'
        )->execute([$this->supplierId]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, code, relation_type, status,
                 start_date, actual_start_date, monthly_gross_minor,
                 is_legacy_projection)
             VALUES (?, ?, "PRACENEPR-1", "employment", "active",
                     "2026-01-01", "2026-01-01", 4000000, 0)'
        )->execute([$this->supplierId, $employeeId]);

        return (int) $pdo->lastInsertId();
    }
}
