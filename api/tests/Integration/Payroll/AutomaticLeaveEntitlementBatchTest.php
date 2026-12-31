<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Service\Payroll\Absence\AutomaticLeaveEntitlementService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Hromadný výpočet nároku: nesplněné podmínky § 213 ZP a přepočet během roku. */
#[Group('integration')]
final class AutomaticLeaveEntitlementBatchTest extends TestCase
{
    use IsolatedSupplierTrait;

    private Connection $db;
    private AutomaticLeaveEntitlementService $service;
    private PayrollLeaveRepository $leave;
    private int $supplierId;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->db = $container->get(Connection::class);
        $this->service = $container->get(AutomaticLeaveEntitlementService::class);
        $this->leave = $container->get(PayrollLeaveRepository::class);
        $pdo = $this->db->pdo();
        $source = (int) ($pdo->query('SELECT MIN(id) FROM supplier')?->fetchColumn() ?: 0);
        if ($source === 0) {
            self::markTestSkipped('Chybí výchozí firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $source);
        $pdo->prepare(
            "INSERT INTO payroll_employer_policies
                (supplier_id, valid_from, payday_day, payday_business_day_rule, balance_rounding_mode,
                 home_office_policy, travel_expense_policy, leave_entitlement_weeks, delivery_channel, source_kind)
             VALUES (?, '2026-01-01', 15, 'previous_business_day', 'exact_minor_units', 'not_used', 'not_used', 4, 'disabled', 'manual')"
        )->execute([$this->supplierId]);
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

    public function testUnmetConditionsAreNamedAndEntitlementIsRecalculatedAsTheYearProceeds(): void
    {
        $full = $this->employment('A');
        $short = $this->employment('B');
        // 25 osmihodinových směn = pět týdenních dob, tři směny minimum nesplní.
        $this->shifts($full, '2026-02-02', 5, 5);
        $this->shifts($short, '2026-02-02', 1, 3);

        $items = $this->items('2026-03-31');
        self::assertTrue($items[$full]['ready'], implode(',', $items[$full]['blockers']));
        // 40 h × 4 týdny × 5/52 = 15,4 h, na celou hodinu nahoru (§ 216 odst. 5 ZP).
        self::assertSame(16 * 60, $items[$full]['entitlement_minutes']);
        self::assertFalse($items[$short]['ready']);
        self::assertSame(['leave_conditions_not_met'], $items[$short]['blockers']);
        self::assertSame(
            ['worked_minutes' => 1_440, 'required_minutes' => 9_600],
            array_intersect_key($items[$short]['conditions'], ['worked_minutes' => 1, 'required_minutes' => 1]),
        );

        // Kdo podmínky nesplnil, ostatní nezastaví.
        $result = $this->calculate($items, [$full, $short], '2026-03-31');
        self::assertCount(1, $result['entitlements']);
        self::assertSame([$short], array_column($result['skipped'], 'employment_id'));
        self::assertSame(960, $this->leave->balance($this->supplierId, $full, 2026));

        $unchanged = $this->items('2026-03-31')[$full];
        self::assertSame(['entitlement_already_exists'], $unchanged['blockers']);
        self::assertSame(['minutes' => 960, 'mode' => 'automatic', 'through' => '2026-03-31'], $unchanged['existing']);

        $this->shifts($full, '2026-04-06', 5, 5);
        $later = $this->items('2026-05-31');
        self::assertTrue($later[$full]['ready'], implode(',', $later[$full]['blockers']));
        self::assertSame(960, $later[$full]['existing']['minutes']);
        // 40 h × 4 týdny × 10/52 = 30,8 h.
        self::assertSame(31 * 60, $later[$full]['entitlement_minutes']);
        $this->calculate($later, [$full], '2026-05-31');
        self::assertSame(31 * 60, $this->leave->balance($this->supplierId, $full, 2026));
    }

    public function testManualEntitlementIsNotReplacedAndAssessedAbsenceIsRemembered(): void
    {
        $id = $this->employment('A');
        $this->shifts($id, '2026-02-02', 5, 5);
        $this->db->pdo()->prepare(
            "INSERT INTO payroll_absences (supplier_id, employment_id, absence_type, date_from, date_to, status, row_version)
             VALUES (?, ?, 'ocr', '2026-02-07', '2026-02-08', 'approved', 1)"
        )->execute([$this->supplierId, $id]);

        $items = $this->items('2026-03-31');
        self::assertSame(['absence_legal_assessment_required'], $items[$id]['blockers']);
        $this->calculate($items, [$id], '2026-03-31', ['ocr' => 'exclude']);
        self::assertSame(['entitlement_already_exists'], $this->items('2026-03-31')[$id]['blockers']);

        $this->leave->recordEntitlement(
            $this->supplierId, $id, 2026, 'employment', 4, 365, 12_000, 'Ruční posouzení',
            new \MyInvoice\Service\Payroll\Absence\LeaveEntitlementResult(2_400, 5, 6_000, 'manual_review', []),
            null,
        );
        $this->shifts($id, '2026-04-06', 5, 5);
        self::assertContains('entitlement_already_exists', $this->items('2026-05-31')[$id]['blockers']);
    }

    /** @return array<int,array<string,mixed>> */
    private function items(string $through): array
    {
        return array_column($this->service->page($this->supplierId, 2026, $through)['items'], null, 'employment_id');
    }

    /**
     * @param array<int,array<string,mixed>> $items
     * @param list<int> $ids
     * @param array<string,string> $decisions
     * @return array{entitlements:list<array<string,mixed>>,skipped:list<array<string,mixed>>}
     */
    private function calculate(array $items, array $ids, string $through, array $decisions = []): array
    {
        return $this->service->calculateBatch($this->supplierId, 2026, $through, array_map(
            static fn (int $id): array => ['employment_id' => $id, 'input_version' => $items[$id]['input_version']],
            $ids,
        ), null, $decisions);
    }

    private function employment(string $code): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO payroll_employees (supplier_id, full_name, taxpayer_type, is_active) VALUES (?, ?, "employee", 1)')
            ->execute([$this->supplierId, 'Syntetická osoba ' . $code]);
        $pdo->prepare(
            'INSERT INTO payroll_employments (supplier_id, employee_id, code, relation_type, status, start_date)
             VALUES (?, ?, ?, "employment", "active", "2026-02-01")'
        )->execute([$this->supplierId, (int) $pdo->lastInsertId(), $code]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employment_terms (supplier_id, employment_id, effective_from, planned_start_on, weekly_hours)
             VALUES (?, ?, "2026-02-01", "2026-02-01", 40)'
        )->execute([$this->supplierId, $id]);
        for ($month = 2; $month <= 5; $month++) {
            $pdo->prepare(
                'INSERT INTO payroll_time_months (supplier_id, employment_id, period_start, status, approved_at) VALUES (?, ?, ?, "approved", NOW())'
            )->execute([$this->supplierId, $id, sprintf('2026-%02d-01', $month)]);
        }

        return $id;
    }

    /** Osmihodinové směny v pracovní dny. */
    private function shifts(int $employmentId, string $monday, int $weeks, int $days): void
    {
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_time_entries
                (supplier_id, employment_id, series_key, category, starts_at_utc, ends_at_utc, timezone_name, source_hash, status, approved_at)
             VALUES (?, ?, ?, "regular", ?, ?, "Europe/Prague", UNHEX(SHA2(UUID(), 256)), "approved", NOW())'
        );
        for ($week = 0; $week < $weeks; $week++) {
            for ($day = 0; $day < $days; $day++) {
                $date = (new \DateTimeImmutable($monday))->modify('+' . ($week * 7 + $day) . ' days')->format('Y-m-d');
                $insert->execute([$this->supplierId, $employmentId, bin2hex(random_bytes(16)), "{$date} 07:00:00", "{$date} 15:00:00"]);
            }
        }
    }
}
