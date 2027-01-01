<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\JmhzEmployerAnnualEvidenceConflictException;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzEmployerAnnualEvidenceService;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class JmhzEmployerAnnualEvidenceServiceTest extends TestCase
{
    use IsolatedSupplierTrait;

    public function testYearWithoutCompletePayrollRulesetsIsRejected(): void
    {
        $service = \MyInvoice\Tests\Support\PayrollTestContainer::build()
            ->get(JmhzEmployerAnnualEvidenceService::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('není podporovaný účinnými mzdovými rulesety');
        $service->view(1, 2099);
    }

    /** § 15 vyhlášky č. 518/2004 Sb.: jen pracovní poměr, podle úvazku a bez neplaceného volna. */
    public function testSuggestedHeadcountCountsOnlyEmploymentContracts(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $db = $container->get(Connection::class);
        $service = $container->get(JmhzEmployerAnnualEvidenceService::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(JmhzEmployerAnnualEvidenceService::class, $service);
        $pdo = $db->pdo();
        $pdo->beginTransaction();
        try {
            $supplierId = $this->createIsolatedSupplier($pdo, (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn());
            $hire = static function (string $relation, string $start, ?string $end = null, string $hours = '40.00') use ($pdo, $supplierId): int {
                static $sequence = 0;
                $sequence++;
                $pdo->prepare("INSERT INTO payroll_employees (supplier_id, full_name) VALUES (?, ?)")
                    ->execute([$supplierId, 'Syntetická osoba ' . $sequence]);
                $employeeId = (int) $pdo->lastInsertId();
                $pdo->prepare("INSERT INTO payroll_employments (supplier_id, employee_id, code, relation_type, status, start_date, actual_start_date, end_date)
                    VALUES (?, ?, ?, ?, 'active', ?, ?, ?)")->execute([$supplierId, $employeeId, 'SYN-' . $sequence, $relation, $start, $start, $end]);
                $id = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO payroll_employment_terms (supplier_id, employment_id, effective_from, planned_start_on, weekly_hours) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$supplierId, $id, $start, $start, $hours]);

                return $id;
            };
            $suggestion = static fn (): array => $service->view($supplierId, 2026)['suggestion'];

            $hire('partner_dependent', '2025-01-01');
            self::assertSame([0, 0, 1, false], array_values(array_slice($suggestion(), 0, 4)), 'Jednatel se nepočítá.');

            $hire('dpp', '2026-01-01');
            $hire('employment', '2025-01-01');
            $hire('employment', '2026-01-01', null, '20.00');
            self::assertSame([150, 2, 2], array_values(array_slice($suggestion(), 0, 3)));

            // Druhé pololetí 2026: 126 z 250 pracovních dnů bez svátků.
            $hire('employment', '2026-07-01');
            self::assertSame(150 + (int) round(126 / 250 * 100), $suggestion()['average_headcount_hundredths']);

            $service->save($supplierId, 2026, ['expected_revision_id' => null, 'collective_agreement_types' => ['0'], 'ownership_form' => '2',
                'average_headcount' => '1.50', 'average_disabled_headcount' => '0', 'ozp_reporting_office_id' => null, 'evidence_reference' => null], null);
            self::assertSame(['report_year' => 2026, 'ownership_form' => '2', 'collective_agreement_types' => ['0']],
                $service->view($supplierId, 2027)['suggestion']['previous_year']);
        } finally {
            $pdo->rollBack();
        }
    }

    public function testRevisionsArePinnedIdempotentAndTenantScoped(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $db = $container->get(Connection::class);
        $service = $container->get(JmhzEmployerAnnualEvidenceService::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(JmhzEmployerAnnualEvidenceService::class, $service);

        $pdo = $db->pdo();
        $sourceSupplierId = (int) $pdo->query(
            'SELECT id FROM supplier ORDER BY id LIMIT 1',
        )->fetchColumn();
        self::assertGreaterThan(0, $sourceSupplierId);
        $pdo->beginTransaction();
        try {
            $supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
            $pdo->prepare(
                'INSERT INTO payroll_offices
                    (supplier_id, code, name, is_active, row_version)
                 VALUES (?, "SYN", "Syntetická účtárna", 1, 1)',
            )->execute([$supplierId]);
            $officeId = (int) $pdo->lastInsertId();
            $input = [
                'expected_revision_id' => null,
                'collective_agreement_types' => ['1', '3'],
                'ownership_form' => '2',
                'average_headcount' => '25.50',
                'average_disabled_headcount' => '1.25',
                'ozp_reporting_office_id' => $officeId,
                'evidence_reference' => 'synthetic-approved-source',
            ];

            $first = $service->save($supplierId, 2026, $input, null);
            self::assertSame(1, $first['revision_no']);
            self::assertSame(2_550, $first['average_headcount_hundredths']);
            self::assertSame(125, $first['average_disabled_headcount_hundredths']);
            self::assertSame(490, $first['disabled_share_hundredths']);
            self::assertSame(
                JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
                $first['spec_manifest_sha256'],
            );

            $replay = $service->save($supplierId, 2026, $input, null);
            self::assertSame($first['id'], $replay['id']);

            $changed = $service->save($supplierId, 2026, [
                ...$input,
                'expected_revision_id' => $first['id'],
                'average_headcount' => '26.00',
            ], null);
            self::assertSame(2, $changed['revision_no']);
            self::assertSame($first['id'], $changed['previous_revision_id']);

            self::assertNull($service->snapshotForPreparation($supplierId, '2026-11-01'));
            self::assertSame(
                $changed['id'],
                $service->snapshotForPreparation($supplierId, '2026-12-01')['id'] ?? null,
            );

            $this->expectException(JmhzEmployerAnnualEvidenceConflictException::class);
            $service->save($supplierId, 2026, [
                ...$input,
                'expected_revision_id' => $first['id'],
                'average_headcount' => '27.00',
            ], null);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }
}
