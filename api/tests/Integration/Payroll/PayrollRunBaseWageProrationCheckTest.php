<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Service\Payroll\Run\PayrollRunBaseWageProration;
use MyInvoice\Service\Payroll\Run\PayrollRunReadinessService;
use MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBuilder;
use MyInvoice\Tests\Support\PayrollFullFlowTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Základní mzda zadaná dřív, než se schválila nepřítomnost.
 *
 * Vstup zůstal v plné výši a náhrada se přičetla, takže se tytéž hodiny
 * zaplatily dvakrát a běh to nezmínil.
 *
 * Červen 2026 má 22 pracovních dnů bez svátku, fond 176 h. Dva dny volna
 * (16 h) z 44 000 Kč dávají 44 000 x 160 / 176 = 40 000 Kč. Nástup 15. 6.
 * nechává 12 z 22 dnů, tedy 24 000 Kč.
 */
#[Group('integration')]
#[Group('payroll-full-flow')]
final class PayrollRunBaseWageProrationCheckTest extends TestCase
{
    use PayrollFullFlowTrait;

    private const PERIOD_START = '2026-06-01';
    private const PAYDAY = '2026-07-15';
    private const AGREED = 4_400_000;
    private const REDUCED = 4_000_000;

    protected function setUp(): void
    {
        $this->bootPayrollFullFlow();
    }

    protected function tearDown(): void
    {
        $this->tearDownPayrollFullFlow();
    }

    public function testBaseWageThatIgnoresAbsenceNeedsDecision(): void
    {
        $officeId = $this->createOffice('BWP', 'Syntetická účtárna', '1100001237');
        $componentId = $this->createComponent('MZDA_MESICNI_BWP', 'base_wage', 'regular');
        $people = [];
        foreach (['full', 'reduced', 'present', 'cancelled', 'joined', 'raised', 'lower', 'recurring'] as $index => $key) {
            $people[$key] = $this->createEmployment(
                $officeId, "Syntetická Osoba {$key}", $index + 1, 'hpp', 'employment', 40, 10_000, true, self::PERIOD_START,
            );
            $employmentId = $people[$key]['employment_id'];
            $this->db->pdo()->prepare(
                'UPDATE payroll_employment_terms SET monthly_gross_minor = ? WHERE supplier_id = ? AND employment_id = ?'
            )->execute([self::AGREED, $this->supplierId, $employmentId]);
            $this->ensureRegularCalendar($employmentId);
        }
        foreach (['full', 'reduced', 'raised', 'lower', 'recurring'] as $key) {
            $this->publishShifts($people[$key]['employment_id'], ['2026-06-16', '2026-06-17']);
            $this->absence($people[$key]['employment_id'], 'approved');
        }
        $this->absence($people['cancelled']['employment_id'], 'cancelled');
        $this->db->pdo()->prepare(
            'UPDATE payroll_employments SET start_date = "2026-06-15", actual_start_date = "2026-06-15" WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $people['joined']['employment_id']]);

        foreach ([
            'full' => self::AGREED,
            'reduced' => self::REDUCED,
            'present' => self::AGREED,
            'cancelled' => self::REDUCED,
            'joined' => self::AGREED,
            'raised' => 5_000_000,
            'lower' => 3_500_000,
            'recurring' => self::AGREED,
        ] as $key => $amount) {
            $this->createApprovedInput($people[$key], $componentId, $amount, "quick-monthly:BWP-{$key}");
        }
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_recurring_components
                (supplier_id, employment_id, component_id, calculation_kind, amount_minor,
                 valid_from, allocation_rule, is_active)
             VALUES (?, ?, ?, "fixed_amount", ?, "2026-01-01", "full_month", 1)'
        )->execute([$this->supplierId, $people['recurring']['employment_id'], $componentId, self::AGREED]);
        $recurringId = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET source_kind = "recurring", external_id = "recurring", recurring_component_id = ?,
                    source_snapshot_json = "{}", source_snapshot_hash = ?
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute([$recurringId, hash('sha256', '{}', true), $this->supplierId, $people['recurring']['employment_id']]);

        $found = [];
        foreach ($this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, self::PERIOD_START, self::PAYDAY)->validations as $validation) {
            if ($validation->code === PayrollRunBaseWageProration::CODE) {
                $found[(int) $validation->entityId] = $validation;
            }
        }
        $expected = array_map(
            static fn (string $key): int => $people[$key]['employment_id'],
            ['full', 'cancelled', 'joined', 'recurring'],
        );
        sort($expected);
        $actual = array_keys($found);
        sort($actual);
        self::assertSame($expected, $actual);
        foreach ($found as $validation) {
            self::assertSame('warning', $validation->severity);
            self::assertTrue($validation->requiresOverride);
        }

        $full = $found[$people['full']['employment_id']];
        self::assertStringContainsString('základní mzda 44 000 Kč není zkrácená', $full->message);
        self::assertStringContainsString('16 h', $full->message);
        self::assertStringContainsString('vychází 40 000 Kč', $full->message);
        self::assertSame(
            '/payroll/quick-inputs?period=2026-06&employment=' . $people['full']['employment_id'],
            $full->remediationPath,
        );
        self::assertStringContainsString('vychází 24 000 Kč', $found[$people['joined']['employment_id']]->message);
        $cancelled = $found[$people['cancelled']['employment_id']]->message;
        self::assertStringContainsString('zkrácená víc', $cancelled);
        self::assertStringContainsString('vychází 44 000 Kč', $cancelled);
        self::assertStringStartsWith(
            '/payroll/components?tab=inputs&period=2026-06',
            (string) $found[$people['recurring']['employment_id']]->remediationPath,
        );

        $finding = array_column(
            $this->container->get(PayrollRunReadinessService::class)
                ->inspect($this->supplierId, self::PERIOD_START, self::PAYDAY)['findings'],
            null,
            'code',
        )[PayrollRunBaseWageProration::CODE] ?? null;
        self::assertNotNull($finding);
        self::assertSame('approval', $finding['impact']);
    }

    private function absence(int $employmentId, string $status): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_absences
                (supplier_id, employment_id, absence_type, date_from, date_to,
                 timezone_name, compensation_policy, support_status, status, requested_by)
             VALUES (?, ?, "unpaid_leave", "2026-06-16", "2026-06-17", "Europe/Prague", "none", "supported", ?, ?)'
        )->execute([$this->supplierId, $employmentId, $status, $this->createActor('absence')]);
    }
}
