<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Payroll;

use MyInvoice\Action\Payroll\PayrollRunsAction;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository;
use MyInvoice\Repository\Payroll\PayrollEnforcementRepository;
use MyInvoice\Repository\Payroll\PayrollRunConflictException;
use MyInvoice\Repository\Payroll\PayrollRunIdempotencyException;
use MyInvoice\Repository\Payroll\PayrollRunRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Payroll\PayrollInvariantService;
use MyInvoice\Service\Payroll\PayrollPeriodOwnershipService;
use MyInvoice\Service\Payroll\Document\ApprovedRevisionPayslipBatchService;
use MyInvoice\Service\Payroll\Posting\PayrollApprovedRevisionPostingService;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Run\PayrollRunCalculationPipeline;
use MyInvoice\Service\Payroll\Run\PayrollRunCalculator;
use MyInvoice\Service\Payroll\Run\PayrollRunCommandService;
use MyInvoice\Service\Payroll\Run\PayrollRunGarnishmentProcessor;
use MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBuilder;
use MyInvoice\Service\Payroll\Run\PayrollRunValidation;
use MyInvoice\Service\Payroll\Run\PayrollRunWorkflow;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzControlSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzScenarioRequirementSourceCatalog;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecPackageCatalog;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\JmhzSpecPackageFixtureTrait;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class PayrollRunPersistenceTest extends TestCase
{
    use IsolatedSupplierTrait;
    use JmhzSpecPackageFixtureTrait;

    private Connection $db;
    private ContainerInterface $container;
    private PayrollRunsAction $action;
    private PayrollRunCommandService $service;
    private PayrollRunCommandService $productionService;
    private PayrollRunRepository $runs;
    private PayrollStatutoryAccumulatorRepository $statutoryAccumulators;
    private PayrollEmployerPolicyRepository $policies;
    private int $supplierId;
    private int $otherSupplierId;
    private int $employerPolicyId;
    private int $employeeId;
    private int $employmentId;
    private int $inputId;
    /** @var list<int> */
    private array $actors;

    protected function setUp(): void
    {
        $container = \MyInvoice\Tests\Support\PayrollTestContainer::build();
        $this->container = $container;
        $db = $container->get(Connection::class);
        $action = $container->get(PayrollRunsAction::class);
        $runs = $container->get(PayrollRunRepository::class);
        $productionService = $container->get(PayrollRunCommandService::class);
        $approvedPosting = $this->createStub(
            PayrollApprovedRevisionPostingService::class,
        );
        $approvedPosting->method('post')->willReturn([]);
        $service = new PayrollRunCommandService(
            $db,
            $runs,
            $container->get(PayrollRunSnapshotBuilder::class),
            new PayrollRunCalculationPipeline(
                $container->get(PayrollRunCalculator::class),
                $container->get(PayrollRunGarnishmentProcessor::class),
            ),
            $container->get(PayrollRunWorkflow::class),
            $container->get(PayrollPeriodOwnershipService::class),
            $approvedPosting,
        );
        $statutoryAccumulators = $container->get(
            PayrollStatutoryAccumulatorRepository::class,
        );
        $policies = $container->get(PayrollEmployerPolicyRepository::class);
        if (!$db instanceof Connection
            || !$action instanceof PayrollRunsAction
            || !$service instanceof PayrollRunCommandService
            || !$productionService instanceof PayrollRunCommandService
            || !$runs instanceof PayrollRunRepository
            || !$statutoryAccumulators instanceof PayrollStatutoryAccumulatorRepository
            || !$policies instanceof PayrollEmployerPolicyRepository
        ) {
            throw new \RuntimeException('Služby mzdového běhu nejsou dostupné.');
        }
        $this->db = $db;
        $this->action = $action;
        $this->service = $service;
        $this->productionService = $productionService;
        $this->runs = $runs;
        $this->statutoryAccumulators = $statutoryAccumulators;
        $this->policies = $policies;
        foreach ([
            'payroll_runs',
            'payroll_run_revisions',
            'payroll_run_commands',
            'payroll_run_events',
        ] as $table) {
            if (!$this->db->hasTable($table)) {
                $this->markTestSkipped('Migrace MZ-09 neproběhly.');
            }
        }

        $pdo = $this->db->pdo();
        $sourceSupplierId = (int) $pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        if ($sourceSupplierId <= 0) {
            $this->markTestSkipped('Chybí zdrojová firma.');
        }
        $pdo->beginTransaction();
        $this->supplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $this->otherSupplierId = $this->createIsolatedSupplier($pdo, $sourceSupplierId);
        $pdo->prepare(
            'UPDATE supplier SET payroll_enabled = 1 WHERE id IN (?, ?)'
        )->execute([$this->supplierId, $this->otherSupplierId]);
        $this->actors = [
            $this->createActor('calculator'),
            $this->createActor('reviewer'),
            $this->createActor('approver'),
        ];
        // Firma zrovna dokončila nastavení a jde počítat první mzdu. Do
        // `active` se modul překlopí sám (setup-check / první schválení),
        // takže ho sem ručně vkládat nemusíme — mzdové běhy jedou i v `setup`.
        foreach ([$this->supplierId, $this->otherSupplierId] as $supplierId) {
            $pdo->prepare(
                'INSERT INTO payroll_module_state
                    (supplier_id, status, start_period, activated_by, activated_at)
                 VALUES (?, "setup", "2026-01-01", ?, NOW())'
            )->execute([$supplierId, $this->actors[0]]);
        }
        $policy = $this->policies->create(
            $this->supplierId,
            $this->employerPolicyInput(),
            $this->actors[0],
        );
        $this->employerPolicyId = (int) $policy['id'];
        [$this->employeeId, $this->employmentId] = $this->employment();
        $pdo->prepare(
            'INSERT INTO payroll_enforcement_person_month_evidence
                (supplier_id, employee_id, period_start,
                 claim_register_evidence_complete,
                 dependants_evidence_complete, spouse_evidence_complete,
                 pension_evidence, updated_by)
             VALUES (?, ?, "2026-06-01", 1, 1, 1, "none", ?)'
        )->execute([
            $this->supplierId,
            $this->employeeId,
            $this->actors[0],
        ]);
        $this->inputId = $this->approvedInput(120_000, 'BASE', 'manual');
    }

    public function testMinimumTopUpMaterializesOnceAndKeepsSourceExclusion(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->inputId]);
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 13000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetická smlouva", weekly_hours = 40, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', 0, 'Doložených 160 hodin', false,
            [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'worked_duration_units' => 480000, 'overtime_duration_units' => 0, 'worked_days' => 20]], $this->actors[0]);
        // Neschválené hodiny se opravují v panelu hodin, ne v podmínkách vztahu.
        $unapproved = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        $timeBlockers = array_values(array_filter($unapproved->validations, static fn ($validation): bool => str_starts_with($validation->code, 'hourly_time_')));
        self::assertNotSame([], $timeBlockers, json_encode(array_map(static fn ($validation): string => $validation->code, $unapproved->validations)));
        self::assertSame("/payroll/quick-inputs?period=2026-06&employment={$this->employmentId}&hours=1", $timeBlockers[0]->remediationPath);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], null, $this->actors[0]);
        $source = (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $body = ['row_version' => 0, 'reason' => 'Výslovně bez dalších nároků', 'work_source_hash' => \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository::bindingHash($source),
            'premium_segments' => [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'night_duration_units' => 0, 'weekend_duration_units' => 0, 'holiday_work_duration_units' => 0, 'difficult_exposures' => [], 'holiday_work_days' => [], 'overtime_work_days' => []]],
            'nonworked_holidays' => [], 'holiday_time_off_grants' => [], 'overtime_time_off_allocations' => []];
        (new \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository($this->db))->save($this->supplierId, $this->employmentId, '2026-06-01', $body, $this->actors[0], static fn() => null);
        $pdo->prepare('INSERT INTO payroll_person_tax_declarations (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "signed", "2026-01-01", "synthetic:tax")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_tax_residences (supplier_id, employee_id, residence, country_code, effective_from, evidence_reference) VALUES (?, ?, "czech-resident", "CZ", "2026-01-01", "synthetic:residence")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_health_coverage_history (supplier_id, employee_id, jurisdiction, insurer_status, insurer_code, insurer_evidence_reference, effective_from) VALUES (?, ?, "czech_regime_verified", "verified", "111", "synthetic:health", "2026-01-01")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_jurisdictions (supplier_id, employee_id, jurisdiction, a1_status, effective_from) VALUES (?, ?, "czech_regime_verified", "not_applicable", "2026-01-01")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_discount_claims (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "not_claimed", "2026-01-01", NULL)')->execute([$this->supplierId, $this->employeeId]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $this->employeeId, 2026, 'social_insurance',
            ['assessment_base_minor_units' => 0], 'synthetic:social-opening', ['verified_zero' => true], 'hourly-social-opening', actorUserId: $this->actors[0]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $this->employeeId, 2026, 'income_tax',
            ['completed_months' => 0, 'advance_base_minor_units' => 0, 'withholding_base_minor_units' => 0,
                'advance_tax_minor_units' => 0, 'withholding_tax_minor_units' => 0, 'applied_non_refundable_credits_minor_units' => 0,
                'applied_child_credit_minor_units' => 0, 'tax_bonus_minor_units' => 0, 'bonus_qualifying_income_minor_units' => 0],
            'synthetic:tax-opening', ['verified_zero' => true], 'hourly-tax-opening', actorUserId: $this->actors[0]);
        $this->container->get(\MyInvoice\Repository\AccountingModeRepository::class)->record($this->supplierId, '2026-01-01', 'double_entry');
        $pdo->prepare('INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")')->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $pdo->prepare('UPDATE payroll_offices SET social_security_variable_symbol = "0012345678" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->employmentOfficeId()]);
        $pdo->prepare('INSERT INTO payroll_employer_settings (supplier_id, default_office_id, social_security_office_code) VALUES (?, ?, "P") ON DUPLICATE KEY UPDATE default_office_id = VALUES(default_office_id), social_security_office_code = VALUES(social_security_office_code)')->execute([$this->supplierId, $this->employmentOfficeId()]);
        $institutionAccounts = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInstitutionAccountRepository::class);
        foreach ([['social_security', 'P'], ['health_insurer', '111'], ['tax_office', 'advance_tax'], ['tax_office', 'withholding_tax']] as [$type, $code]) {
            $institutionAccounts->create($this->supplierId, ['institution_type' => $type, 'institution_code' => $code,
                'institution_name' => 'Syntetická instituce', 'bank_account' => '1000000005/0100', 'currency_code' => 'CZK',
                'variable_symbol' => $type === 'social_security' ? null : '0000001900', 'specific_symbol' => $type === 'tax_office' ? '1001' : null,
                'constant_symbol' => null, 'valid_from' => '2026-01-01', 'valid_to' => null, 'source_kind' => 'official_document',
                'source_reference' => 'synthetic:institution:' . $code, 'verified_on' => '2026-06-15'], $this->actors[0]);
        }
        $pdo->prepare('INSERT INTO payroll_person_accounts (supplier_id, employee_id, label, bank_account_ciphertext, bank_account_hash, bank_account_masked, allocation_basis_points, effective_from, is_active, row_version, verification_source, verified_on, verified_by) VALUES (?, ?, "Syntetický účet", "enc:v2:synthetic-account", UNHEX(?), "••••0005", 10000, "2026-01-01", 1, 1, "user_verified", "2026-05-01", ?)')
            ->execute([$this->supplierId, $this->employeeId, hash('sha256', 'synthetic-hourly-payout:' . $this->supplierId), $this->actors[0]]);
        $accountId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO payroll_payout_rules (supplier_id, employee_id, allocation_reference, destination_kind, destination_reference, allocation_kind, priority_no, is_active) VALUES (?, ?, "SYNTHETIC-HOURLY", "bank", ?, "remainder", 100, 1)')->execute([$this->supplierId, $this->employeeId, 'account:' . $accountId]);
        $previewRows = $this->container->get(PayrollRunSnapshotBuilder::class)->employmentRows($this->supplierId, '2026-06-01', '2026-06-30', null);
        $preview = (new \MyInvoice\Service\Payroll\PayrollHourlyWagePreview($this->db))->forMany($this->supplierId, '2026-06-01', $previewRows)[$this->employmentId];
        self::assertTrue($preview['complete'], json_encode($preview['blockers'], JSON_THROW_ON_ERROR));
        // Kontrola před zahájením: mzda vznikne až zamčením, vztah „bez vstupu" není.
        $beforeStart = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertNotContains('employment_without_inputs', array_map(static fn ($validation): string => $validation->code, $beforeStart->validations));
        // Nezmrazený hodinový výpočet vyřeší samo zamknutí vstupů; předběžná
        // kontrola ho proto nehlásí, snímek běhu ano.
        self::assertContains('hourly_claims_not_materialized', array_map(static fn ($validation): string => $validation->code, $beforeStart->validations));
        $readiness = $this->container->get(\MyInvoice\Service\Payroll\Run\PayrollRunReadinessService::class)->inspect($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertNotContains('hourly_claims_not_materialized', array_column($readiness['findings'], 'code'));
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'minimum-lock', $this->actors[0]);
        $stmt = $pdo->prepare('SELECT input.id, input.amount_minor FROM payroll_inputs input JOIN payroll_component_definitions component ON component.supplier_id = input.supplier_id AND component.id = input.component_id WHERE input.supplier_id = ? AND input.employment_id = ? AND component.code = "DOPLATEK_MINIMALNI_MZDA" AND input.status IN ("approved", "locked")');
        $stmt->execute([$this->supplierId, $this->employmentId]);
        $topups = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $topups);
        self::assertSame(70400, (int) $topups[0]['amount_minor']);
        $frozenEmployment = $locked->revision['input_snapshot']['people'][0]['employments'][0];
        $wageInputs = array_values(array_filter($frozenEmployment['inputs'], static fn(array $input): bool => isset($input['hourly_calculation'])));
        self::assertCount(2, $wageInputs);
        $base = array_values(array_filter($wageInputs, static fn(array $input): bool => $input['hourly_calculation']['purpose'] === 'ordinary_base'))[0]['hourly_calculation'];
        self::assertSame(2080000, $base['delta_amount_minor']);
        self::assertSame(0, $base['previous_payable_minor']);
        self::assertSame(480000, $base['worked_duration_delta_units']);
        $latest = array_values(array_filter($frozenEmployment['hourly_wage_claims'], static fn(array $claim): bool => $claim['purpose'] === 'achieved_overtime'))[0];
        self::assertNull($latest['input_id']);
        self::assertSame(0, $latest['delta_amount_minor']);
        $fresh = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        $codes = array_map(static fn($validation): string => $validation->code, $fresh->validations);
        self::assertNotContains('hourly_claims_not_materialized', $codes);
        self::assertNotContains('hourly_claim_provenance_invalid', $codes);
        self::assertNotContains('hourly_remuneration_calculation_unsupported', $codes);
        $evidence = (new \MyInvoice\Service\Payroll\PayrollHourlyMinimumInputs($this->db))->forMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        foreach ($evidence as $entry) self::assertNotContains((int) $topups[0]['id'], $entry['input_ids']);
        $again = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'minimum-lock', $this->actors[0]);
        self::assertTrue($again->idempotentReplay);
        self::assertSame($locked->run['row_version'], $again->run['row_version']);
        $stmt->execute([$this->supplierId, $this->employmentId]);
        self::assertCount(1, $stmt->fetchAll(PDO::FETCH_ASSOC));
        $calculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'minimum-calculate', $this->actors[0]);
        $check = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertSame([], array_values(array_map(static fn($v): string => $v->code . ':' . $v->message, array_filter($check->validations, static fn($v): bool => $v->severity === 'blocker'))));
        $debugValidations = $this->runs->validations($this->supplierId, (int) $calculated->revision['id']);
        self::assertSame([], array_values(array_filter($debugValidations, static fn($v): bool => $v['severity'] === 'blocker')));
        $reviewed = $this->productionService->review($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'minimum-review', $this->actors[1]);
        $approved = $this->productionService->approve($this->supplierId, (int) $run['id'], (int) $reviewed->run['row_version'], 'minimum-approve', $this->actors[2]);
        self::assertSame('approved', $approved->run['status']);
        $net = $this->container->get(\MyInvoice\Service\Payroll\Net\PayrollNetResultQueryService::class)->breakdown($this->supplierId, (int) $approved->revision['id'], $this->employeeId);
        $posted = $this->productionService->post($this->supplierId, (int) $run['id'], (int) $approved->run['row_version'], 'minimum-post', $this->actors[0]);
        $pdo->prepare('UPDATE payroll_module_state SET status = "active", activated_by = ?, activated_at = NOW() WHERE supplier_id = ?')->execute([$this->actors[0], $this->supplierId]);
        $prepared = $this->productionService->preparePayments($this->supplierId, (int) $run['id'], (int) $posted->run['row_version'], 'minimum-prepare-payments', $this->actors[0]);
        self::assertSame('payment_ready', $prepared->run['status']);
        $liabilities = $pdo->prepare('SELECT SUM(amount_minor) FROM payroll_payment_liabilities WHERE supplier_id = ? AND revision_id = ? AND liability_kind = "net_wage" AND direction = "outgoing"');
        $liabilities->execute([$this->supplierId, $approved->revision['id']]);
        self::assertSame((int) $net['payable_after_enforcement_minor'], (int) $liabilities->fetchColumn());

    }

    public function testCustomComponentWithReservedCodeBlocksOnlyHourlyCalculation(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->inputId]);
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 20000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetická smlouva", weekly_hours = 40, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', 0, 'Doložených 160 hodin', false,
            [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'worked_duration_units' => 480000, 'overtime_duration_units' => 0, 'worked_days' => 20]], $this->actors[0]);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], null, $this->actors[0]);
        $source = (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $body = ['row_version' => 0, 'reason' => 'Výslovně bez dalších nároků', 'work_source_hash' => \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository::bindingHash($source),
            'premium_segments' => [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'night_duration_units' => 0, 'weekend_duration_units' => 0, 'holiday_work_duration_units' => 0, 'difficult_exposures' => [], 'holiday_work_days' => [], 'overtime_work_days' => []]],
            'nonworked_holidays' => [], 'holiday_time_off_grants' => [], 'overtime_time_off_allocations' => []];
        (new \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository($this->db))->save($this->supplierId, $this->employmentId, '2026-06-01', $body, $this->actors[0], static fn() => null);
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class)->ensureDefaults($this->supplierId);
        $previewRows = $this->container->get(PayrollRunSnapshotBuilder::class)->employmentRows($this->supplierId, '2026-06-01', '2026-06-30', null);
        $preview = fn (): array => (new \MyInvoice\Service\Payroll\PayrollHourlyWagePreview($this->db))->forMany($this->supplierId, '2026-06-01', $previewRows)[$this->employmentId];
        self::assertTrue($preview()['complete'], json_encode($preview()['blockers'], JSON_THROW_ON_ERROR));
        // Firma vede stejnojmennou vlastní složku s jiným zacházením.
        $pdo->prepare('UPDATE payroll_component_definitions SET social_treatment = "excluded" WHERE supplier_id = ? AND code = "MZDA_HODINOVA_ZAKLAD"')->execute([$this->supplierId]);
        $blocked = $preview();
        self::assertFalse($blocked['complete']);
        self::assertContains('hourly_component_definition_invalid', array_column($blocked['blockers'], 'code'));
    }

    public function testHourlyCorrectionFreezesDifferenceAndPreservesOriginalRevision(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->inputId]);
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 20000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetická smlouva", weekly_hours = 40, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', 0, 'Doložených 160 hodin', false,
            [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'worked_duration_units' => 480000, 'overtime_duration_units' => 0, 'worked_days' => 20]], $this->actors[0]);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], null, $this->actors[0]);
        $source = (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $body = ['row_version' => 0, 'reason' => 'Výslovně bez dalších nároků', 'work_source_hash' => \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository::bindingHash($source),
            'premium_segments' => [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'night_duration_units' => 0, 'weekend_duration_units' => 0, 'holiday_work_duration_units' => 0, 'difficult_exposures' => [], 'holiday_work_days' => [], 'overtime_work_days' => []]],
            'nonworked_holidays' => [], 'holiday_time_off_grants' => [], 'overtime_time_off_allocations' => []];
        (new \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository($this->db))->save($this->supplierId, $this->employmentId, '2026-06-01', $body, $this->actors[0], static fn() => null);
        $pdo->prepare('INSERT INTO payroll_person_tax_declarations (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "signed", "2026-01-01", "synthetic:tax")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_tax_residences (supplier_id, employee_id, residence, country_code, effective_from, evidence_reference) VALUES (?, ?, "czech-resident", "CZ", "2026-01-01", "synthetic:residence")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_health_coverage_history (supplier_id, employee_id, jurisdiction, insurer_status, insurer_code, insurer_evidence_reference, effective_from) VALUES (?, ?, "czech_regime_verified", "verified", "111", "synthetic:health", "2026-01-01")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_jurisdictions (supplier_id, employee_id, jurisdiction, a1_status, effective_from) VALUES (?, ?, "czech_regime_verified", "not_applicable", "2026-01-01")')->execute([$this->supplierId, $this->employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_discount_claims (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "not_claimed", "2026-01-01", NULL)')->execute([$this->supplierId, $this->employeeId]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $this->employeeId, 2026, 'social_insurance',
            ['assessment_base_minor_units' => 0], 'synthetic:social-opening', ['verified_zero' => true], 'hourly-social-opening', actorUserId: $this->actors[0]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $this->employeeId, 2026, 'income_tax',
            ['completed_months' => 0, 'advance_base_minor_units' => 0, 'withholding_base_minor_units' => 0,
                'advance_tax_minor_units' => 0, 'withholding_tax_minor_units' => 0, 'applied_non_refundable_credits_minor_units' => 0,
                'applied_child_credit_minor_units' => 0, 'tax_bonus_minor_units' => 0, 'bonus_qualifying_income_minor_units' => 0],
            'synthetic:tax-opening', ['verified_zero' => true], 'hourly-tax-opening', actorUserId: $this->actors[0]);
        $this->container->get(\MyInvoice\Repository\AccountingModeRepository::class)->record($this->supplierId, '2026-01-01', 'double_entry');
        $pdo->prepare('INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")')->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
        $previewRows = $this->container->get(PayrollRunSnapshotBuilder::class)->employmentRows($this->supplierId, '2026-06-01', '2026-06-30', null);
        $preview = (new \MyInvoice\Service\Payroll\PayrollHourlyWagePreview($this->db))->forMany($this->supplierId, '2026-06-01', $previewRows)[$this->employmentId];
        self::assertTrue($preview['complete'], json_encode($preview['blockers'], JSON_THROW_ON_ERROR));
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'hourly-correction-initial-lock', $this->actors[0]);
        $initialEmployment = $locked->revision['input_snapshot']['people'][0]['employments'][0];
        $initialClaims = array_values(array_filter($initialEmployment['hourly_wage_claims'], static fn(array $claim): bool => $claim['purpose'] === 'ordinary_base'));
        self::assertSame(3200000, $initialClaims[0]['full_claim']['payable_minor']);
        $initialHash = $locked->revision['input_snapshot_hash'];
        $initialId = (int) $locked->revision['id'];
        $calculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'hourly-correction-initial-calculate', $this->actors[0]);
        $reviewed = $this->productionService->review($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'hourly-correction-initial-review', $this->actors[1]);
        $approved = $this->productionService->approve($this->supplierId, (int) $run['id'], (int) $reviewed->run['row_version'], 'hourly-correction-initial-approve', $this->actors[2]);
        $net = $this->container->get(\MyInvoice\Service\Payroll\Net\PayrollNetResultQueryService::class);
        $firstNet = $net->breakdown($this->supplierId, $initialId, $this->employeeId);
        $requested = $this->productionService->requestCorrection($this->supplierId, (int) $run['id'], (int) $approved->run['row_version'], 'hourly-correction-request', $this->actors[2], 'Doložení čtyř hodin.');
        $reopened = $this->productionService->reopen($this->supplierId, (int) $run['id'], (int) $requested->run['row_version'], 'hourly-correction-reopen', $this->actors[1], 'Doložení čtyř hodin.');
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->reopenMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], 'Doložení čtyř hodin.', $this->actors[0]);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], 'Doložených 164 hodin', false,
            [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'worked_duration_units' => 492000, 'overtime_duration_units' => 0, 'worked_days' => 20]], $this->actors[0]);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], null, $this->actors[0]);
        $newSource = (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $body['row_version'] = 1;
        $body['work_source_hash'] = \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository::bindingHash($newSource);
        (new \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository($this->db))->save($this->supplierId, $this->employmentId, '2026-06-01', $body, $this->actors[0], static fn() => null);
        $recalculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $reopened->run['row_version'], 'hourly-correction-before-refresh', $this->actors[0]);
        $refreshed = $this->productionService->refreshInputs($this->supplierId, (int) $run['id'], (int) $recalculated->run['row_version'], 'hourly-correction-refresh', $this->actors[0]);
        $employment = $refreshed->revision['input_snapshot']['people'][0]['employments'][0];
        $base = array_values(array_filter($employment['hourly_wage_claims'], static fn(array $claim): bool => $claim['purpose'] === 'ordinary_base'))[0];
        self::assertSame(3280000, $base['full_claim']['payable_minor']);
        self::assertSame(3200000, $base['previous_payable_minor']);
        self::assertSame(80000, $base['delta_amount_minor']);
        self::assertSame(12000, $base['worked_duration_delta_units']);
        $deltaInputs = array_values(array_filter($employment['inputs'], static fn(array $input): bool => ($input['id'] ?? null) === $base['input_id']));
        self::assertCount(1, $deltaInputs);
        self::assertSame(80000, $deltaInputs[0]['amount_minor']);
        self::assertSame(80000, $deltaInputs[0]['hourly_calculation']['delta_amount_minor']);
        $finalCalculation = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $refreshed->run['row_version'], 'hourly-correction-calculate', $this->actors[0]);
        $finalReview = $this->productionService->review($this->supplierId, (int) $run['id'], (int) $finalCalculation->run['row_version'], 'hourly-correction-review', $this->actors[1]);
        $finalApproval = $this->productionService->approve($this->supplierId, (int) $run['id'], (int) $finalReview->run['row_version'], 'hourly-correction-approve', $this->actors[2]);
        self::assertSame('approved', $finalApproval->run['status']);
        self::assertSame(3280000, $finalApproval->revision['result_snapshot']['totals']['source_amount_minor']);
        $lastNet = $net->breakdown($this->supplierId, (int) $finalApproval->revision['id'], $this->employeeId);
        self::assertGreaterThan($firstNet['payable_after_enforcement_minor'], $lastNet['payable_after_enforcement_minor']);
        $journal = $pdo->prepare('SELECT journal_entry_id, status FROM payroll_posting_batches WHERE supplier_id = ? AND revision_id = ?');
        $journal->execute([$this->supplierId, (int) $finalApproval->revision['id']]);
        $posting = $journal->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($posting);
        self::assertSame('posted', $posting['status']);
        $totals = $pdo->prepare('SELECT ROUND(SUM(CASE WHEN side = "debit" THEN amount ELSE 0 END) * 100), ROUND(SUM(CASE WHEN side = "credit" THEN amount ELSE 0 END) * 100) FROM journal_entry_lines WHERE supplier_id = ? AND entry_id = ?');
        $totals->execute([$this->supplierId, $posting['journal_entry_id']]);
        [$debit, $credit] = $totals->fetch(PDO::FETCH_NUM);
        self::assertSame((int) $debit, (int) $credit);
        self::assertGreaterThan(0, (int) $debit);
        $stored = $pdo->prepare('SELECT input_snapshot_hash FROM payroll_run_revisions WHERE supplier_id = ? AND id = ?');
        $stored->execute([$this->supplierId, $initialId]);
        self::assertSame($initialHash, $stored->fetchColumn());
    }

    public function testMinimumEvidenceUsesApprovedSourceAndRequiresClassificationAndPeriod(): void
    {
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $components->ensureDefaults($this->supplierId);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $stmt->execute([$this->supplierId, 'PREMIE_PRIPLATKY']);
        $premium = (int) $stmt->fetchColumn();
        $inputs = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class);
        $row = $inputs->createApproved($this->supplierId, ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => $premium, 'period_start' => '2026-06-01', 'source_period_start' => null, 'amount_minor' => 30000,
            'quantity_milliunits' => null, 'source_kind' => 'manual', 'external_id' => null], $this->actors[0]);
        $adjustment = $inputs->createApproved($this->supplierId, ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => $premium, 'period_start' => '2026-06-01', 'source_period_start' => null, 'amount_minor' => -5000,
            'quantity_milliunits' => null, 'source_kind' => 'correction', 'external_id' => null], $this->actors[0]);
        $loader = new \MyInvoice\Service\Payroll\PayrollHourlyMinimumInputs($this->db);
        $items = $loader->forMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $byId = [];
        foreach ($items as $item) $byId[$item['input_ids'][0]] = $item;
        self::assertSame('included', $byId[$this->inputId]['minimum_wage_treatment']);
        self::assertSame('manual_review', $byId[(int) $row['id']]['minimum_wage_treatment']);
        self::assertSame(25000, $byId[(int) $row['id']]['amount_minor']);
        self::assertContains((int) $adjustment['id'], $byId[(int) $row['id']]['input_ids']);
        $pdo->prepare('UPDATE payroll_component_definitions SET minimum_wage_treatment = "included", minimum_wage_reason = "Syntetický podklad" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $premium]);
        $pdo->prepare('UPDATE payroll_inputs SET source_period_start = "2026-05-01" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->inputId]);
        $items = $loader->forMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $byId = [];
        foreach ($items as $item) $byId[$item['input_ids'][0]] = $item;
        // Plnění za jiný měsíc se do posouzení minima výkonu práce nezapočítá a neblokuje.
        self::assertSame('excluded', $byId[$this->inputId]['minimum_wage_treatment']);
        self::assertSame('source_period_other', $byId[$this->inputId]['exclusion_reason']);
        self::assertSame('included', $byId[(int) $row['id']]['minimum_wage_treatment']);
        self::assertSame('Syntetický podklad', $byId[(int) $row['id']]['classification_reason']);
        self::assertSame([], $loader->forMany($this->otherSupplierId, [$this->employmentId], '2026-06-01')[$this->employmentId]);
    }

    public function testHourlySnapshotRejectsInputWithoutOwnedLedger(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 20000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky" WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class)->ensureDefaults($this->supplierId);
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class)->createApprovedHourlyBatch($this->supplierId, '2026-06-01', [[
            'employee_id' => $this->employeeId, 'employment_id' => $this->employmentId, 'component_code' => 'MZDA_HODINOVA_ZAKLAD',
            'source_period_start' => null, 'amount_minor' => 20000, 'external_id' => 'hourly-wage:synthetic-unlinked',
            'source_snapshot_json' => '{}']], $this->actors[0]);
        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertContains('hourly_claim_provenance_invalid', array_map(static fn($v): string => $v->code, $snapshot->validations));
        $inputs = $snapshot->data['people'][0]['employments'][0]['inputs'];
        foreach ($inputs as $input) self::assertArrayNotHasKey('hourly_calculation', $input);
    }

    public function testHourlyBatchCreatesApprovedFrozenInputsAndReservesTheirCodes(): void
    {
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $inputs = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class);
        $components->ensureDefaults($this->supplierId);
        $rows = [];
        foreach (['MZDA_HODINOVA_ZAKLAD' => 150000, 'MZDA_DOSAZENA_PRESCAS' => -10000,
            'PRIPLATEK_NOCNI' => 3000, 'NAHRADA_MZDY_SVATEK' => 12000, 'NAHRADA_MZDY_VOLNO_ZA_SVATEK' => 7000] as $code => $amount) {
            $rows[] = ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
                'component_code' => $code, 'source_period_start' => null, 'amount_minor' => $amount,
                'external_id' => 'hourly-wage:synthetic:' . $code, 'source_snapshot_json' => '{"synthetic":true}'];
        }
        $inserted = $inputs->createApprovedHourlyBatch($this->supplierId, '2026-06-01', $rows, $this->actors[0]);
        self::assertCount(5, $inserted);
        foreach ($inserted as $id) {
            $input = $inputs->find($this->supplierId, $id);
            self::assertSame('approved', $input['status']);
        }
        $component = $this->db->pdo()->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $component->execute([$this->supplierId, 'NAHRADA_MZDY_VOLNO_ZA_SVATEK']);
        $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 20000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky" WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('U hodinového vztahu');
        $inputs->create($this->supplierId, ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => (int) $component->fetchColumn(), 'period_start' => '2026-06-01', 'source_period_start' => null,
            'amount_minor' => 1, 'quantity_milliunits' => null, 'source_kind' => 'time', 'external_id' => 'spoof'], $this->actors[0]);
    }

    public function testExternalHourlyWagePrefixCannotImpersonateLedgerInput(): void
    {
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $components->ensureDefaults($this->supplierId);
        $query = $this->db->pdo()->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $query->execute([$this->supplierId, 'PRIPLATEK_NOCNI']);
        $data = ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => (int) $query->fetchColumn(), 'period_start' => '2026-06-01', 'source_period_start' => null,
            'amount_minor' => 100, 'quantity_milliunits' => null, 'source_kind' => 'time', 'external_id' => 'hourly-wage:fake'];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('vyhrazen');
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class)->create($this->supplierId, $data, $this->actors[0]);
    }

    public function testHourlyRunBlocksUndocumentedOldAbsenceAverage(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 13000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky", weekly_hours = 37.5, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $this->approvedInput(107600, 'NAHRADA_MZDY_DOVOLENA', 'absence');
        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertContains('hourly_average_minimum_evidence_missing', array_map(static fn($validation): string => $validation->code, $snapshot->validations));
    }

    public function testHourlyGuardAcceptsOnlyFullReversalOfTheSameOldAbsence(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 13000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky", weekly_hours = 37.5, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $original = $this->approvedInput(107600, 'NAHRADA_MZDY_DOVOLENA', 'absence');
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $blocked = static fn($snapshot): bool => in_array('hourly_average_minimum_evidence_missing', array_map(static fn($v): string => $v->code, $snapshot->validations), true);
        $reverse = function (int $target, int $amount, string $suffix) use ($pdo, $original): int {
            $trace = CanonicalJson::encode(['kind' => 'leave_compensation_reversal.v1', 'period_start' => '2026-06-01', 'reverses_input_id' => $target, 'amount_minor' => $amount]);
            $stmt = $pdo->prepare('INSERT INTO payroll_inputs (supplier_id, employee_id, employment_id, component_id, period_start, source_period_start, amount_minor, source_kind, external_id, status, component_snapshot_json, component_snapshot_hash, source_snapshot_json, source_snapshot_hash, approved_by, approved_at) SELECT supplier_id, employee_id, employment_id, component_id, period_start, period_start, ?, "correction", ?, "approved", component_snapshot_json, component_snapshot_hash, ?, ?, approved_by, NOW() FROM payroll_inputs WHERE supplier_id = ? AND id = ?');
            $stmt->execute([$amount, 'leave:reverse:' . $suffix, $trace, hash('sha256', $trace, true), $this->supplierId, $original]);
            return (int) $pdo->lastInsertId();
        };
        self::assertTrue($blocked($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
        $partial = $reverse($original, -50000, 'partial');
        self::assertTrue($blocked($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $partial]);
        $other = $reverse($original + 100000, -107600, 'other');
        self::assertTrue($blocked($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $other]);
        $reverse($original, -107600, 'full');
        self::assertFalse($blocked($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
    }

    public function testOldAbsenceIsCheckedOnlyAgainstHourlyDatesItActuallyOverlaps(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET effective_to = "2026-06-15" WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('INSERT INTO payroll_employment_terms (supplier_id, employment_id, effective_from, planned_start_on, remuneration_type, hourly_rate_minor, remuneration_basis_kind, remuneration_basis, weekly_hours, workload_basis_points) VALUES (?, ?, "2026-06-16", "2026-01-01", "hourly", 13000, "contract", "Syntetické podmínky", 37.5, 10000)')->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('INSERT INTO payroll_absences (supplier_id, employment_id, absence_type, date_from, date_to, status) VALUES (?, ?, "vacation", "2026-06-08", "2026-06-08", "approved")')->execute([$this->supplierId, $this->employmentId]);
        $absenceId = (int) $pdo->lastInsertId();
        $inputId = $this->approvedInput(107600, 'NAHRADA_MZDY_DOVOLENA', 'absence');
        $trace = CanonicalJson::encode(['absence_id' => $absenceId, 'average_hourly_minor' => 13440]);
        $pdo->prepare('UPDATE payroll_inputs SET external_id = "leave:old", source_snapshot_json = ?, source_snapshot_hash = ? WHERE supplier_id = ? AND id = ?')->execute([$trace, hash('sha256', $trace, true), $this->supplierId, $inputId]);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertNotContains('hourly_average_minimum_evidence_missing', array_map(static fn($v): string => $v->code, $snapshot->validations));
        $pdo->prepare('UPDATE payroll_absences SET date_from = "2026-06-22", date_to = "2026-06-22" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $absenceId]);
        $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertContains('hourly_average_minimum_evidence_missing', array_map(static fn($v): string => $v->code, $snapshot->validations));
    }

    public function testOldAutomaticSeveranceNeedsTrustedHourlyFloorProof(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employments SET status = "ended", end_date = "2026-06-30" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 13000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetické podmínky", weekly_hours = 37.5, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $inputId = $this->approvedInput(107600, 'ODSTUPNE', 'manual');
        $pdo->prepare('UPDATE payroll_inputs SET external_id = ? WHERE supplier_id = ? AND id = ?')->execute(['termination:severance:' . $this->employmentId, $this->supplierId, $inputId]);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $codes = static fn($snapshot): array => array_map(static fn($v): string => $v->code, $snapshot->validations);
        self::assertContains('hourly_average_minimum_evidence_missing', $codes($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
        $proof = CanonicalJson::encode(['end_date' => '2026-06-30', 'amount_minor' => 107600, 'hourly_average_floor' => ['average_hourly_minor' => 14340]]);
        $pdo->prepare('INSERT INTO payroll_termination_floor_proofs (supplier_id, employment_id, input_id, period_start, source_snapshot_json, source_snapshot_hash) VALUES (?, ?, ?, "2026-06-01", ?, ?)')->execute([$this->supplierId, $this->employmentId, $inputId, $proof, hash('sha256', $proof, true)]);
        self::assertNotContains('hourly_average_minimum_evidence_missing', $codes($builder->build($this->supplierId, '2026-06-01', '2026-07-15')));
    }

    public function testMonthlySeveranceWithoutEndDateGetsNoHourlyMinimumBlocker(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employments SET end_date = NULL WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->employmentId]);
        $inputId = $this->approvedInput(107600, 'ODSTUPNE', 'manual');
        $pdo->prepare('UPDATE payroll_inputs SET external_id = ? WHERE supplier_id = ? AND id = ?')->execute(['termination:severance:' . $this->employmentId, $this->supplierId, $inputId]);
        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertNotContains('hourly_average_minimum_evidence_missing', array_map(static fn($v): string => $v->code, $snapshot->validations));
    }

    public function testExternalStandbyPrefixCannotImpersonateFloorProof(): void
    {
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $components->ensureDefaults($this->supplierId);
        $query = $this->db->pdo()->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $query->execute([$this->supplierId, 'ODMENA_POHOTOVOST']);
        $data = ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => (int) $query->fetchColumn(), 'period_start' => '2026-06-01', 'source_period_start' => null,
            'amount_minor' => 100, 'quantity_milliunits' => null, 'source_kind' => 'time', 'external_id' => 'standby:fake'];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('vyhrazen');
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class)->create($this->supplierId, $data, $this->actors[0]);
    }

    public function testHourlyClaimRejectsOtherBaseWageButKeepsUnrelatedComponentsWritable(): void
    {
        $this->db->pdo()->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-06-01', 'ordinary_base', 'hourly_calculation')")
            ->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare("UPDATE payroll_employment_terms SET remuneration_type = 'hourly', hourly_rate_minor = 20000, monthly_gross_minor = NULL, remuneration_basis_kind = 'contract', remuneration_basis = 'Syntetická smlouva' WHERE supplier_id = ? AND employment_id = ? AND effective_from <= '2026-06-01' AND (effective_to IS NULL OR effective_to >= '2026-06-01')")
            ->execute([$this->supplierId, $this->employmentId]);
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $inputs = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class);
        $components->ensureDefaults($this->supplierId);
        $stmt = $this->db->pdo()->prepare('SELECT id, code FROM payroll_component_definitions WHERE supplier_id = ? AND code IN ("MZDA_HODINOVA", "ODMENA")');
        $stmt->execute([$this->supplierId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $component) $ids[$component['code']] = (int) $component['id'];
        $data = ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId, 'component_id' => $ids['ODMENA'],
            'period_start' => '2026-06-01', 'source_period_start' => null, 'amount_minor' => 100,
            'quantity_milliunits' => null, 'source_kind' => 'manual', 'external_id' => null];
        self::assertSame('draft', $inputs->create($this->supplierId, $data, $this->actors[0])['status']);
        $data['component_id'] = $ids['MZDA_HODINOVA'];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('hodinový nárok');
        $inputs->create($this->supplierId, $data, $this->actors[0]);
    }

    public function testHourlyEntitlementLedgerExcludesDraftAndRestoresReplacedPeriodAllocation(): void
    {
        $run = $this->createRun();
        $pdo = $this->db->pdo();
        $ledger = new \MyInvoice\Service\Payroll\PayrollHourlyEntitlementLedger($this->db);
        $insertRevision = function (int $revision, string $key, string $status) use ($pdo, $run): void {
            $pdo->prepare('INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, revision_kind, status, schema_version, ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash, idempotency_key_hash, approved_at) VALUES (?, ?, ?, "regular", ?, "test.v1", REPEAT("a",64), "{}", REPEAT("b",64), ?, ?)')
                ->execute([$this->supplierId, $run['id'], $revision, $status, $key, $status === 'approved' ? sprintf('2026-07-%02d 10:00:00', $revision) : null]);
        };
        $key1 = hash('sha256', 'entitlement-1', true);
        $ledger->appendForRevision($this->supplierId, '2026-06-01', [$this->employmentId], [$this->employmentId => [
            'entitlements' => [['kind' => 'holiday_time_off_accrual', 'entitlement_key' => 'holiday:' . $this->employmentId . ':2026-06-01',
                'work_date' => '2026-06-01', 'duration_units' => 10000, 'due_on' => '2026-09-30']],
            'included_allocations' => [],
        ]], $key1, $this->actors[0]);
        $insertRevision(1, $key1, 'approved');
        $initial = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31');
        $entitlement = $initial[$this->employmentId]['entitlements'][0];
        self::assertSame(10000, $entitlement['available_duration_units']);
        self::assertTrue($ledger->hasOutstanding($this->supplierId, $this->employmentId, '2026-07-01', 'holiday'));
        self::assertFalse($ledger->hasOutstanding($this->otherSupplierId, $this->employmentId, '2026-07-01'));
        $key2 = hash('sha256', 'entitlement-2', true);
        $ledger->appendForRevision($this->supplierId, '2026-07-01', [$this->employmentId], [$this->employmentId => [
            'entitlements' => [['kind' => 'holiday_time_off_allocation', 'entitlement_id' => $entitlement['id'],
                'entitlement_revision' => $entitlement['revision'], 'duration_units' => 4000, 'work_date' => '2026-06-01',
                'granted_on' => '2026-07-08', 'absence_id' => 1]], 'included_allocations' => [],
        ]], $key2, $this->actors[0]);
        $insertRevision(2, $key2, 'approved');
        $after = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31');
        self::assertSame(6000, $after[$this->employmentId]['entitlements'][0]['available_duration_units']);
        $forCorrection = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31', '2026-07-01');
        self::assertSame(10000, $forCorrection[$this->employmentId]['entitlements'][0]['available_duration_units']);
        $key3 = hash('sha256', 'entitlement-3', true);
        $ledger->appendForRevision($this->supplierId, '2026-07-01', [$this->employmentId], [$this->employmentId => [
            'entitlements' => [['kind' => 'holiday_time_off_allocation', 'entitlement_id' => $entitlement['id'],
                'entitlement_revision' => $after[$this->employmentId]['entitlements'][0]['revision'], 'duration_units' => 9000,
                'work_date' => '2026-06-01', 'granted_on' => '2026-07-08', 'absence_id' => 1]], 'included_allocations' => [],
        ]], $key3, $this->actors[0]);
        $insertRevision(3, $key3, 'snapshot');
        $unchanged = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31');
        self::assertSame(6000, $unchanged[$this->employmentId]['entitlements'][0]['available_duration_units']);
        self::assertSame([], $ledger->byIds($this->otherSupplierId, $this->employmentId, [$entitlement['id']]));
    }

    public function testOvertimeSettlementAndTimeOffHaveSeparateBalances(): void
    {
        $run = $this->createRun();
        $pdo = $this->db->pdo();
        $ledger = new \MyInvoice\Service\Payroll\PayrollHourlyEntitlementLedger($this->db);
        $insert = function (int $number, string $key) use ($pdo, $run): void {
            $pdo->prepare('INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, status, schema_version, ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash, idempotency_key_hash, approved_at) VALUES (?, ?, ?, "approved", "test.v1", REPEAT("a",64), "{}", REPEAT("b",64), ?, ?)')
                ->execute([$this->supplierId, $run['id'], $number, $key, sprintf('2026-07-%02d 10:00:00', $number)]);
        };
        $first = hash('sha256', 'overtime-accrual', true);
        $ledger->appendForRevision($this->supplierId, '2026-06-01', [$this->employmentId], [$this->employmentId => [
            'entitlements' => [['kind' => 'overtime_time_off_accrual', 'entitlement_key' => 'overtime:' . $this->employmentId . ':2026-06-01',
                'work_date' => '2026-06-01', 'duration_units' => 10000, 'due_on' => '2026-09-30']], 'included_allocations' => [],
        ]], $first, $this->actors[0]);
        $insert(1, $first);
        $entitlement = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31')[$this->employmentId]['entitlements'][0];
        // Historický nárok lze doložit i v měsíčním období bez evidence pracovní doby.
        $action = $this->container->get(\MyInvoice\Action\Payroll\PayrollHourlyEvidenceAction::class);
        $role = new EffectiveRole(0, 'Test', 'staff', true, ['payroll' => AccessLevel::READ->value, 'payroll.time.write' => AccessLevel::WRITE->value]);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/payroll/employments/' . $this->employmentId . '/hourly-evidence')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actors[0], 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute('auth.effective_role', $role);
        $args = ['id' => (string) $this->employmentId];
        $view = $action->show($request->withQueryParams(['period' => '2026-07']), new Response(), $args);
        self::assertSame(200, $view->getStatusCode(), (string) $view->getBody());
        $source = json_decode((string) $view->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('settlement_only', $source['work_source']);
        self::assertTrue($source['can_write']);
        $body = ['period' => '2026-07', 'row_version' => 0, 'reason' => 'Doložené vypořádání',
            'work_source_hash' => $source['work_source_hash'], 'premium_segments' => [], 'nonworked_holidays' => [],
            'holiday_time_off_grants' => [], 'overtime_time_off_allocations' => []];
        $saved = $action->save($request->withMethod('POST')->withParsedBody($body), new Response(), $args);
        self::assertSame(201, $saved->getStatusCode(), (string) $saved->getBody());
        $rows = $this->container->get(PayrollRunSnapshotBuilder::class)->employmentRows($this->supplierId, '2026-07-01', '2026-07-31', null);
        $preview = (new \MyInvoice\Service\Payroll\PayrollHourlyWagePreview($this->db))->forMany($this->supplierId, '2026-07-01', $rows);
        self::assertTrue($preview[$this->employmentId]['settlement_only']);
        self::assertTrue($preview[$this->employmentId]['complete'], json_encode($preview[$this->employmentId]['blockers'], JSON_THROW_ON_ERROR));
        self::assertNull($preview[$this->employmentId]['_source_snapshot']['worked_time_evidence']);
        $settlementRun = $this->productionService->createRun($this->supplierId, '2026-07-01', '2026-08-15', null, $this->actors[0]);
        // Předchozí hodinový základ ve stejném období se změnou režimu vyrovná záporným rozdílem.
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $components->ensureDefaults($this->supplierId);
        $inputRepo = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class);
        $oldIds = $inputRepo->createApprovedHourlyBatch($this->supplierId, '2026-07-01', [[
            'employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_code' => 'MZDA_HODINOVA_ZAKLAD', 'source_period_start' => null, 'amount_minor' => 15000,
            'external_id' => 'hourly-wage:old:1', 'source_snapshot_json' => '{}']], $this->actors[0]);
        $pdo->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-07-01', 'ordinary_base', 'hourly_calculation')")->execute([$this->supplierId, $this->employmentId]);
        $oldClaim = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO payroll_hourly_wage_materializations (supplier_id, claim_id, employment_id, sequence_no, accounting_period_start, run_id, input_id, full_amount_minor, delta_amount_minor, evidence_hash, source_snapshot_json, source_snapshot_hash, created_by, full_duration_units, duration_delta_units, command_key_hash) VALUES (?, ?, ?, 1, '2026-07-01', ?, ?, 15000, 15000, ?, '{}', ?, ?, 10000, 10000, ?)")
            ->execute([$this->supplierId, $oldClaim, $this->employmentId, $settlementRun['id'], $oldIds['hourly-wage:old:1'], hash('sha256', 'old', true), hash('sha256', '{}', true), $this->actors[0], hash('sha256', 'old-command', true)]);
        $component = $pdo->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $component->execute([$this->supplierId, 'ODMENA']);
        $foreignInput = $inputRepo->createApproved($this->supplierId, ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => (int) $component->fetchColumn(), 'period_start' => '2026-07-01', 'source_period_start' => null,
            'amount_minor' => 100, 'quantity_milliunits' => null, 'source_kind' => 'manual', 'external_id' => null], $this->actors[0]);
        $pdo->prepare('UPDATE payroll_inputs SET status = "locked" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $foreignInput['id']]);
        // Cizí zámek nesmí obejít materializace; vztah se jen zablokuje.
        $foreign = $this->container->get(\MyInvoice\Service\Payroll\PayrollHourlyWageMaterializer::class)
            ->materialize($this->supplierId, (int) $settlementRun['id'], '2026-07-01', null, $this->actors[0], hash('sha256', 'foreign-lock', true));
        self::assertSame(0, $foreign['written']);
        self::assertSame('hourly_inputs_locked_by_other_run', $foreign['blockers'][$this->employmentId][0]['code']);
        $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $foreignInput['id']]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $settlementRun['id'], (int) $settlementRun['row_version'], 'settlement-lock', $this->actors[0]);
        $count = $pdo->prepare('SELECT COUNT(*) FROM payroll_hourly_wage_materializations WHERE supplier_id = ? AND run_id = ?');
        $count->execute([$this->supplierId, $settlementRun['id']]);
        $written = (int) $count->fetchColumn();
        self::assertGreaterThan(0, $written);
        // Starý rozdíl nebyl nikdy schválen, nová revize ho nahradí místo záporného vstupu.
        $net = $pdo->prepare('SELECT SUM(m.delta_amount_minor), SUM(m.duration_delta_units) FROM payroll_hourly_wage_materializations m LEFT JOIN payroll_inputs input ON input.supplier_id = m.supplier_id AND input.id = m.input_id WHERE m.supplier_id = ? AND m.claim_id = ? AND (m.input_id IS NULL OR input.status <> "cancelled")');
        $net->execute([$this->supplierId, $oldClaim]);
        self::assertSame([0, 0], array_map('intval', $net->fetch(PDO::FETCH_NUM)));
        $oldStatus = $pdo->prepare('SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?');
        $oldStatus->execute([$this->supplierId, $oldIds['hourly-wage:old:1']]);
        self::assertSame('cancelled', $oldStatus->fetchColumn());
        $replayed = $this->productionService->lockInputs($this->supplierId, (int) $settlementRun['id'], (int) $settlementRun['row_version'], 'settlement-lock', $this->actors[0]);
        self::assertSame($locked->run['row_version'], $replayed->run['row_version']);
        $count->execute([$this->supplierId, $settlementRun['id']]);
        self::assertSame($written, (int) $count->fetchColumn());
        $components = $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class);
        $components->ensureDefaults($this->supplierId);
        $component = $pdo->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = ?');
        $component->execute([$this->supplierId, 'MZDA_MESICNI']);
        $baseId = (int) $component->fetchColumn();
        self::assertGreaterThan(0, $baseId);
        $manualBase = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class)->create($this->supplierId, [
            'employee_id' => $this->employeeId, 'employment_id' => $this->employmentId, 'component_id' => $baseId,
            'period_start' => '2026-07-01', 'source_period_start' => null, 'amount_minor' => 1500000,
            'quantity_milliunits' => null, 'source_kind' => 'manual', 'external_id' => null], $this->actors[0]);
        self::assertSame('draft', $manualBase['status']);
        $second = hash('sha256', 'overtime-settlement', true);
        $ledger->appendForRevision($this->supplierId, '2026-07-01', [$this->employmentId], [$this->employmentId => [
            'entitlements' => [
                ['kind' => 'overtime_time_off_allocation', 'entitlement_id' => $entitlement['id'], 'entitlement_revision' => $entitlement['revision'], 'work_date' => '2026-06-01', 'duration_units' => 4000],
                ['kind' => 'overtime_premium_settlement', 'entitlement_id' => $entitlement['id'], 'entitlement_revision' => $entitlement['revision'], 'work_date' => '2026-06-01', 'duration_units' => 3000],
            ], 'included_allocations' => [],
        ]], $second, $this->actors[0]);
        $insert(2, $second);
        $after = $ledger->byIds($this->supplierId, $this->employmentId, [$entitlement['id']])[$entitlement['id']];
        self::assertSame(4000, $after['allocated_duration_units']);
        self::assertSame(3000, $after['settled_duration_units']);
        self::assertSame(3000, $after['available_duration_units']);
        $restored = $ledger->loadMany($this->supplierId, [$this->employmentId], '2026-01-01', '2026-12-31', '2026-07-01');
        self::assertSame(10000, $restored[$this->employmentId]['entitlements'][0]['available_duration_units']);
    }

    public function testHourlyAverageReallocationUsesApprovedHistoryBeforeQuarterAndIgnoresDraft(): void
    {
        $run = $this->createRun();
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-03-01', 'achieved_overtime', 'hourly_calculation')")
            ->execute([$this->supplierId, $this->employmentId]);
        $claimId = (int) $pdo->lastInsertId();
        foreach ([['2026-03-01', 3000, 'approved'], ['2026-04-01', 4500, 'approved'], ['2026-04-01', 9000, 'snapshot']] as $index => [$period, $units, $status]) {
            $number = $index + 1;
            $key = hash('sha256', 'duration-' . $number, true);
            $pdo->prepare('INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, revision_kind, status, schema_version, ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash, idempotency_key_hash, approved_at) VALUES (?, ?, ?, "regular", ?, "test.v1", REPEAT("a",64), "{}", REPEAT("b",64), ?, ?)')
                ->execute([$this->supplierId, $run['id'], $number, $status, $key, $status === 'approved' ? sprintf('2026-07-%02d 10:00:00', $number) : null]);
            $pdo->prepare('INSERT INTO payroll_hourly_wage_materializations (supplier_id, claim_id, employment_id, sequence_no, accounting_period_start, run_id, input_id, full_amount_minor, delta_amount_minor, evidence_hash, source_snapshot_json, source_snapshot_hash, full_duration_units, duration_delta_units, command_key_hash) VALUES (?, ?, ?, ?, ?, ?, NULL, 0, 0, ?, "{}", ?, ?, 0, ?)')
                ->execute([$this->supplierId, $claimId, $this->employmentId, $number, $period, $run['id'], str_repeat('a', 32), str_repeat('b', 32), $units, $key]);
        }
        $ledger = new \MyInvoice\Service\Payroll\PayrollHourlyEntitlementLedger($this->db);
        $first = $ledger->approvedDurationReallocations($this->supplierId, [$this->employmentId], '2026-01-01', '2026-03-01');
        $second = $ledger->approvedDurationReallocations($this->supplierId, [$this->employmentId], '2026-04-01', '2026-06-01');
        self::assertSame(-1500, $first[$this->employmentId]['periods']['2026-03-01']);
        self::assertSame(1500, $second[$this->employmentId]['periods']['2026-04-01']);
        self::assertCount(1, $second[$this->employmentId]['sources']);
        self::assertSame(64, strlen($second[$this->employmentId]['source_hash']));
    }

    public function testMixedHourlyMonthlyPartsUseDocumentedFullFundWithoutInventingAbsences(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = 20000, remuneration_basis_kind = "contract", remuneration_basis = "Syntetická smlouva", effective_to = "2026-06-15" WHERE supplier_id = ? AND employment_id = ?')
            ->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('INSERT INTO payroll_employment_terms (supplier_id, employment_id, effective_from, planned_start_on, monthly_gross_minor) VALUES (?, ?, "2026-06-16", "2026-01-01", 4200000)')
            ->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('INSERT INTO payroll_work_calendars (supplier_id, employment_id, name, schedule_type, week_pattern, weekly_minutes, valid_from) VALUES (?, ?, "Syntetický rozvrh", "regular", ?, 2400, "2026-01-01")')
            ->execute([$this->supplierId, $this->employmentId, '{"1":480,"2":480,"3":480,"4":480,"5":480,"6":0,"7":0}']);
        $pdo->prepare('UPDATE payroll_employment_terms SET weekly_hours = 40, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $terms = (new \MyInvoice\Service\Payroll\Run\PayrollRunSnapshotBatchLoader($this->db))->hourlyRemunerationTerms($this->supplierId, [$this->employmentId], '2026-06-01', '2026-06-30');
        self::assertCount(2, $terms[$this->employmentId]);
        $employment = [['employment_id' => $this->employmentId, 'start_date' => '2026-01-01', 'end_date' => null]];
        $service = new \MyInvoice\Service\Payroll\PayrollHourlyMonthlyParts($this->db);
        $parts = $service->forMany($this->supplierId, '2026-06-01', $employment, $terms);
        self::assertSame('supported', $parts[$this->employmentId]['source']['status']);
        self::assertSame(528000, $parts[$this->employmentId]['parts'][0]['fund_duration_units']);
        self::assertSame(264000, $parts[$this->employmentId]['parts'][0]['retained_duration_units']);
        self::assertTrue($parts[$this->employmentId]['source']['minimum_fund_usable']);
        $terms[$this->employmentId][0]['weekly_hours'] = '20';
        $mismatch = $service->forMany($this->supplierId, '2026-06-01', $employment, $terms, false, [$this->employmentId]);
        self::assertFalse($mismatch[$this->employmentId]['source']['minimum_fund_usable']);
        $pdo->prepare('INSERT INTO payroll_absences (supplier_id, employment_id, absence_type, date_from, date_to, status) VALUES (?, ?, "unpaid_leave", "2026-06-18", "2026-06-18", "requested")')
            ->execute([$this->supplierId, $this->employmentId]);
        $blocked = $service->forMany($this->supplierId, '2026-06-01', $employment, $terms);
        self::assertSame('unavailable', $blocked[$this->employmentId]['source']['status']);
        self::assertSame([], $blocked[$this->employmentId]['parts']);
        // Fond pro měsíční posouzení minima na absenci nezávisí; měsíční část dál chybí.
        $terms[$this->employmentId][0]['weekly_hours'] = '40';
        $minimum = $service->forMany($this->supplierId, '2026-06-01', $employment, $terms, false, [$this->employmentId]);
        self::assertSame([], $minimum[$this->employmentId]['parts']);
        self::assertTrue($minimum[$this->employmentId]['source']['minimum_fund_usable']);
        self::assertSame(528000, $minimum[$this->employmentId]['source']['full_fund_duration_units']);
    }

    public function testHourlyDpcAndSmallScaleKeepAgreedIncomeUnknownInsteadOfStaleMonthlyProjection(): void
    {
        $this->db->pdo()->prepare('UPDATE payroll_employments SET monthly_gross_minor = 900000 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", hourly_rate_minor = 20000, remuneration_basis_kind = "agreement", remuneration_basis = "Syntetické sjednání", monthly_gross_minor = NULL WHERE supplier_id = ? AND employment_id = ?')
            ->execute([$this->supplierId, $this->employmentId]);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        foreach (['dpc', 'small_scale_employment'] as $relationType) {
            $this->db->pdo()->prepare('UPDATE payroll_employments SET relation_type = ? WHERE supplier_id = ? AND id = ?')
                ->execute([$relationType, $this->supplierId, $this->employmentId]);
            $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
            $employment = $snapshot->data['people'][0]['employments'][0];
            self::assertNull($employment['employment']['monthly_gross_minor']);
            self::assertNull(\MyInvoice\Service\Payroll\SocialInsurance\PayrollExpectedParticipation::agreedIncomeMeetsThreshold($employment['employment']['monthly_gross_minor'], 450000));
            self::assertSame(20000, $employment['term']['hourly_rate_minor']);
            self::assertSame('agreement', $employment['term']['remuneration_basis_kind']);
            // Ručně vložená částka zůstává podkladem; sjednaný příjem se z ní nehádá.
            self::assertSame(120000, $employment['inputs'][0]['amount_minor']);
        }
    }

    public function testManualTimeSnapshotPreservesExactSourceWithoutJmhzAndDetectsReopen(): void
    {
        $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", hourly_rate_minor = 20000,
            remuneration_basis_kind = "contract", remuneration_basis = "Syntetická dohoda", monthly_gross_minor = NULL
            WHERE supplier_id = ? AND employment_id = ?')->execute([$this->supplierId, $this->employmentId]);
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $saved = $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', 0,
            'Syntetický ručně doložený souhrn', false, [[
                'date_from' => '2026-06-01', 'date_to' => '2026-06-30',
                'worked_duration_units' => 53, 'overtime_duration_units' => null, 'worked_days' => null,
            ]], $this->actors[0]);
        $preview = $this->container->get(\MyInvoice\Service\Payroll\Time\PayrollJmhzWorkMonthSummaryBuilder::class)
            ->preview($this->supplierId, $this->employmentId, '2026-06-01');
        self::assertSame('manual_summary', $preview['work_source']);
        self::assertSame('0.018', $preview['suggestions']['worked_hours']);
        self::assertNull($preview['suggestions']['worked_days']);
        self::assertNull($preview['suggestions']['overtime_hours']);
        self::assertNull($preview['suggestions']['unworked_hours_occurred']);
        $source = json_decode($preview['source_snapshot_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(53, $source['manual_summary']['segments'][0]['worked_duration_units']);
        self::assertSame(['overtime_millihours' => null, 'rounding' => 'half_up', 'unit' => 'millihour', 'worked_millihours' => 18], $source['export_projection']);
        $approved = $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $saved['month']['row_version'], null, $this->actors[0]);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        $employment = $snapshot->data['people'][0]['employments'][0];
        self::assertNull($employment['time_month']['jmhz_work_summary']);
        $frozen = $employment['worked_time_evidence'];
        self::assertSame('approved', $frozen['status']);
        self::assertSame('manual_summary', $frozen['work_source']);
        self::assertSame(53, $frozen['manual_summary']['segments'][0]['worked_duration_units']);
        $current = $builder->currentSources($this->supplierId, '2026-06-01', '2026-07-15', null, [$this->employmentId], [$this->employeeId]);
        self::assertSame($frozen, $current['worked_time_evidence'][$this->employmentId]);
        self::assertSame([], (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->otherSupplierId, [$this->employmentId], '2026-06-01'));
        $time->reopenMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $approved['row_version'], 'Syntetická oprava podkladu', $this->actors[0]);
        $current = $builder->currentSources($this->supplierId, '2026-06-01', '2026-07-15', null, [$this->employmentId], [$this->employeeId]);
        $drift = \MyInvoice\Service\Payroll\Run\PayrollRunSourceDrift::between($snapshot->data, $current);
        self::assertSame(1, $drift->workedTimeChanged);
        self::assertNotSame($frozen['source_sha256'], $current['worked_time_evidence'][$this->employmentId]['source_sha256']);
        self::assertSame(53, $snapshot->data['people'][0]['employments'][0]['worked_time_evidence']['manual_summary']['segments'][0]['worked_duration_units']);
    }

    public function testMonthlyManualSourceAndReturnToEntriesUseExistingSnapshotStateForDrift(): void
    {
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $original = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        // Ruční souhrn vzniká jen u hodinových podmínek; měsíční vztah k němu
        // přijde pozdější změnou podmínek.
        $terms = $this->db->pdo()->prepare('SELECT remuneration_type, hourly_rate_minor, remuneration_basis_kind, remuneration_basis, monthly_gross_minor FROM payroll_employment_terms WHERE supplier_id = ? AND employment_id = ?');
        $terms->execute([$this->supplierId, $this->employmentId]);
        $monthlyTerms = $terms->fetch(\PDO::FETCH_ASSOC);
        $updateTerms = $this->db->pdo()->prepare('UPDATE payroll_employment_terms SET remuneration_type = ?, hourly_rate_minor = ?, remuneration_basis_kind = ?, remuneration_basis = ?, monthly_gross_minor = ? WHERE supplier_id = ? AND employment_id = ?');
        $updateTerms->execute(['hourly', 20000, 'wage_statement', 'Syntetický výměr', null, $this->supplierId, $this->employmentId]);
        $saved = $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', 0,
            'Syntetický ručně doložený měsíc', false, [[
                'date_from' => '2026-06-01', 'date_to' => '2026-06-30',
                'worked_duration_units' => 3000, 'overtime_duration_units' => null, 'worked_days' => null,
            ]], $this->actors[0]);
        $updateTerms->execute([...array_values($monthlyTerms), $this->supplierId, $this->employmentId]);
        $approved = $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $saved['month']['row_version'], null, $this->actors[0]);
        $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        $employment = $snapshot->data['people'][0]['employments'][0];
        self::assertArrayNotHasKey('worked_time_evidence', $employment);
        self::assertNull($employment['time_month']['jmhz_work_summary']);
        $current = $builder->currentSources($this->supplierId, '2026-06-01', '2026-07-15', null, [$this->employmentId], [$this->employeeId]);
        self::assertSame([], $current['worked_time_evidence']);
        self::assertSame(0, \MyInvoice\Service\Payroll\Run\PayrollRunSourceDrift::between($snapshot->data, $current)->workedTimeChanged);
        self::assertSame(1, \MyInvoice\Service\Payroll\Run\PayrollRunSourceDrift::between($original->data, $current)->workedTimeChanged);
        self::assertSame([], (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->manualHistoryStates($this->otherSupplierId, [$this->employmentId], '2026-06-01'));
        $reopened = $time->reopenMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $approved['row_version'], 'Syntetická oprava', $this->actors[0]);
        $restored = $time->restoreEntries($this->supplierId, $this->employmentId, '2026-06-01', (int) $reopened['row_version'], 'Návrat k intervalům', 'entries', $this->actors[0]);
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $restored['month']['row_version'], null, $this->actors[0]);
        $current = $builder->currentSources($this->supplierId, '2026-06-01', '2026-07-15', null, [$this->employmentId], [$this->employeeId]);
        self::assertSame(1, \MyInvoice\Service\Payroll\Run\PayrollRunSourceDrift::between($snapshot->data, $current)->workedTimeChanged);
        self::assertArrayHasKey($this->employmentId, $current['manual_time_month_state']);
        $fresh = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        self::assertSame(0, \MyInvoice\Service\Payroll\Run\PayrollRunSourceDrift::between($fresh->data, $current)->workedTimeChanged);
    }

    public function testHourlyIntervalBeforeMonthlyTermsStillBlocksRunAndCannotBeOverridden(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms SET remuneration_type = "hourly", hourly_rate_minor = 20000,
                    remuneration_basis_kind = "wage_statement", remuneration_basis = "Syntetický výměr", monthly_gross_minor = NULL,
                    effective_to = "2026-06-15"
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employment_terms
                (supplier_id, employment_id, office_id, effective_from, planned_start_on,
                 actual_start_on, weekly_hours, monthly_gross_minor)
             SELECT supplier_id, employment_id, office_id, "2026-06-16", planned_start_on,
                    actual_start_on, weekly_hours, 4200000
               FROM payroll_employment_terms WHERE supplier_id = ? AND employment_id = ?'
        )->execute([$this->supplierId, $this->employmentId]);
        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $snapshot = $builder->build($this->supplierId, '2026-06-01', '2026-07-15');
        $hourly = array_values(array_filter($snapshot->validations,
            static fn (PayrollRunValidation $row): bool => in_array($row->code, ['hourly_time_missing', 'hourly_time_not_approved'], true)));
        self::assertCount(1, $hourly);
        self::assertSame('blocker', $hourly[0]->severity);
        self::assertFalse($hourly[0]->requiresOverride);
        $employment = $snapshot->data['people'][0]['employments'][0];
        self::assertSame('2026-06-16', $employment['term']['effective_from']);
        self::assertSame(20000, $employment['hourly_remuneration_terms'][0]['hourly_rate_minor']);
        self::assertSame('2026-06-15', $employment['hourly_remuneration_terms'][0]['effective_to']);
        $july = $builder->build($this->supplierId, '2026-07-01', '2026-08-15');
        self::assertNotContains('hourly_remuneration_calculation_unsupported', array_map(
            static fn (PayrollRunValidation $row): string => $row->code, $july->validations,
        ));
        self::assertArrayNotHasKey('hourly_remuneration_terms', $july->data['people'][0]['employments'][0]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'hourly-lock', $this->actors[0]);
        $calculated = $this->service->calculate($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'hourly-calculate', $this->actors[0]);
        $reviewed = $this->service->review($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'hourly-review', $this->actors[1]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('blokující validace');
        $this->service->approve($this->supplierId, (int) $run['id'], (int) $reviewed->run['row_version'], 'hourly-approve', $this->actors[2]);
    }

    public function testHourlyTermsDoNotUseLegacyMonthlyGrossInSnapshot(): void
    {
        $this->db->pdo()->prepare('UPDATE payroll_employments SET monthly_gross_minor = 4200000 WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms SET remuneration_type = "hourly", hourly_rate_minor = 20000,
                    remuneration_basis_kind = "contract", remuneration_basis = "Syntetická dohoda", monthly_gross_minor = NULL
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute([$this->supplierId, $this->employmentId]);
        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        $employment = $snapshot->data['people'][0]['employments'][0];
        self::assertNull($employment['employment']['monthly_gross_minor']);
        self::assertSame('hourly', $employment['term']['remuneration_type']);
        self::assertSame(20000, $employment['term']['hourly_rate_minor']);
    }

    public function testHourlyCollisionBlocksOnlyItsEmploymentAndMonthlyColleagueIsCalculated(): void
    {
        $this->prepareHourlyEmployment(cancelBase: false);
        [$colleagueEmployee, $colleagueEmployment] = $this->colleagueEmployment();
        $this->approvedInput(150000, 'BASE_COLLEAGUE', 'manual', employeeId: $colleagueEmployee, employmentId: $colleagueEmployment);
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'hourly-collision-lock', $this->actors[0]);
        $blockers = array_values(array_filter($this->runs->validations($this->supplierId, (int) $locked->revision['id']), static fn(array $v): bool => $v['severity'] === 'blocker'));
        $employmentId = $this->employmentId;
        $hourly = array_values(array_filter($blockers, static fn(array $v): bool => (int) $v['entity_id'] === $employmentId && $v['code'] === 'hourly_wage_base_conflict'));
        self::assertCount(1, $hourly);
        self::assertStringContainsString('BASE', $hourly[0]['message']);
        self::assertSame('/payroll/quick-inputs?period=2026-06&employment=' . $this->employmentId, $hourly[0]['remediation_path']);
        self::assertSame([], array_values(array_filter($blockers, static fn(array $v): bool => (int) $v['entity_id'] === $colleagueEmployment)));
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM payroll_hourly_wage_claims WHERE supplier_id = ? AND employment_id = ?');
        $stmt->execute([$this->supplierId, $this->employmentId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
        $calculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'hourly-collision-calculate', $this->actors[0]);
        $people = array_column($calculated->revision['result_snapshot']['people'], null, 'employee_id');
        self::assertSame(150000, $people[$colleagueEmployee]['totals']['source_amount_minor']);
    }

    public function testZeroCorrectionWithInvalidComponentBlocksOnlyHourlyEmployment(): void
    {
        $this->prepareHourlyEmployment();
        [$colleagueEmployee, $colleagueEmployment] = $this->colleagueEmployment();
        $this->approvedInput(150000, 'BASE_COLLEAGUE', 'manual', employeeId: $colleagueEmployee, employmentId: $colleagueEmployment);
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'zero-correction-lock', $this->actors[0]);
        $calculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'zero-correction-calculate', $this->actors[0]);
        $reviewed = $this->productionService->review($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'zero-correction-review', $this->actors[1]);
        $approved = $this->productionService->approve($this->supplierId, (int) $run['id'], (int) $reviewed->run['row_version'], 'zero-correction-approve', $this->actors[2]);
        $requested = $this->productionService->requestCorrection($this->supplierId, (int) $run['id'], (int) $approved->run['row_version'], 'zero-correction-request', $this->actors[2], 'Hodiny nevznikly.');
        $reopened = $this->productionService->reopen($this->supplierId, (int) $run['id'], (int) $requested->run['row_version'], 'zero-correction-reopen', $this->actors[1], 'Hodiny nevznikly.');
        $this->saveApprovedHours(0, 0);
        // Firma mezitím složce přidělila koš osvobození; nulový nárok ji náhledem neprověří.
        $this->db->pdo()->prepare('UPDATE payroll_component_definitions SET exemption_basket = "non_cash_leisure" WHERE supplier_id = ? AND code = "MZDA_HODINOVA_ZAKLAD"')->execute([$this->supplierId]);
        $recalculated = $this->productionService->calculate($this->supplierId, (int) $run['id'], (int) $reopened->run['row_version'], 'zero-correction-recalculate', $this->actors[0]);
        $refreshed = $this->productionService->refreshInputs($this->supplierId, (int) $run['id'], (int) $recalculated->run['row_version'], 'zero-correction-refresh', $this->actors[0]);
        $blockers = array_values(array_filter($this->runs->validations($this->supplierId, (int) $refreshed->revision['id']), static fn(array $v): bool => $v['severity'] === 'blocker'));
        $employmentId = $this->employmentId;
        $hourly = array_values(array_filter($blockers, static fn(array $v): bool => (int) $v['entity_id'] === $employmentId && $v['code'] === 'hourly_component_definition_invalid'));
        self::assertCount(1, $hourly, json_encode(array_map(static fn(array $v): string => $v['entity_id'] . ':' . $v['code'] . ':' . $v['message'], $blockers), JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('MZDA_HODINOVA_ZAKLAD', $hourly[0]['message']);
        self::assertSame('/payroll/components?tab=catalog', $hourly[0]['remediation_path']);
        self::assertSame([], array_values(array_filter($blockers, static fn(array $v): bool => (int) $v['entity_id'] === $colleagueEmployment)));
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM payroll_inputs WHERE supplier_id = ? AND employment_id = ? AND external_id LIKE "hourly-wage:%" AND amount_minor < 0');
        $stmt->execute([$this->supplierId, $this->employmentId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testHourlyMaterializerEndsAfterOneQueryForFirmWithoutHourlyScope(): void
    {
        $materializer = $this->container->get(\MyInvoice\Service\Payroll\PayrollHourlyWageMaterializer::class);
        $pdo = $this->db->pdo();
        $count = static fn (): int => (int) $pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
        $before = $count();
        $result = $materializer->materialize($this->supplierId, 1, '2026-06-01', null, $this->actors[0], str_repeat("\x01", 32));
        self::assertSame(1, $count() - $before);
        self::assertSame(['written' => 0, 'blocked' => 0, 'blockers' => []], $result);
    }

    public function testSettlementOnlyZeroOvertimeDoesNotCollideWithAttendanceSurcharge(): void
    {
        $pdo = $this->db->pdo();
        // Měsíční vztah se starším hodinovým nárokem téhož měsíce a příplatkem z docházky.
        $pdo->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-06-01', 'ordinary_base', 'hourly_calculation')")->execute([$this->supplierId, $this->employmentId]);
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class)->ensureDefaults($this->supplierId);
        $component = $pdo->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = "PRIPLATEK_PRESCAS"');
        $component->execute([$this->supplierId]);
        $surcharge = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class)->createApproved($this->supplierId, ['employee_id' => $this->employeeId,
            'employment_id' => $this->employmentId, 'component_id' => (int) $component->fetchColumn(), 'period_start' => '2026-06-01', 'source_period_start' => null,
            'amount_minor' => 9000, 'quantity_milliunits' => null, 'source_kind' => 'time', 'external_id' => 'surcharge:synthetic:overtime'], $this->actors[0]);
        $pdo->prepare("INSERT INTO payroll_surcharge_input_materializations (supplier_id, employment_id, period_start, surcharge_kind, sequence_no, materialization_kind, time_month_revision_no, input_id, amount_minor, cumulative_minor, evidence_hash, source_snapshot_json, source_snapshot_hash) VALUES (?, ?, '2026-06-01', 'overtime', 1, 'original', 1, ?, 9000, 9000, ?, '{}', ?)")
            ->execute([$this->supplierId, $this->employmentId, $surcharge['id'], hash('sha256', 'attendance', true), hash('sha256', '{}', true)]);
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'settlement-attendance-lock', $this->actors[0]);
        $codes = array_column($this->runs->validations($this->supplierId, (int) $locked->revision['id']), 'code');
        self::assertNotContains('hourly_claim_component_conflict', $codes);
        self::assertNotContains('hourly_claims_not_materialized', $codes);
        $claims = $locked->revision['input_snapshot']['people'][0]['employments'][0]['hourly_wage_claims'];
        self::assertSame([0], array_values(array_unique(array_map(static fn(array $claim): int => $claim['delta_amount_minor'], $claims))));
        $inputs = array_column($locked->revision['input_snapshot']['people'][0]['employments'][0]['inputs'], 'amount_minor', 'id');
        self::assertSame(9000, $inputs[(int) $surcharge['id']]);
    }

    public function testSettlementToleratesManualSurchargeOfCurrentWorkButNotEarlierPeriod(): void
    {
        $pdo = $this->db->pdo();
        $run = $this->createRun();
        $this->container->get(\MyInvoice\Repository\Payroll\PayrollComponentRepository::class)->ensureDefaults($this->supplierId);
        $inputRepo = $this->container->get(\MyInvoice\Repository\Payroll\PayrollInputRepository::class);
        // Ruční příplatek vznikl dřív než hodinový nárok téhož období.
        $component = $pdo->prepare('SELECT id FROM payroll_component_definitions WHERE supplier_id = ? AND code = "PRIPLATEK_PRESCAS"');
        $component->execute([$this->supplierId]);
        $manual = $inputRepo->createApproved($this->supplierId, ['employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_id' => (int) $component->fetchColumn(), 'period_start' => '2026-06-01', 'source_period_start' => '2026-05-01',
            'amount_minor' => 9000, 'quantity_milliunits' => null, 'source_kind' => 'manual', 'external_id' => null], $this->actors[0]);
        // Dříve zúčtovaný hodinový příplatek, který vypořádání nyní vrací záporným rozdílem.
        $old = $inputRepo->createApprovedHourlyBatch($this->supplierId, '2026-06-01', [[
            'employee_id' => $this->employeeId, 'employment_id' => $this->employmentId,
            'component_code' => 'PRIPLATEK_PRESCAS', 'source_period_start' => null, 'amount_minor' => 5000,
            'external_id' => 'hourly-wage:settled:1', 'source_snapshot_json' => '{}']], $this->actors[0]);
        $pdo->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-06-01', 'premium_overtime', 'hourly_calculation')")->execute([$this->supplierId, $this->employmentId]);
        $claimId = (int) $pdo->lastInsertId();
        $settledKey = hash('sha256', 'settled-premium', true);
        $pdo->prepare("INSERT INTO payroll_hourly_wage_materializations (supplier_id, claim_id, employment_id, sequence_no, accounting_period_start, run_id, input_id, full_amount_minor, delta_amount_minor, evidence_hash, source_snapshot_json, source_snapshot_hash, created_by, full_duration_units, duration_delta_units, command_key_hash) VALUES (?, ?, ?, 1, '2026-06-01', ?, ?, 5000, 5000, ?, '{}', ?, ?, 0, 0, ?)")
            ->execute([$this->supplierId, $claimId, $this->employmentId, $run['id'], $old['hourly-wage:settled:1'], hash('sha256', 'settled', true), hash('sha256', '{}', true), $this->actors[0], $settledKey]);
        $pdo->prepare('INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, status, schema_version, ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash, idempotency_key_hash, approved_at) VALUES (?, ?, 1, "approved", "test.v1", REPEAT("a",64), "{}", REPEAT("b",64), ?, "2026-07-01 10:00:00")')
            ->execute([$this->supplierId, $run['id'], $settledKey]);
        $materializer = $this->container->get(\MyInvoice\Service\Payroll\PayrollHourlyWageMaterializer::class);
        // Doplatek za dřívější měsíc může platit tentýž nárok; vypořádání se zablokuje.
        $earlier = $materializer->materialize($this->supplierId, (int) $run['id'], '2026-06-01', null, $this->actors[0], hash('sha256', 'settlement-earlier', true));
        self::assertSame(['hourly_claim_component_conflict'], array_column($earlier['blockers'][$this->employmentId] ?? [], 'code'));
        $pdo->prepare('UPDATE payroll_inputs SET source_period_start = NULL WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $manual['id']]);
        $current = $materializer->materialize($this->supplierId, (int) $run['id'], '2026-06-01', null, $this->actors[0], hash('sha256', 'settlement-current', true));
        self::assertArrayNotHasKey($this->employmentId, $current['blockers']);
        $amounts = $pdo->prepare('SELECT amount_minor FROM payroll_inputs input JOIN payroll_component_definitions component ON component.supplier_id = input.supplier_id AND component.id = input.component_id WHERE input.supplier_id = ? AND input.employment_id = ? AND component.code = "PRIPLATEK_PRESCAS" AND input.status <> "cancelled" ORDER BY input.id');
        $amounts->execute([$this->supplierId, $this->employmentId]);
        // Zúčtovaný příplatek se vrátí, ruční příplatek za práci tohoto měsíce zůstane jednou.
        self::assertSame([9000, 5000, -5000], array_map('intval', $amounts->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testSettlementOnlyBlockerPointsToEntitlementEvidenceNotHourlyTerms(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare("INSERT INTO payroll_hourly_wage_claims (supplier_id, employment_id, work_period_start, purpose, claim_source) VALUES (?, ?, '2026-06-01', 'holiday_time_off_compensation', 'hourly_calculation')")->execute([$this->supplierId, $this->employmentId]);
        $pdo->prepare('INSERT INTO payroll_absences (supplier_id, employment_id, absence_type, date_from, date_to, status) VALUES (?, ?, "holiday_compensatory_time_off", "2026-06-10", "2026-06-10", "approved")')->execute([$this->supplierId, $this->employmentId]);
        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)->build($this->supplierId, '2026-06-01', '2026-07-15');
        $blockers = array_values(array_filter($snapshot->validations, static fn($v): bool => $v->code === 'hourly_holiday_time_off_evidence_missing'));
        self::assertCount(1, $blockers);
        self::assertSame('/payroll/quick-inputs?period=2026-06&employment=' . $this->employmentId, $blockers[0]->remediationPath);
    }

    public function testRefreshWithoutChangeShowsWholeClaimOnFirstPayslip(): void
    {
        $this->prepareHourlyEmployment();
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'hourly-unchanged-lock', $this->actors[0]);
        $refreshed = $this->productionService->refreshInputs($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'hourly-unchanged-refresh', $this->actors[0]);
        $document = $this->approvedHourlyPayslip((int) $run['id'], (int) $refreshed->run['row_version'], 'hourly-unchanged');
        $this->assertSingleWholeBaseLine($document, 3200000);
    }

    public function testChangedHoursBeforeFirstApprovalShowOneWholeClaim(): void
    {
        $this->prepareHourlyEmployment();
        $run = $this->productionService->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
        $locked = $this->productionService->lockInputs($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'hourly-changed-lock', $this->actors[0]);
        $this->saveApprovedHours(492000);
        $refreshed = $this->productionService->refreshInputs($this->supplierId, (int) $run['id'], (int) $locked->run['row_version'], 'hourly-changed-refresh', $this->actors[0]);
        $document = $this->approvedHourlyPayslip((int) $run['id'], (int) $refreshed->run['row_version'], 'hourly-changed');
        $this->assertSingleWholeBaseLine($document, 3280000);
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM payroll_inputs WHERE supplier_id = ? AND employment_id = ? AND external_id LIKE "hourly-wage:%" AND status <> "cancelled" AND amount_minor <> 0');
        $stmt->execute([$this->supplierId, $this->employmentId]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    /** @return array<string,mixed> */
    private function approvedHourlyPayslip(int $runId, int $version, string $key): array
    {
        $calculated = $this->productionService->calculate($this->supplierId, $runId, $version, $key . '-calculate', $this->actors[0]);
        $reviewed = $this->productionService->review($this->supplierId, $runId, (int) $calculated->run['row_version'], $key . '-review', $this->actors[1]);
        $approved = $this->productionService->approve($this->supplierId, $runId, (int) $reviewed->run['row_version'], $key . '-approve', $this->actors[2]);
        self::assertSame('approved', $approved->run['status']);
        return $approved->revision['result_snapshot']['people'][0]['payslip_document'];
    }

    private function assertSingleWholeBaseLine(array $document, int $amount): void
    {
        $lines = array_values(array_filter($document['income_lines'], static fn(array $line): bool => ($line['hourly_detail']['purpose'] ?? null) === 'ordinary_base'));
        self::assertCount(1, $lines);
        self::assertSame($amount, $lines[0]['amount_minor_units']);
        self::assertSame('full_claim', $lines[0]['hourly_detail']['display_basis']);
        self::assertSame(0, $lines[0]['hourly_detail']['previous_payable_minor']);
        $claims = array_values(array_filter($document['hourly_claims'], static fn(array $claim): bool => $claim['purpose'] === 'ordinary_base'));
        self::assertCount(1, $claims);
        self::assertSame(0, $claims[0]['previous_payable_minor']);
        self::assertSame($amount, $claims[0]['delta_amount_minor']);
    }

    public function testSessionApiCreatesListsAndLocksRunIdempotently(): void
    {
        $role = new EffectiveRole(
            90,
            'Syntetická mzdová účetní',
            'staff',
            true,
            [
                'payroll' => AccessLevel::READ->value,
                'payroll.inputs.write' => AccessLevel::WRITE->value,
                'payroll.calculate' => AccessLevel::WRITE->value,
                'payroll.review' => AccessLevel::WRITE->value,
                'payroll.approve' => AccessLevel::WRITE->value,
                'payroll.reopen' => AccessLevel::WRITE->value,
            ],
        );
        $createdResponse = $this->action->create(
            $this->apiRequest('POST', '/api/payroll/runs', $role)
                ->withParsedBody([
                    'period_start' => '2026-06-01',
                    'payment_date' => '2026-07-15',
                ]),
            new Response(),
        );
        self::assertSame(201, $createdResponse->getStatusCode());
        $created = $this->json($createdResponse)['run'];
        self::assertSame('2026-07-15', $created['payment_date']);
        self::assertSame('draft', $created['status']);

        $listResponse = $this->action->list(
            $this->apiRequest('GET', '/api/payroll/runs?period=2026-06', $role)
                ->withQueryParams(['period' => '2026-06']),
            new Response(),
        );
        self::assertSame(200, $listResponse->getStatusCode());
        $runs = $this->json($listResponse)['runs'];
        self::assertCount(1, $runs);
        self::assertSame('2026-07-15', $runs[0]['payment_date']);
        self::assertContains('lock_inputs', $runs[0]['available_commands']);

        $request = $this->apiRequest(
            'POST',
            "/api/payroll/runs/{$created['id']}/commands/lock_inputs",
            $role,
        )->withHeader('Idempotency-Key', 'api-lock-synthetic-run')
            ->withParsedBody(['row_version' => $created['row_version']]);
        $lockedResponse = $this->action->command(
            $request,
            new Response(),
            ['id' => (string) $created['id'], 'command' => 'lock_inputs'],
        );
        self::assertSame(200, $lockedResponse->getStatusCode());
        $locked = $this->json($lockedResponse);
        self::assertSame('inputs_locked', $locked['run']['status']);
        self::assertFalse($locked['idempotent_replay']);

        $replayResponse = $this->action->command(
            $request,
            new Response(),
            ['id' => (string) $created['id'], 'command' => 'lock_inputs'],
        );
        self::assertSame(200, $replayResponse->getStatusCode());
        self::assertTrue($this->json($replayResponse)['idempotent_replay']);

        $bearerResponse = $this->action->list(
            $this->apiRequest(
                'GET',
                '/api/payroll/runs',
                $role,
                'bearer',
            ),
            new Response(),
        );
        self::assertSame(200, $bearerResponse->getStatusCode());
        self::assertCount(1, $this->json($bearerResponse)['runs']);

        $bearerCommand = $this->action->command(
            $this->apiRequest(
                'POST',
                "/api/payroll/runs/{$created['id']}/commands/calculate",
                $role,
                'bearer',
            ),
            new Response(),
            ['id' => (string) $created['id'], 'command' => 'calculate'],
        );
        self::assertSame(403, $bearerCommand->getStatusCode());
        self::assertSame(
            'session_required',
            $this->json($bearerCommand)['error']['code'],
        );
    }

    /**
     * Běh má právě jednu živou revizi — tu, na kterou ukazuje
     * `current_revision_no`. Starší revize, která se nikdy neschválila, je
     * mrtvá: dokončit ani zrušit ji nejde. Do migrace 1715 přesto zůstávala ve
     * stavu `calculated`, a u opravné revize tím držela uzávěrku roku
     * neuzavíratelnou napořád.
     */
    public function testNewRevisionAbandonsUnapprovedPredecessor(): void
    {
        $role = $this->payrollRole();
        $created = $this->json($this->action->create(
            $this->apiRequest('POST', '/api/payroll/runs', $role)
                ->withParsedBody([
                    'period_start' => '2026-06-01',
                    'payment_date' => '2026-07-15',
                ]),
            new Response(),
        ))['run'];
        $runId = (int) $created['id'];

        $run = $this->command($role, $runId, 'lock_inputs', (int) $created['row_version']);
        $run = $this->command(
            $role,
            $runId,
            'cancel',
            (int) $run['row_version'],
            ['reason' => 'Špatné období, zakládá se znovu.'],
        );
        $this->command(
            $role,
            $runId,
            'reopen',
            (int) $run['row_version'],
            ['reason' => 'Znovuotevření po zrušení.'],
        );

        $statement = $this->db->pdo()->prepare(
            'SELECT revision_no, status, superseded_by_revision_id
               FROM payroll_run_revisions
              WHERE supplier_id = ? AND run_id = ?
              ORDER BY revision_no',
        );
        $statement->execute([$this->supplierId, $runId]);
        $revisions = $statement->fetchAll(\PDO::FETCH_ASSOC);

        self::assertCount(2, $revisions);
        self::assertSame('abandoned', $revisions[0]['status']);
        self::assertNotNull($revisions[0]['superseded_by_revision_id']);
        self::assertSame('snapshot', $revisions[1]['status']);
    }

    /**
     * Zrušení neschváleného běhu vrací vstupy do stavu schválený a nechce
     * důvod. Dřív zůstaly zamčené, takže docházku s příplatky nešlo schválit
     * ani po zrušení — a „Začít znovu" chtělo důvod podruhé.
     */
    public function testCancelOfUnapprovedRunReleasesLockedInputsWithoutReason(): void
    {
        $role = $this->payrollRole();
        $created = $this->json($this->action->create(
            $this->apiRequest('POST', '/api/payroll/runs', $role)
                ->withParsedBody([
                    'period_start' => '2026-06-01',
                    'payment_date' => '2026-07-15',
                ]),
            new Response(),
        ))['run'];
        $runId = (int) $created['id'];
        $countInputs = function (string $status): int {
            $statement = $this->db->pdo()->prepare(
                'SELECT COUNT(*) FROM payroll_inputs
                  WHERE supplier_id = ? AND period_start = ? AND status = ?',
            );
            $statement->execute([$this->supplierId, '2026-06-01', $status]);

            return (int) $statement->fetchColumn();
        };

        $run = $this->command($role, $runId, 'lock_inputs', (int) $created['row_version']);
        $locked = $countInputs('locked');
        self::assertGreaterThan(0, $locked, 'Fixture musí mít schválené vstupy, jinak test nic neověří.');

        $run = $this->command($role, $runId, 'cancel', (int) $run['row_version']);
        self::assertSame('cancelled', $run['status']);
        self::assertSame(0, $countInputs('locked'));
        self::assertGreaterThanOrEqual($locked, $countInputs('approved'));

        $run = $this->command($role, $runId, 'reopen', (int) $run['row_version']);
        self::assertSame('reopened', $run['status']);
    }

    /**
     * Zrušení neschváleného běhu bez účtárny nesmí odemknout vstupy, které
     * drží schválená revize běhu jiné účtárny za totéž období. Dřív se
     * odemykalo podle období a účtárny (u běhu bez účtárny `1 = 1`).
     */
    public function testCancelOfRunWithoutOfficeKeepsInputsOfApprovedOfficeRun(): void
    {
        $officeRun = $this->approveInitialRun($this->employmentOfficeId());
        self::assertSame('approved', $officeRun->run['status']);
        self::assertSame('locked', $this->inputStatus());

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-sibling-scope',
            $this->actors[0],
        );
        $cancelled = $this->service->cancel(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'cancel-sibling-scope',
            $this->actors[0],
            '',
        );

        self::assertSame('cancelled', $cancelled->run['status']);
        self::assertSame('locked', $this->inputStatus());
    }

    /**
     * Zrušení opravné revize nad schváleným během ruší rozpracovanou opravu
     * schváleného výsledku a bez důvodu neprojde. Neschválený běh se dál
     * ruší bez důvodu ({@see self::testCancelOfUnapprovedRunReleasesLockedInputsWithoutReason()}).
     */
    public function testCancelOfCorrectionOverApprovedRunRequiresReason(): void
    {
        $approved = $this->approveInitialRun();
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            (int) $approved->run['id'],
            (int) $approved->run['row_version'],
            'request-cancel-reason',
            $this->actors[0],
            'Syntetická oprava',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            (int) $approved->run['id'],
            (int) $requested->run['row_version'],
            'reopen-cancel-reason',
            $this->actors[0],
            'Syntetická oprava',
        );

        try {
            $this->service->cancel(
                $this->supplierId,
                (int) $approved->run['id'],
                (int) $reopened->run['row_version'],
                'cancel-without-reason',
                $this->actors[0],
                '  ',
            );
            self::fail('Zrušení opravné revize bez důvodu muselo selhat.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('důvod', $exception->getMessage());
        }

        $cancelled = $this->service->cancel(
            $this->supplierId,
            (int) $approved->run['id'],
            (int) $reopened->run['row_version'],
            'cancel-with-reason',
            $this->actors[0],
            'Oprava se nakonec nedělá.',
        );
        self::assertSame('cancelled', $cancelled->run['status']);
    }

    /**
     * Opravná revize odemyká jen vstupy svého běhu: vstup, který drží
     * schválená revize běhu jiné účtárny, zůstává zamčený.
     */
    public function testCorrectionOfRunWithoutOfficeKeepsInputsOfApprovedOfficeRun(): void
    {
        $this->approveInitialRun($this->employmentOfficeId());
        $approved = $this->approveInitialRun();
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            (int) $approved->run['id'],
            (int) $approved->run['row_version'],
            'request-sibling-correction',
            $this->actors[0],
            'Syntetická oprava',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            (int) $approved->run['id'],
            (int) $requested->run['row_version'],
            'reopen-sibling-correction',
            $this->actors[0],
            'Syntetická oprava',
        );

        self::assertSame('reopened', $reopened->run['status']);
        self::assertSame('locked', $this->inputStatus());
    }

    /**
     * Zakládací formulář dřív nabízel natvrdo patnáctého následujícího měsíce
     * a sjednanou mzdovou politiku ignoroval. Návrh počítá server, protože
     * posun na pracovní den musí znát státní svátky.
     */
    public function testRunListSuggestsPaymentDateFromEmployerPolicy(): void
    {
        $response = $this->action->list(
            $this->apiRequest(
                'GET',
                '/api/payroll/runs?period=2026-09',
                $this->payrollRole(),
            )->withQueryParams(['period' => '2026-09']),
            new Response(),
        );
        self::assertSame(200, $response->getStatusCode());
        $suggested = $this->json($response)['suggested_payment_date'];
        self::assertIsString($suggested);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $suggested);
    }

    private function payrollRole(): EffectiveRole
    {
        return new EffectiveRole(
            90,
            'Syntetická mzdová účetní',
            'staff',
            true,
            [
                'payroll' => AccessLevel::READ->value,
                'payroll.inputs.write' => AccessLevel::WRITE->value,
                'payroll.calculate' => AccessLevel::WRITE->value,
                'payroll.review' => AccessLevel::WRITE->value,
                'payroll.approve' => AccessLevel::WRITE->value,
                'payroll.reopen' => AccessLevel::WRITE->value,
            ],
        );
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function command(
        EffectiveRole $role,
        int $runId,
        string $command,
        int $rowVersion,
        array $body = [],
    ): array {
        $response = $this->action->command(
            $this->apiRequest(
                'POST',
                "/api/payroll/runs/{$runId}/commands/{$command}",
                $role,
            )->withHeader(
                'Idempotency-Key',
                "abandon-revision-{$command}-{$runId}",
            )->withParsedBody(['row_version' => $rowVersion, ...$body]),
            new Response(),
            ['id' => (string) $runId, 'command' => $command],
        );
        self::assertSame(
            200,
            $response->getStatusCode(),
            $command . ': ' . (string) $response->getBody(),
        );

        return $this->json($response)['run'];
    }

    public function testCreateReturnsConflictWhenLegacyPayrollOwnsPeriod(): void
    {
        $role = new EffectiveRole(
            93,
            'Syntetická mzdová účetní',
            'staff',
            true,
            ['payroll.inputs.write' => AccessLevel::WRITE->value],
        );
        $this->container->get(PayrollPeriodOwnershipService::class)->claimLegacy(
            $this->supplierId,
            2026,
            6,
            9001,
            $this->actors[0],
        );

        $response = $this->action->create(
            $this->apiRequest('POST', '/api/payroll/runs', $role)
                ->withParsedBody([
                    'period_start' => '2026-06-01',
                    'payment_date' => '2026-07-15',
                ]),
            new Response(),
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('payroll_period_owned', $this->json($response)['error']['code']);
    }

    public function testSessionHistoryReturnsOnlySafeRevisionSummariesAndDirectDiff(): void
    {
        $role = new EffectiveRole(
            91,
            'Syntetická mzdová účetní',
            'staff',
            true,
            // Úplná struktura součtů včetně exekucí; bez payroll.enforcement je skrytá
            // (PayrollEnforcementDisclosure), to hlídají vlastní testy.
            ['payroll' => AccessLevel::READ->value, 'payroll.enforcement' => AccessLevel::READ->value],
        );
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $this->approvedInput(10_000, 'HISTORY_CORRECTION', 'correction');
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'history-request-correction',
            $this->actors[2],
            'Syntetická oprava pro historii.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'history-reopen-correction',
            $this->actors[1],
            'Syntetická oprava pro historii.',
        );
        $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'history-calculate-correction',
            $this->actors[0],
        );

        $response = $this->action->history(
            $this->apiRequest('GET', "/api/payroll/runs/{$runId}/history", $role),
            new Response(),
            ['id' => (string) $runId],
        );

        self::assertSame(200, $response->getStatusCode());
        $history = $this->json($response)['history'];
        self::assertSame($runId, $history['run_id']);
        self::assertCount(2, $history['revisions']);
        self::assertNotEmpty($history['events']);
        self::assertSame([
            'id',
            'revision_no',
            'previous_revision_id',
            'revision_kind',
            'status',
            'created_at',
            'calculated_at',
            'reviewed_at',
            'approved_at',
            'ruleset_manifest_hash',
            'input_snapshot_hash',
            'result_snapshot_hash',
            'totals',
            'diff_from_previous',
        ], array_keys($history['revisions'][0]));
        self::assertSame([
            'cash_payable_minor',
            'enforcement_withheld_minor',
            'payable_after_enforcement_minor',
        ], array_keys($history['revisions'][0]['totals']));
        self::assertSame('regular', $history['revisions'][0]['revision_kind']);
        self::assertNull($history['revisions'][0]['diff_from_previous']);
        $correctionEvent = array_values(array_filter(
            $history['events'],
            static fn (array $event): bool => $event['reason']
                === 'Syntetická oprava pro historii.',
        ));
        self::assertCount(2, $correctionEvent);
        self::assertSame('Synthetic approver', $correctionEvent[0]['actor_name']);

        $diff = $history['revisions'][1]['diff_from_previous'];
        self::assertTrue($diff['input_changed']);
        self::assertFalse($diff['ruleset_changed']);
        self::assertTrue($diff['result_changed']);
        foreach ([
            'cash_payable_minor',
            'enforcement_withheld_minor',
            'payable_after_enforcement_minor',
        ] as $total) {
            self::assertSame(
                ['before', 'after', 'delta'],
                array_keys($diff['totals'][$total]),
            );
            self::assertSame(
                $diff['totals'][$total]['after'] - $diff['totals'][$total]['before'],
                $diff['totals'][$total]['delta'],
            );
        }

        $encoded = json_encode($history, JSON_THROW_ON_ERROR);
        foreach ([
            'input_snapshot_json',
            'result_snapshot_json',
            'input_snapshot',
            'result_snapshot',
            'metadata_json',
            'idempotency_key_hash',
            'calculated_by',
            'reviewed_by',
            'approved_by',
            'actor_user_id',
        ] as $forbidden) {
            self::assertStringNotContainsString('"' . $forbidden . '"', $encoded);
        }
    }

    public function testHistoryReturnsNotFoundForForeignTenant(): void
    {
        $role = new EffectiveRole(
            92,
            'Syntetická mzdová účetní',
            'staff',
            true,
            ['payroll' => AccessLevel::READ->value],
        );
        $run = $this->createRun();
        $runId = (int) $run['id'];

        $response = $this->action->history(
            $this->apiRequest('GET', "/api/payroll/runs/{$runId}/history", $role)
                ->withAttribute(
                    SupplierScopeMiddleware::ATTR_CURRENT_ID,
                    $this->otherSupplierId,
                ),
            new Response(),
            ['id' => (string) $runId],
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->json($response)['error']['code']);
    }

    public function testHistoryRequiresPayrollReadAndSessionAuthentication(): void
    {
        $run = $this->createRun();
        $runId = (int) $run['id'];
        $withoutPayroll = new EffectiveRole(
            93,
            'Bez mezd',
            'staff',
            true,
            [],
        );
        $forbidden = $this->action->history(
            $this->apiRequest(
                'GET',
                "/api/payroll/runs/{$runId}/history",
                $withoutPayroll,
            ),
            new Response(),
            ['id' => (string) $runId],
        );
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('forbidden', $this->json($forbidden)['error']['code']);

        $payrollRead = new EffectiveRole(
            94,
            'Mzdové čtení',
            'staff',
            true,
            ['payroll' => AccessLevel::READ->value],
        );
        $bearer = $this->action->history(
            $this->apiRequest(
                'GET',
                "/api/payroll/runs/{$runId}/history",
                $payrollRead,
                'bearer',
            ),
            new Response(),
            ['id' => (string) $runId],
        );
        self::assertSame(403, $bearer->getStatusCode());
        self::assertSame('session_required', $this->json($bearer)['error']['code']);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testPaymentDateIsRequiredAtDatabaseBoundary(): void
    {
        $this->db->pdo()->exec('SET SESSION check_constraint_checks = 1');
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO payroll_runs (supplier_id, period_start, payment_date)
             VALUES (?, "2032-01-01", NULL)'
        );

        $this->expectException(PDOException::class);
        $stmt->execute([$this->supplierId]);
    }

    public function testInputSnapshotFreezesStatutoryPeriodAndPersonEvidence(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_person_tax_declarations
                (supplier_id, employee_id, status, effective_from,
                 evidence_reference)
             VALUES (?, ?, "signed", "2026-01-01",
                     "document:synthetic-tax-declaration")'
        )->execute([$this->supplierId, $this->employeeId]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-statutory-evidence',
            $this->actors[0],
        );
        $snapshot = $locked->revision['input_snapshot'];

        self::assertSame('payroll-run-input.v2', $snapshot['schema_version']);
        self::assertSame('2026-06-30', $snapshot['statutory_period']['tax_calculation_date']);
        self::assertSame('2026-06-30', $snapshot['statutory_period']['social_calculation_date']);
        self::assertSame('2026-06-30', $snapshot['statutory_period']['health_calculation_date']);
        self::assertSame('2026-07-15', $snapshot['statutory_period']['payment_date']);
        self::assertSame(
            1,
            $snapshot['people'][0]['employments'][0]['term']['row_version'],
        );
        self::assertSame(
            'signed',
            $snapshot['people'][0]['statutory_evidence']['income_tax']['declaration']['status'],
        );

        $this->db->pdo()->prepare(
            'UPDATE payroll_person_tax_declarations
                SET status = "not-signed",
                    evidence_reference = "document:synthetic-revocation"
              WHERE supplier_id = ? AND employee_id = ?'
        )->execute([$this->supplierId, $this->employeeId]);

        self::assertSame(
            'signed',
            $this->runs->revision(
                $this->supplierId,
                (int) $locked->revision['id'],
            )['input_snapshot']['people'][0]['statutory_evidence']
                ['income_tax']['declaration']['status'],
        );
    }

    public function testInputSnapshotFreezesVerifiedAnnualAccumulatorStates(): void
    {
        $socialOpeningId = $this->statutoryAccumulators->appendOpeningBalance(
            $this->supplierId,
            $this->employeeId,
            2026,
            'social_insurance',
            ['assessment_base_minor_units' => 0],
            'synthetic:social-opening',
            ['verified_zero' => true],
            'snapshot-social-opening',
            actorUserId: $this->actors[0],
        );
        $this->statutoryAccumulators->appendOpeningBalance(
            $this->supplierId,
            $this->employeeId,
            2026,
            'income_tax',
            [
                'completed_months' => 0,
                'advance_base_minor_units' => 0,
                'withholding_base_minor_units' => 0,
                'advance_tax_minor_units' => 0,
                'withholding_tax_minor_units' => 0,
                'applied_non_refundable_credits_minor_units' => 0,
                'applied_child_credit_minor_units' => 0,
                'tax_bonus_minor_units' => 0,
                'bonus_qualifying_income_minor_units' => 0,
            ],
            'synthetic:tax-opening',
            ['verified_zero' => true],
            'snapshot-tax-opening',
            actorUserId: $this->actors[0],
        );

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-statutory-accumulators',
            $this->actors[0],
        );
        $accumulators = $locked->revision['input_snapshot']['people'][0]
            ['statutory_accumulators'];

        self::assertSame(
            'payroll-person-statutory-accumulators.v1',
            $accumulators['schema_version'],
        );
        self::assertSame('verified', $accumulators['social_insurance']['status']);
        self::assertSame(
            0,
            $accumulators['social_insurance']['state']['totals']
                ['assessment_base_minor_units'],
        );
        self::assertSame('verified', $accumulators['income_tax']['status']);
        self::assertSame(
            0,
            $accumulators['income_tax']['state']['totals']['completed_months'],
        );

        $this->statutoryAccumulators->appendOpeningBalance(
            $this->supplierId,
            $this->employeeId,
            2026,
            'social_insurance',
            ['assessment_base_minor_units' => 100],
            'synthetic:social-opening-correction',
            ['verified_zero' => false],
            'snapshot-social-opening-correction',
            $socialOpeningId,
            $this->actors[0],
        );

        self::assertSame(
            0,
            $this->runs->revision(
                $this->supplierId,
                (int) $locked->revision['id'],
            )['input_snapshot']['people'][0]['statutory_accumulators']
                ['social_insurance']['state']['totals']
                ['assessment_base_minor_units'],
        );
    }

    public function testInputSnapshotFreezesDeductionsAndPayoutRules(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_deduction_agreements
                (supplier_id, employee_id, agreement_reference, title,
                 deduction_kind, status, priority_no, requested_minor,
                 total_limit_minor, withheld_total_minor, valid_from,
                 created_by, updated_by)
             VALUES (?, ?, "SYNTHETIC-MEAL", "Syntetická srážka",
                     "meal", "active", 20, 2500, 10000, 3000,
                     "2026-01-01", ?, ?)'
        )->execute([
            $this->supplierId,
            $this->employeeId,
            $this->actors[0],
            $this->actors[0],
        ]);
        $agreementId = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_person_accounts
                (supplier_id, employee_id, label, bank_account_ciphertext,
                 bank_account_hash, bank_account_masked,
                 allocation_basis_points, effective_from, is_active,
                 verification_source, verified_on, verified_by)
             VALUES (?, ?, "Syntetický účet", "enc:v2:synthetic-account",
                     ?, "••••0005/0100", 10000, "2026-01-01", 1,
                     "user_verified", "2026-05-01", ?)'
        )->execute([
            $this->supplierId,
            $this->employeeId,
            hash('sha256', 'synthetic-account', true),
            $this->actors[0],
        ]);
        $accountId = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_payout_rules
                (supplier_id, employee_id, allocation_reference,
                 destination_kind, destination_reference, allocation_kind,
                 priority_no, is_active)
             VALUES (?, ?, "SYNTHETIC-REMAINDER", "bank",
                     ?, "remainder", 100, 1)'
        )->execute([
            $this->supplierId,
            $this->employeeId,
            "account:{$accountId}",
        ]);
        $payoutRuleId = (int) $this->db->pdo()->lastInsertId();

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-deductions-and-payout-rules',
            $this->actors[0],
        );
        $person = $locked->revision['input_snapshot']['people'][0];

        self::assertSame($agreementId, $person['deduction_agreements'][0]['id']);
        self::assertSame(3000, $person['deduction_agreements'][0]['withheld_total_minor']);
        self::assertSame($payoutRuleId, $person['payout_rules'][0]['id']);
        self::assertSame('remainder', $person['payout_rules'][0]['allocation_kind']);
        self::assertSame([
            'allocation_basis_points' => 10000,
            'bank_account_hash' => hash('sha256', 'synthetic-account'),
            'bank_account_masked' => '••••0005/0100',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'id' => $accountId,
            'label' => 'Syntetický účet',
            'row_version' => 1,
            'verification_source' => 'user_verified',
            'verified_by' => $this->actors[0],
            'verified_on' => '2026-05-01',
        ], $person['payout_accounts'][0]);

        $this->db->pdo()->prepare(
            'UPDATE payroll_deduction_agreements
                SET withheld_total_minor = 4000
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $agreementId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_payout_rules SET is_active = 0
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $payoutRuleId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_person_accounts
                SET bank_account_ciphertext = "enc:v2:changed-account",
                    bank_account_hash = ?,
                    bank_account_masked = "••••1116/0100",
                    row_version = row_version + 1
              WHERE supplier_id = ? AND id = ?'
        )->execute([
            hash('sha256', 'changed-account', true),
            $this->supplierId,
            $accountId,
        ]);

        $persisted = $this->runs->revision(
            $this->supplierId,
            (int) $locked->revision['id'],
        )['input_snapshot']['people'][0];
        self::assertSame(
            3000,
            $persisted['deduction_agreements'][0]['withheld_total_minor'],
        );
        self::assertSame($payoutRuleId, $persisted['payout_rules'][0]['id']);
        self::assertSame(
            hash('sha256', 'synthetic-account'),
            $persisted['payout_accounts'][0]['bank_account_hash'],
        );
        self::assertSame(
            '2026-05-01',
            $persisted['payout_accounts'][0]['verified_on'],
        );
    }

    public function testInputSnapshotFreezesEmployerPostingPolicy(): void
    {
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-employer-posting-policy',
            $this->actors[0],
        );

        self::assertSame([
            'automatic_posting_enabled' => true,
            'id' => $this->employerPolicyId,
            'row_version' => 1,
        ], $locked->revision['input_snapshot']['employer_policy']);

        $this->policies->update(
            $this->supplierId,
            $this->employerPolicyId,
            $this->employerPolicyInput(false),
            1,
            $this->actors[0],
        );

        self::assertSame([
            'automatic_posting_enabled' => true,
            'id' => $this->employerPolicyId,
            'row_version' => 1,
        ], $this->runs->revision(
            $this->supplierId,
            (int) $locked->revision['id'],
        )['input_snapshot']['employer_policy']);
    }

    public function testMissingEffectiveEmployerPolicyFailsClosed(): void
    {
        $this->expectException(\DomainException::class);
        /*
         * Hláška musí JMENOVAT období a poradit, co udělat — „chybí účinná
         * politika" účetní neřeklo, který měsíc vadí ani kam jít. Nejčastější
         * příčinou je politika založená s účinností „dnes", která tím zneplatní
         * všechny starší měsíce.
         */
        $this->expectExceptionMessage('Za období 06/2026');
        $this->container->get(PayrollRunSnapshotBuilder::class)->build(
            $this->otherSupplierId,
            '2026-06-01',
            '2026-07-15',
        );
    }

    public function testInputSnapshotKeepsEmploymentArchivedAfterPayrollPeriod(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employment_events
                (supplier_id, employment_id, event_type, from_status,
                 to_status, effective_on, created_by)
             VALUES
                (?, ?, "created", NULL, "active", "2026-01-01", ?),
                (?, ?, "status_changed", "active", "archived", "2026-07-01", ?)'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $this->actors[0],
            $this->supplierId,
            $this->employmentId,
            $this->actors[0],
        ]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_employments
                SET status = "archived"
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->employmentId]);

        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build(
                $this->supplierId,
                '2026-06-01',
                '2026-07-15',
            );

        self::assertSame(
            $this->employmentId,
            $snapshot->data['people'][0]['employments'][0]['employment']['id'],
        );
        self::assertSame(
            'active',
            $snapshot->data['people'][0]['employments'][0]['employment']['status'],
        );
    }

    public function testInputSnapshotPinsEffectiveJmhzEmploymentEvidence(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms
                SET work_place = "Hlavní město Praha",
                    jmhz_workplace_municipality_code = "554782",
                    jmhz_workplace_country_code = "CZ",
                    jmhz_external_codebook_overlay_key = ?,
                    jmhz_external_codebook_manifest_sha256 = ?,
                    jmhz_apz_contribution_status = "yes",
                    jmhz_apz_instrument_code = "4",
                    jmhz_functional_benefits_status = "no",
                    jmhz_temporary_assignment_status = "unverified",
                    jmhz_orchard_discount_eligible = 0,
                    jmhz_specific_legal_fact_applies = 0,
                    jmhz_ozp_employment_support_applies = 0,
                    jmhz_deep_mining_work_applies = 1
                    , activity_code = "1"
                    , jmhz_relationship_detail_code = "1"
              WHERE supplier_id = ? AND employment_id = ?'
        )->execute([
            JmhzExternalCodebookCatalog::HISTORICAL_OVERLAY_KEY,
            JmhzExternalCodebookCatalog::HISTORICAL_MANIFEST_SHA256,
            $this->supplierId,
            $this->employmentId,
        ]);

        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-06-01', '2026-07-15');
        $term = $snapshot->data['people'][0]['employments'][0]['term'];

        self::assertSame('Hlavní město Praha', $term['work_place']);
        self::assertSame('554782', $term['jmhz_workplace_municipality_code']);
        self::assertSame('CZ', $term['jmhz_workplace_country_code']);
        self::assertSame(
            JmhzExternalCodebookCatalog::HISTORICAL_MANIFEST_SHA256,
            $term['jmhz_external_codebook_manifest_sha256'],
        );
        self::assertTrue($term['jmhz_external_codebooks_verified_for_period']);
        self::assertSame(
            JmhzExternalCodebookCatalog::AUGUST_2026_OVERLAY_KEY,
            $term['jmhz_validation_external_codebook_overlay_key'],
        );
        self::assertSame('yes', $term['jmhz_apz_contribution_status']);
        self::assertSame('4', $term['jmhz_apz_instrument_code']);
        self::assertSame('no', $term['jmhz_functional_benefits_status']);
        self::assertSame('unverified', $term['jmhz_temporary_assignment_status']);
        self::assertSame('1', $term['activity_code']);
        self::assertSame('1', $term['jmhz_relationship_detail_code']);
        self::assertSame([
            'source_term_id' => $term['id'],
            'source_term_row_version' => $term['row_version'],
            'orchard_discount_eligible' => false,
            'specific_legal_fact_applies' => false,
            'ozp_employment_support_applies' => false,
            'deep_mining_work_applies' => true,
        ], $snapshot->data['people'][0]['employments'][0]['ordinary_evidence_profile']);

        $augustPaidInSeptemberSnapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-08-01', '2026-09-15');
        $augustPaidInSeptemberTerm =
            $augustPaidInSeptemberSnapshot->data['people'][0]['employments'][0]['term'];
        self::assertTrue($augustPaidInSeptemberTerm['jmhz_external_codebooks_verified_for_period']);
        self::assertSame(
            JmhzExternalCodebookCatalog::AUGUST_2026_OVERLAY_KEY,
            $augustPaidInSeptemberTerm['jmhz_validation_external_codebook_overlay_key'],
        );

        $septemberSnapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-09-01', '2026-09-30');
        $septemberTerm = $septemberSnapshot->data['people'][0]['employments'][0]['term'];
        self::assertTrue($septemberTerm['jmhz_external_codebooks_verified_for_period']);
        self::assertSame(
            JmhzExternalCodebookCatalog::DEFAULT_OVERLAY_KEY,
            $septemberTerm['jmhz_validation_external_codebook_overlay_key'],
        );
    }

    public function testInputSnapshotPinsEffectivePrimaryEmploymentAndApprovedAverageEarning(): void
    {
        $inputTrace = CanonicalJson::encode(['synthetic' => true]);
        $inputHash = hash('sha256', $inputTrace);
        $rulesetHash = str_repeat('a', 64);
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_average_earning_snapshots
                (supplier_id, employment_id, applicable_year,
                 applicable_quarter, revision_no, source_kind,
                 decisive_from, decisive_to, gross_earnings_minor,
                 longer_period_allocated_minor, worked_minutes, worked_days,
                 average_hourly_minor, rationale, support_status, status,
                 ruleset_id, ruleset_hash, input_hash, input_trace,
                 created_by, approved_by, approved_at)
             VALUES (?, ?, 2026, 2, 1, "probable",
                     "2026-01-01", "2026-03-31", 0, 0, 0, 0,
                     27550, "Syntetický pravděpodobný výdělek", "supported",
                     "approved", "synthetic-average-v1", ?, UNHEX(?), ?,
                     ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $rulesetHash,
            $inputHash,
            $inputTrace,
            $this->actors[0],
            $this->actors[0],
        ]);
        $averageId = (int) $this->db->pdo()->lastInsertId();

        $this->db->pdo()->prepare(
            'UPDATE payroll_employment_terms
                SET effective_to = "2026-08-31"
              WHERE supplier_id = ? AND employment_id = ?
                AND effective_from = "2026-01-01"'
        )->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_employment_terms
                (supplier_id, employment_id, effective_from, planned_start_on,
                 actual_start_on, weekly_hours, workload_basis_points,
                 social_insurance_participation,
                 health_insurance_participation, tax_regime,
                 tax_declaration_signed, is_primary)
             VALUES (?, ?, "2026-09-01", "2026-01-01", "2026-01-01",
                     40, 10000, "automatic", "automatic", "advance", 1, 0)'
        )->execute([$this->supplierId, $this->employmentId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_employments SET is_primary = 0
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->employmentId]);

        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-06-01', '2026-07-15');
        $entry = $snapshot->data['people'][0]['employments'][0];

        self::assertTrue($entry['employment']['is_primary']);
        self::assertSame([
            'id' => $averageId,
            'row_version' => 1,
            'applicable_year' => 2026,
            'applicable_quarter' => 2,
            'revision_no' => 1,
            'source_kind' => 'probable',
            'average_hourly_minor' => 27550,
            'support_status' => 'supported',
            'status' => 'approved',
            'ruleset_id' => 'synthetic-average-v1',
            'ruleset_hash' => $rulesetHash,
            'input_hash' => $inputHash,
        ], $entry['average_earning']);

        $future = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-09-01', '2026-10-15');
        self::assertFalse(
            $future->data['people'][0]['employments'][0]['employment']['is_primary'],
        );
    }

    public function testInputSnapshotPinsImmutableJmhzWorkMonthCoreRevision(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_time_months
                (supplier_id, employment_id, period_start, status, revision_no,
                 row_version, last_changed_by, approved_by, approved_at)
             VALUES (?, ?, "2026-06-01", "approved", 1, 2, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $this->actors[0],
            $this->actors[0],
        ]);
        $timeMonthId = (int) $this->db->pdo()->lastInsertId();
        $sourceJson = CanonicalJson::encode([
            'schema_version' => 'jmhz-work-month-core.v1',
            'synthetic_source' => true,
        ]);
        $sourceHash = hash('sha256', $sourceJson);
        $specification = [
            'package_key' => JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
            'spec_manifest_sha256' => JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
            'scenario_catalog_key' => JmhzScenarioRequirementSourceCatalog::CATALOG_KEY,
            'scenario_manifest_sha256' => JmhzScenarioRequirementSourceCatalog::MANIFEST_SHA256,
        ];
        $specPackageId = $this->installDefaultJmhzSpecPackage($this->db);
        $values = [
            'standard_fund_millihours' => 168000,
            'agreed_fund_millihours' => 168000,
            'weekly_work_centihours' => 4000,
            'evidence_days' => 30,
            'worked_millihours' => 160000,
        ];
        $provenance = [
            'decimal_policy' => 'exact_user_confirmed_value_without_rounding',
        ];
        $confirmationNote = 'Potvrzeno syntetickým integračním testem.';
        $summaryPayload = [
            'derivation_version' => 'jmhz-work-month-core.v1',
            'specification' => $specification,
            'source_snapshot_sha256' => $sourceHash,
            'values' => $values,
            'provenance' => $provenance,
            'confirmation_note' => $confirmationNote,
        ];
        $summaryHash = hash('sha256', CanonicalJson::encode($summaryPayload));
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_jmhz_work_month_revisions
                (supplier_id, employment_id, time_month_id, time_month_revision_no,
                 period_start, spec_package_id, spec_manifest_sha256,
                 scenario_catalog_key, scenario_manifest_sha256,
                 derivation_version, source_snapshot_json,
                 source_snapshot_sha256, standard_fund_millihours,
                 agreed_fund_millihours, weekly_work_centihours, evidence_days,
                 worked_millihours, confirmation_note, provenance_json,
                 summary_sha256, approved_by, approved_at)
             VALUES (?, ?, ?, 1, "2026-06-01", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $timeMonthId,
            $specPackageId,
            $specification['spec_manifest_sha256'],
            $specification['scenario_catalog_key'],
            $specification['scenario_manifest_sha256'],
            'jmhz-work-month-core.v1',
            $sourceJson,
            $sourceHash,
            ...array_values($values),
            $confirmationNote,
            CanonicalJson::encode($provenance),
            $summaryHash,
            $this->actors[0],
        ]);

        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-06-01', '2026-07-15');
        $timeMonth = $snapshot->data['people'][0]['employments'][0]['time_month'];

        self::assertSame('frozen_core', $timeMonth['jmhz_work_summary_status']);
        self::assertSame($summaryHash, $timeMonth['jmhz_work_summary']['summary_sha256']);
        self::assertSame($sourceHash, $timeMonth['jmhz_work_summary']['source_snapshot_sha256']);
        self::assertSame($values, $timeMonth['jmhz_work_summary']['values']);
    }

    public function testInputSnapshotPinsConditionalJmhzWorkMonthRevision(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_time_months
                (supplier_id, employment_id, period_start, status, revision_no,
                 row_version, last_changed_by, approved_by, approved_at)
             VALUES (?, ?, "2026-06-01", "approved", 1, 2, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $this->actors[0],
            $this->actors[0],
        ]);
        $timeMonthId = (int) $this->db->pdo()->lastInsertId();
        $sourceJson = CanonicalJson::encode([
            'schema_version' => 'jmhz-work-month.v2',
            'synthetic_source' => true,
        ]);
        $sourceHash = hash('sha256', $sourceJson);
        $specification = [
            'package_key' => JmhzSpecPackageCatalog::DEFAULT_PACKAGE_KEY,
            'spec_manifest_sha256' => JmhzSpecPackageCatalog::DEFAULT_MANIFEST_SHA256,
            'scenario_catalog_key' => JmhzScenarioRequirementSourceCatalog::CATALOG_KEY,
            'scenario_manifest_sha256' => JmhzScenarioRequirementSourceCatalog::MANIFEST_SHA256,
            'control_catalog_key' => JmhzControlSourceCatalog::CATALOG_KEY,
            'control_manifest_sha256' => JmhzControlSourceCatalog::MANIFEST_SHA256,
        ];
        $specPackageId = $this->installDefaultJmhzSpecPackage($this->db);
        $values = [
            'standard_fund_millihours' => 168000,
            'agreed_fund_millihours' => 168000,
            'weekly_work_centihours' => 4000,
            'evidence_days' => 30,
            'worked_millihours' => 80000,
            'unworked_total_millihours' => 80000,
            'unworked_paid_millihours' => 0,
            'dpn_without_employer_compensation_millihours' => null,
            'dpn_with_employer_compensation_millihours' => 80000,
            'vacation_millihours' => null,
            'care_millihours' => null,
            'employee_obstacle_paid_millihours' => 80000,
            'employer_obstacle_millihours' => null,
        ];
        $interactions = ['IN07' => true, 'IN08' => true];
        $provenance = [
            'decimal_policy' => 'exact_user_confirmed_value_without_rounding',
            'validated_controls' => [23, 144, 145, 286],
        ];
        $confirmationNote = 'Potvrzeno syntetickým integračním testem.';
        $summaryPayload = [
            'derivation_version' => 'jmhz-work-month.v2',
            'specification' => $specification,
            'source_snapshot_sha256' => $sourceHash,
            'conditional_blocks_confirmed' => true,
            'interactions' => $interactions,
            'values' => $values,
            'provenance' => $provenance,
            'confirmation_note' => $confirmationNote,
        ];
        $summaryHash = hash('sha256', CanonicalJson::encode($summaryPayload));
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_jmhz_work_month_revisions
                (supplier_id, employment_id, time_month_id, time_month_revision_no,
                 period_start, spec_package_id, spec_manifest_sha256,
                 scenario_catalog_key, scenario_manifest_sha256,
                 control_catalog_key, control_manifest_sha256,
                 derivation_version, source_snapshot_json, source_snapshot_sha256,
                 standard_fund_millihours, agreed_fund_millihours,
                 weekly_work_centihours, evidence_days, worked_millihours,
                 conditional_blocks_confirmed, unworked_hours_occurred,
                 work_obstacles_occurred, unworked_total_millihours,
                 unworked_paid_millihours,
                 dpn_without_employer_compensation_millihours,
                 dpn_with_employer_compensation_millihours, vacation_millihours,
                 care_millihours, employee_obstacle_paid_millihours,
                 employer_obstacle_millihours, confirmation_note, provenance_json,
                 summary_sha256, approved_by, approved_at)
             VALUES (?, ?, ?, 1, "2026-06-01", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                     1, 1, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $this->employmentId,
            $timeMonthId,
            $specPackageId,
            $specification['spec_manifest_sha256'],
            $specification['scenario_catalog_key'],
            $specification['scenario_manifest_sha256'],
            $specification['control_catalog_key'],
            $specification['control_manifest_sha256'],
            'jmhz-work-month.v2',
            $sourceJson,
            $sourceHash,
            ...array_values(array_slice($values, 0, 5, true)),
            ...array_values(array_slice($values, 5, null, true)),
            $confirmationNote,
            CanonicalJson::encode($provenance),
            $summaryHash,
            $this->actors[0],
        ]);

        $snapshot = $this->container->get(PayrollRunSnapshotBuilder::class)
            ->build($this->supplierId, '2026-06-01', '2026-07-15');
        $timeMonth = $snapshot->data['people'][0]['employments'][0]['time_month'];

        self::assertSame('frozen_work_summary', $timeMonth['jmhz_work_summary_status']);
        self::assertSame($summaryHash, $timeMonth['jmhz_work_summary']['summary_sha256']);
        self::assertSame($interactions, $timeMonth['jmhz_work_summary']['interactions']);
        self::assertSame($values, $timeMonth['jmhz_work_summary']['values']);
        self::assertSame(
            JmhzControlSourceCatalog::MANIFEST_SHA256,
            $timeMonth['jmhz_work_summary']['specification']['control_manifest_sha256'],
        );
    }

    public function testPostTerminationInputKeepsEndedRelationshipInSnapshot(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_employments
                SET status = "ended", end_date = "2026-05-31"
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->employmentId]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-post-termination-income',
            $this->actors[0],
        );
        $employment = $locked->revision['input_snapshot']['people'][0]
            ['employments'][0]['employment'];

        self::assertSame($this->employmentId, $employment['id']);
        self::assertSame('2026-05-31', $employment['end_date']);
        self::assertSame(
            $this->inputId,
            $locked->revision['input_snapshot']['people'][0]
                ['employments'][0]['inputs'][0]['id'],
        );
    }

    public function testSnapshotRemainsStableAndFourEyeWorkflowIsAudited(): void
    {
        $approvedPosting = $this->createMock(
            PayrollApprovedRevisionPostingService::class,
        );
        $this->service = new PayrollRunCommandService(
            $this->db,
            $this->runs,
            $this->container->get(PayrollRunSnapshotBuilder::class),
            new PayrollRunCalculationPipeline(
                $this->container->get(PayrollRunCalculator::class),
                $this->container->get(PayrollRunGarnishmentProcessor::class),
            ),
            $this->container->get(PayrollRunWorkflow::class),
            $this->container->get(PayrollPeriodOwnershipService::class),
            $approvedPosting,
        );
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-stable-snapshot',
            $this->actors[0],
        );
        self::assertSame('inputs_locked', $locked->run['status']);
        self::assertSame('snapshot', $locked->revision['status']);
        self::assertSame(
            'locked',
            $this->scalar(
                'SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?',
                [$this->supplierId, $this->inputId],
            ),
        );
        $inputHash = $locked->revision['input_snapshot_hash'];

        $this->db->pdo()->prepare(
            'UPDATE payroll_employees SET full_name = "Changed after lock"
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->employeeId]);
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET amount_minor = 999999
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->inputId]);

        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-stable-snapshot',
            $this->actors[0],
        );
        self::assertSame('calculated', $calculated->run['status']);
        self::assertSame(
            120_000,
            $calculated->revision['result_snapshot']['totals']['source_amount_minor'],
        );
        self::assertSame($inputHash, $calculated->revision['input_snapshot_hash']);

        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'review-four-eyes',
            $this->actors[1],
        );
        // Snímek zůstal stabilní, ale schválení nad ním už neprojde tiše:
        // živý vstup se od zámku změnil, takže revize by schválila jiné
        // číslo, než jaké je v evidenci (B2). Po vrácení vstupu projde.
        try {
            $this->service->approve(
                $this->supplierId,
                (int) $run['id'],
                (int) $reviewed->run['row_version'],
                'approve-stale-snapshot',
                $this->actors[2],
            );
            self::fail('Schválení nad zastaralým snímkem musí skončit blokací.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Obnovit podklady', $e->getMessage());
        }
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET amount_minor = 120000
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->inputId]);
        $approvedPosting->expects(self::once())
            ->method('post')
            ->with(
                $this->supplierId,
                (int) $reviewed->revision['id'],
                $reviewed->revision['input_snapshot'],
                $reviewed->revision['result_snapshot'],
                $this->actors[2],
            )
            ->willReturn([]);
        $approved = $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'approve-four-eyes',
            $this->actors[2],
        );
        self::assertSame('approved', $approved->run['status']);
        self::assertSame($this->actors[0], $approved->revision['calculated_by']);
        self::assertSame($this->actors[1], $approved->revision['reviewed_by']);
        self::assertSame($this->actors[2], $approved->revision['approved_by']);

        $events = $this->runs->events($this->supplierId, (int) $run['id']);
        self::assertSame(
            ['created', 'lock_inputs', 'calculate', 'review', 'approve'],
            array_column($events, 'event_type'),
        );
        self::assertCount(4, array_filter(
            $events,
            static fn (array $event): bool =>
                isset($event['metadata']['idempotency_key_hash']),
        ));
        self::assertStringNotContainsString(
            'approve-four-eyes',
            CanonicalJson::encode(['events' => $events]),
        );

        $this->expectException(PDOException::class);
        $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions SET input_snapshot_hash = ?
              WHERE supplier_id = ? AND id = ?'
        )->execute([
            str_repeat('0', 64),
            $this->supplierId,
            (int) $approved->revision['id'],
        ]);
    }

    public function testApprovalRollsBackWhenAutomaticPostingFails(): void
    {
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-before-posting-failure',
            $this->actors[0],
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-before-posting-failure',
            $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'review-before-posting-failure',
            $this->actors[1],
        );

        $approvedPosting = $this->createMock(
            PayrollApprovedRevisionPostingService::class,
        );
        $approvedPosting->expects(self::once())
            ->method('post')
            ->willThrowException(new \RuntimeException(
                'Synthetic posting failure.',
            ));
        $service = new PayrollRunCommandService(
            $this->db,
            $this->runs,
            $this->container->get(PayrollRunSnapshotBuilder::class),
            new PayrollRunCalculationPipeline(
                $this->container->get(PayrollRunCalculator::class),
                $this->container->get(PayrollRunGarnishmentProcessor::class),
            ),
            $this->container->get(PayrollRunWorkflow::class),
            $this->container->get(PayrollPeriodOwnershipService::class),
            $approvedPosting,
        );

        try {
            $service->approve(
                $this->supplierId,
                (int) $run['id'],
                (int) $reviewed->run['row_version'],
                'approve-with-posting-failure',
                $this->actors[2],
            );
            self::fail('Selhání automatického zaúčtování musí zrušit schválení.');
        } catch (\RuntimeException $e) {
            self::assertSame('Synthetic posting failure.', $e->getMessage());
        }

        $persistedRun = $this->runs->find(
            $this->supplierId,
            (int) $run['id'],
        );
        $persistedRevision = $this->runs->revision(
            $this->supplierId,
            (int) $reviewed->revision['id'],
        );
        self::assertSame('reviewed', $persistedRun['status']);
        self::assertSame(
            (int) $reviewed->run['row_version'],
            (int) $persistedRun['row_version'],
        );
        self::assertSame('reviewed', $persistedRevision['status']);
        self::assertNull($persistedRevision['approved_by']);
        self::assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_commands
                  WHERE supplier_id = ? AND run_id = ?
                    AND command_name = "approve"',
                [$this->supplierId, $run['id']],
            ),
        );
        self::assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_events
                  WHERE supplier_id = ? AND run_id = ?
                    AND event_type = "approve"',
                [$this->supplierId, $run['id']],
            ),
        );
    }

    public function testApprovalInOuterTransactionOnlyPersistsDocumentQueueIntent(): void
    {
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-before-nested-approval',
            $this->actors[0],
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-before-nested-approval',
            $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'review-before-nested-approval',
            $this->actors[1],
        );

        $approvedPosting = $this->createStub(
            PayrollApprovedRevisionPostingService::class,
        );
        $approvedPosting->method('post')->willReturn([]);
        $approvedPayslips = $this->createMock(
            ApprovedRevisionPayslipBatchService::class,
        );
        $approvedPayslips->expects(self::never())->method('beginStorageScope');
        $approvedPayslips->expects(self::never())->method('generate');
        $approvedPayslips->expects(self::never())
            ->method('commitStorageScope');
        $approvedPayslips->expects(self::never())->method('cleanupStorageScope');
        $service = new PayrollRunCommandService(
            $this->db,
            $this->runs,
            $this->container->get(PayrollRunSnapshotBuilder::class),
            new PayrollRunCalculationPipeline(
                $this->container->get(PayrollRunCalculator::class),
                $this->container->get(PayrollRunGarnishmentProcessor::class),
            ),
            $this->container->get(PayrollRunWorkflow::class),
            $this->container->get(PayrollPeriodOwnershipService::class),
            $approvedPosting,
            $approvedPayslips,
            null,
            null,
            null,
            null,
            $this->container->get(
                \MyInvoice\Service\Payroll\Document\PayrollDocumentBatchQueueService::class,
            ),
        );

        $approved = $service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'approve-in-outer-transaction',
            $this->actors[2],
        );

        $persistedRun = $this->runs->find(
            $this->supplierId,
            (int) $run['id'],
        );
        $persistedRevision = $this->runs->revision(
            $this->supplierId,
            (int) $reviewed->revision['id'],
        );
        self::assertSame('approved', $approved->run['status']);
        self::assertSame('approved', $persistedRun['status']);
        self::assertSame('approved', $persistedRevision['status']);
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_document_batches
                  WHERE supplier_id = ? AND revision_id = ?',
                [$this->supplierId, $reviewed->revision['id']],
            ),
        );
        self::assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_generated_documents
                  WHERE supplier_id = ? AND revision_id = ?',
                [$this->supplierId, $reviewed->revision['id']],
            ),
        );
    }

    public function testProductionPipelineBlocksApprovalUntilRulesetIsActive(): void
    {
        $approvedPosting = $this->createStub(
            PayrollApprovedRevisionPostingService::class,
        );
        $approvedPosting->method('post')->willReturn([]);
        $productionService = new PayrollRunCommandService(
            $this->db,
            $this->runs,
            $this->container->get(PayrollRunSnapshotBuilder::class),
            $this->container->get(PayrollRunCalculationPipeline::class),
            $this->container->get(PayrollRunWorkflow::class),
            $this->container->get(PayrollPeriodOwnershipService::class),
            $approvedPosting,
        );
        $run = $productionService->createRun(
            $this->supplierId,
            '2026-06-01',
            '2026-07-15',
            null,
            $this->actors[0],
        );
        $locked = $productionService->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'production-ruleset-lock',
            $this->actors[0],
        );
        $calculated = $productionService->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'production-ruleset-calculate',
            $this->actors[0],
        );

        self::assertSame(
            'manual_review',
            $calculated->revision['result_snapshot']['statutory']['status'],
        );
        self::assertContains(
            'statutory_calculation_manual_review',
            array_column(
                $this->runs->validations(
                    $this->supplierId,
                    (int) $calculated->revision['id'],
                ),
                'code',
            ),
        );

        $reviewed = $productionService->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'production-ruleset-review',
            $this->actors[1],
        );

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('blokující validace');
        $productionService->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'production-ruleset-approve',
            $this->actors[2],
        );
    }

    public function testApprovedRunPersistsFrozenEnforcementAndReducesPayable(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET amount_minor = 4000000
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->inputId]);
        $this->approvedInput(
            1_000_000,
            'CESTOVNI_NAHRADA',
            'manual',
            'excluded',
        );
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_enforcement_cases
                (supplier_id, employee_id, case_key, case_kind, status,
                 effective_from, evidence_complete, recipient_verified,
                 created_by, updated_by)
             VALUES (?, ?, "synthetic-runtime-case", "enforcement",
                     "withhold_and_hold", "2026-05-01", 1, 1, ?, ?)'
        )->execute([
            $this->supplierId,
            $this->employeeId,
            $this->actors[0],
            $this->actors[0],
        ]);
        $caseId = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_enforcement_claims
                (supplier_id, case_id, claim_key, enforcement_order_key,
                 legal_basis, category, outstanding_minor_units,
                 priority_date, first_payer_delivered_on, order_issued_on, legal_title_verified,
                 order_or_notice_delivered, priority_classification_verified,
                 agreement_verified, due_monetary_claim_verified)
             VALUES (?, ?, "synthetic-runtime-claim", "synthetic-runtime-order",
                     "statutory", "non_priority", 10000000,
                     "2026-05-01", "2026-05-01", "2026-04-30", 1, 1, 1, 0, 1)'
        )->execute([$this->supplierId, $caseId]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'runtime-enforcement-lock',
            $this->actors[0],
        );
        try {
            $this->db->pdo()->prepare(
                'UPDATE payroll_enforcement_claims
                    SET outstanding_minor_units = 0
                  WHERE supplier_id = ? AND case_id = ?'
            )->execute([$this->supplierId, $caseId]);
            self::fail(
                'Pohledávku použitou ve zmrazeném vstupu nesmí jít změnit.',
            );
        } catch (PDOException $exception) {
            self::assertStringContainsString(
                'retained footprint',
                $exception->getMessage(),
            );
        }
        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'runtime-enforcement-calculate',
            $this->actors[0],
        );
        $person = $calculated->revision['result_snapshot']['people'][0];
        $enforcement = $person['enforcement']['result'];
        $enforcementInput = $person['enforcement']['input'];
        self::assertSame('supported', $enforcement['status']);
        self::assertSame(
            4_000_000,
            $enforcementInput['income']['garnishable_minor_units'],
        );
        self::assertSame(
            1_000_000,
            $enforcementInput['income']['excluded_minor_units'],
        );
        self::assertGreaterThan(0, $enforcement['total_withheld_minor_units']);
        self::assertSame(
            5_000_000 - $enforcement['total_withheld_minor_units'],
            $person['payable_after_enforcement_minor'],
        );
        self::assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_enforcement_month_results
                  WHERE supplier_id = ? AND revision_id = ?',
                [$this->supplierId, $calculated->revision['id']],
            ),
        );

        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'runtime-enforcement-review',
            $this->actors[1],
        );
        $approved = $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'runtime-enforcement-approve',
            $this->actors[2],
        );
        self::assertSame('approved', $approved->run['status']);
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_enforcement_month_results
                  WHERE supplier_id = ? AND revision_id = ?',
                [$this->supplierId, $approved->revision['id']],
            ),
        );
        self::assertSame(
            $enforcement['total_withheld_minor_units'],
            (int) $this->scalar(
                'SELECT COALESCE(SUM(amount_minor_units), 0)
                   FROM payroll_enforcement_ledger
                  WHERE supplier_id = ?
                    AND entry_kind IN ("withheld", "employer_fee")',
                [$this->supplierId],
            ),
        );

        $replay = $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'runtime-enforcement-approve',
            $this->actors[2],
        );
        self::assertTrue($replay->idempotentReplay);
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_enforcement_month_results
                  WHERE supplier_id = ? AND revision_id = ?',
                [$this->supplierId, $approved->revision['id']],
            ),
        );
    }

    public function testStatutoryClaimDeliveredAfterPayDateIsNotSelectedUntilDelivery(): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_enforcement_cases
                (supplier_id, employee_id, case_key, case_kind, status,
                 effective_from, evidence_complete, recipient_verified,
                 created_by, updated_by)
             VALUES (?, ?, "synthetic-future-delivery-case", "enforcement",
                     "withhold_and_hold", "2026-06-01", 1, 1, ?, ?)',
        )->execute([
            $this->supplierId,
            $this->employeeId,
            $this->actors[0],
            $this->actors[0],
        ]);
        $caseId = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_enforcement_claims
                (supplier_id, case_id, claim_key, enforcement_order_key,
                 legal_basis, category, outstanding_minor_units,
                 priority_date, first_payer_delivered_on, order_issued_on,
                 legal_title_verified, order_or_notice_delivered,
                 priority_classification_verified, agreement_verified,
                 due_monetary_claim_verified)
             VALUES (?, ?, "synthetic-future-delivery-claim", "synthetic-future-delivery-order",
                     "statutory", "non_priority", 100000,
                     "2026-07-20", "2026-07-20", "2026-07-01", 1, 1, 1, 0, 1)',
        )->execute([$this->supplierId, $caseId]);

        $enforcement = $this->container->get(PayrollEnforcementRepository::class);
        self::assertInstanceOf(PayrollEnforcementRepository::class, $enforcement);

        $beforeDelivery = $enforcement->evidenceFor(
            $this->supplierId,
            $this->employeeId,
            '2026-06',
            '2026-07-15',
        );
        self::assertSame([], $beforeDelivery->claims);

        $afterDelivery = $enforcement->evidenceFor(
            $this->supplierId,
            $this->employeeId,
            '2026-06',
            '2026-07-20',
        );
        self::assertCount(1, $afterDelivery->claims);
        self::assertSame(
            'synthetic-future-delivery-claim',
            $afterDelivery->claims[0]->id,
        );
    }

    public function testIdempotentReplayTenantIsolationAndOptimisticConflict(): void
    {
        $run = $this->createRun();
        $sameRun = $this->createRun();
        self::assertSame($run['id'], $sameRun['id']);
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_events
                  WHERE supplier_id = ? AND run_id = ? AND event_type = "created"',
                [$this->supplierId, $run['id']],
            ),
        );
        $first = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'same-command-retry',
            $this->actors[0],
        );
        $replay = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'same-command-retry',
            $this->actors[0],
        );

        self::assertFalse($first->idempotentReplay);
        self::assertTrue($replay->idempotentReplay);
        self::assertSame($first->revision['id'], $replay->revision['id']);
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_revisions
                  WHERE supplier_id = ? AND run_id = ?',
                [$this->supplierId, $run['id']],
            ),
        );
        self::assertSame(
            1,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_commands
                  WHERE supplier_id = ? AND run_id = ?',
                [$this->supplierId, $run['id']],
            ),
        );
        self::assertNull($this->runs->find($this->otherSupplierId, (int) $run['id']));

        try {
            $this->service->calculate(
                $this->otherSupplierId,
                (int) $run['id'],
                (int) $first->run['row_version'],
                'foreign-tenant-command',
                $this->actors[0],
            );
            self::fail('Cizí tenant nesmí ovládat běh.');
        } catch (\OutOfBoundsException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->service->calculate(
                $this->supplierId,
                (int) $run['id'],
                (int) $run['row_version'],
                'stale-row-version',
                $this->actors[0],
            );
            self::fail('Stará row_version musí skončit konfliktem.');
        } catch (PayrollRunConflictException $e) {
            self::assertSame((int) $first->run['row_version'], $e->currentVersion);
        }

        $this->expectException(PayrollRunIdempotencyException::class);
        $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $first->run['row_version'],
            'same-command-retry',
            $this->actors[0],
        );
    }

    /** Odmítnuté založení běhu říká, kde se příčina napraví. */
    public function testRunCreationRefusalSaysWhereToFixIt(): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('UPDATE payroll_module_state SET start_period = "2026-08-01" WHERE supplier_id = ?')
            ->execute([$this->supplierId]);
        try {
            $this->service->createRun($this->supplierId, '2026-06-01', '2026-07-15', null, $this->actors[0]);
            self::fail('Běh před prvním mzdovým obdobím nesmí vzniknout.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Období 06/2026 předchází prvnímu mzdovému období', $e->getMessage());
            self::assertStringContainsString('(08/2026)', $e->getMessage());
            self::assertStringContainsString('Mzdy → Přehled mezd', $e->getMessage());
        }

        $pdo->prepare('UPDATE supplier SET payroll_enabled = 0 WHERE id = ?')->execute([$this->supplierId]);
        try {
            $this->service->createRun($this->supplierId, '2026-09-01', '2026-10-15', null, $this->actors[0]);
            self::fail('Firma bez vedení mezd nesmí založit běh.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('vedení mezd zapnuté', $e->getMessage());
            self::assertStringContainsString('„Vést mzdy“ v Nastavení firmy', $e->getMessage());
        }
    }

    public function testCommandsStopWhenPayrollModuleIsDisabled(): void
    {
        $run = $this->createRun();
        $this->db->pdo()->prepare(
            'UPDATE supplier SET payroll_enabled = 0 WHERE id = ?'
        )->execute([$this->supplierId]);

        try {
            $this->service->lockInputs(
                $this->supplierId,
                (int) $run['id'],
                (int) $run['row_version'],
                'disabled-module-command',
                $this->actors[0],
            );
            self::fail('Vypnutý mzdový modul nesmí přijímat stavové příkazy.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('vedení mezd zapnuté', $e->getMessage());
        }

        self::assertSame(
            'draft',
            $this->runs->find($this->supplierId, (int) $run['id'])['status'],
        );
    }

    public function testSuccessfulCommandCanReplayAfterModuleIsDisabled(): void
    {
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'replay-after-module-disabled',
            $this->actors[0],
        );
        $this->db->pdo()->prepare(
            'UPDATE supplier SET payroll_enabled = 0 WHERE id = ?'
        )->execute([$this->supplierId]);

        $replayed = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'replay-after-module-disabled',
            $this->actors[0],
        );

        self::assertTrue($replayed->idempotentReplay);
        self::assertSame($locked->revision['id'], $replayed->revision['id']);
    }

    public function testWorkplaceCorrectionOnCardAndInBulkMarksOpenCorrectionAsStale(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $originalSnapshot = $approved->revision['input_snapshot_json'];
        $settled = $this->runs->updateRun(
            $this->supplierId, $runId, (int) $approved->run['row_version'],
            'paid', null, $this->actors[0],
        );
        $requested = $this->service->requestCorrection(
            $this->supplierId, $runId, (int) $settled['row_version'],
            'workplace-request', $this->actors[2], 'Doplnění pracoviště.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId, $runId, (int) $requested->run['row_version'],
            'workplace-reopen', $this->actors[1], 'Doplnění pracoviště.',
        );
        self::assertSame('snapshot', $reopened->revision['status']);
        self::assertSame('correction', $reopened->revision['revision_kind']);

        $response = $this->correctEmploymentTerms(['weekly_hours' => '37.50']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $listed = $this->listedRun($runId);
        self::assertSame(1, $listed['source_drift']['employment_terms_changed']);
        self::assertContains('refresh_inputs', $listed['available_commands']);

        $refreshed = $this->service->refreshInputs(
            $this->supplierId, $runId, (int) $reopened->run['row_version'],
            'workplace-refresh-card', $this->actors[0],
        );
        self::assertSame(0, $this->listedRun($runId)['source_drift']['total']);
        $calculated = $this->service->calculate(
            $this->supplierId, $runId, (int) $refreshed->run['row_version'],
            'workplace-calculate', $this->actors[0],
        );
        self::assertSame('calculated', $calculated->revision['status']);
        $response = $this->correctEmploymentTerms(['weekly_hours' => '35.00']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(1, $this->listedRun($runId)['source_drift']['employment_terms_changed']);
        $refreshed = $this->service->refreshInputs(
            $this->supplierId, $runId, (int) $calculated->run['row_version'],
            'workplace-refresh-calculated', $this->actors[0],
        );
        $calculated = $this->service->calculate(
            $this->supplierId, $runId, (int) $refreshed->run['row_version'],
            'workplace-recalculate', $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId, $runId, (int) $calculated->run['row_version'],
            'workplace-review', $this->actors[1],
        );

        $bulk = $this->container->get(\MyInvoice\Service\Payroll\PayrollEmploymentWorkplaceBulkFill::class);
        $preview = $bulk->preview($this->supplierId, '2026-06-01', [$this->employmentId]);
        self::assertSame([$this->employmentId], $preview['missing_employment_ids']);
        $result = $bulk->apply(
            $this->supplierId, '2026-06-01', '554782', 'CZ', [$this->employmentId],
            $this->actors[0], null, null,
        );
        self::assertSame(['applied' => 1, 'skipped' => 0, 'failed' => 0], $result['counts'], json_encode($result));
        $listed = $this->listedRun($runId);
        self::assertSame(1, $listed['source_drift']['employment_terms_changed']);
        self::assertContains('refresh_inputs', $listed['available_commands']);
        self::assertSame('reviewed', $reviewed->revision['status']);
        self::assertSame($originalSnapshot, $this->runs->revision($this->supplierId, (int) $approved->revision['id'])['input_snapshot_json']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('settledRunStatuses')]
    public function testSettledTermsWithoutCorrectionReturnConflictWithCorrectionInstructions(string $status): void
    {
        $approved = $this->approveInitialRun();
        $this->runs->updateRun(
            $this->supplierId, (int) $approved->run['id'], (int) $approved->run['row_version'],
            $status, null, $this->actors[0],
        );

        $response = $this->correctEmploymentTerms(['jmhz_workplace_municipality_code' => '554782', 'work_place' => 'Hlavní město Praha', 'jmhz_workplace_country_code' => 'CZ']);
        self::assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        self::assertSame('payroll_terms_settled', $error['code']);
        self::assertStringContainsString('6/2026', $error['message']);
        self::assertStringContainsString('otevřete opravu', $error['message']);

        $bulk = $this->container->get(\MyInvoice\Service\Payroll\PayrollEmploymentWorkplaceBulkFill::class);
        self::assertSame('period_settled', $bulk->preview($this->supplierId, '2026-06-01', [$this->employmentId])['items'][0]['reason']);
        $result = $bulk->apply($this->supplierId, '2026-06-01', '554782', 'CZ', [$this->employmentId], $this->actors[0], null, null);
        self::assertSame(['applied' => 0, 'skipped' => 1, 'failed' => 0], $result['counts']);
        $terms = $this->container->get(\MyInvoice\Repository\Payroll\PayrollEmploymentRepository::class)->currentTerms($this->supplierId, $this->employmentId);
        self::assertNull($terms['jmhz_workplace_municipality_code']);
    }

    public static function settledRunStatuses(): array
    {
        return [['posted'], ['payment_ready'], ['paid'], ['closed']];
    }

    public function testOpenCorrectionDoesNotUnlockAnotherSettledMonthOfTheSameTerms(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $requested = $this->service->requestCorrection(
            $this->supplierId, $runId, (int) $approved->run['row_version'],
            'workplace-other-month-request', $this->actors[2], 'Doplnění pracoviště.',
        );
        $this->service->reopen(
            $this->supplierId, $runId, (int) $requested->run['row_version'],
            'workplace-other-month-reopen', $this->actors[1], 'Doplnění pracoviště.',
        );
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status, current_revision_no)
             VALUES (?, "2026-05-01", "2026-06-15", "paid", 1)',
        )->execute([$this->supplierId]);
        $settledRunId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_run_revisions
                (supplier_id, run_id, revision_no, status, schema_version, ruleset_manifest_hash,
                 input_snapshot_json, input_snapshot_hash, idempotency_key_hash)
             VALUES (?, ?, 1, "approved", "test", ?, "{}", ?, ?)',
        )->execute([$this->supplierId, $settledRunId, str_repeat('a', 64), str_repeat('b', 64), random_bytes(32)]);
        $revisionId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_run_employments (supplier_id, revision_id, employee_id, employment_id, input_json, input_hash)
             VALUES (?, ?, ?, ?, "{}", ?)',
        )->execute([$this->supplierId, $revisionId, $this->employeeId, $this->employmentId, str_repeat('c', 64)]);

        $response = $this->correctEmploymentTerms(['weekly_hours' => '37.50']);
        self::assertSame(409, $response->getStatusCode());
        $error = $this->json($response)['error'];
        self::assertSame('payroll_terms_settled', $error['code']);
        self::assertStringContainsString('5/2026', $error['message']);
        self::assertStringContainsString('Otevřená oprava jiného měsíce nestačí', $error['message']);
        self::assertStringContainsString('Obnovit podklady', $error['message']);
        $bulk = $this->container->get(\MyInvoice\Service\Payroll\PayrollEmploymentWorkplaceBulkFill::class);
        self::assertSame('period_settled', $bulk->preview($this->supplierId, '2026-06-01', [$this->employmentId])['items'][0]['reason']);
        self::assertSame(0, $this->listedRun($runId)['source_drift']['total']);
    }

    private function correctEmploymentTerms(array $changes): Response
    {
        $repository = $this->container->get(\MyInvoice\Repository\Payroll\PayrollEmploymentRepository::class);
        $body = \MyInvoice\Service\Payroll\PayrollEmploymentTermsBody::fromCurrent(
            $repository->currentTerms($this->supplierId, $this->employmentId),
            'Syntetická oprava podmínek.',
        );
        $body['row_version'] = (int) $this->scalar('SELECT row_version FROM payroll_employments WHERE supplier_id = ? AND id = ?', [$this->supplierId, $this->employmentId]);
        return $this->container->get(\MyInvoice\Action\Payroll\PayrollEmploymentAction::class)->correctTerms(
            (new ServerRequestFactory())->createServerRequest('PATCH', "/api/payroll/employments/{$this->employmentId}/terms/current")
                ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
                ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actors[0], 'role' => 'accountant'])
                ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
                ->withParsedBody([...$body, ...$changes]),
            new Response(),
            ['id' => (string) $this->employmentId],
        );
    }

    public function testCorrectionCreatesNewRevisionAndPreservesApprovedHistory(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $originalRevisionId = (int) $approved->revision['id'];
        $originalHash = (string) $approved->revision['result_snapshot_hash'];

        $this->approvedInput(10_000, 'CORRECTION', 'correction');
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'request-correction',
            $this->actors[2],
            'Doplatek syntetické prémie.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'reopen-correction',
            $this->actors[1],
            'Doplatek syntetické prémie.',
        );

        self::assertSame(2, $reopened->revision['revision_no']);
        self::assertSame('correction', $reopened->revision['revision_kind']);
        self::assertSame(
            $originalRevisionId,
            $reopened->revision['previous_revision_id'],
        );
        $revisions = $this->runs->revisions($this->supplierId, $runId);
        self::assertCount(2, $revisions);
        self::assertSame('approved', $revisions[0]['status']);
        self::assertSame($originalHash, $revisions[0]['result_snapshot_hash']);

        $calculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'calculate-correction',
            $this->actors[0],
        );
        self::assertSame(
            130_000,
            $calculated->revision['result_snapshot']['totals']['source_amount_minor'],
        );
        $events = $this->runs->events($this->supplierId, $runId);
        $correctionEvent = array_values(array_filter(
            $events,
            static fn (array $event): bool =>
                $event['event_type'] === 'request_correction',
        ))[0];
        self::assertSame('Doplatek syntetické prémie.', $correctionEvent['reason']);
    }

    /**
     * W13/P-12. Po schválení opravné revize NESMÍ zůstat dvě revize ve stavu
     * `approved`: generátor dokumentů si mohl vybrat kteroukoli a zaměstnanec
     * dostal předkorekční výplatní pásku, přestože účetnictví i JMHZ už jely
     * z nové revize. Původní revize se proto odsune (`superseded`) a nová
     * dokumentová dávka se z ní už nezaloží — už vydané dokumenty na ní ale
     * dál visí a platí jako historie.
     */
    public function testApprovedCorrectionSupersedesThePreviousApprovedRevision(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $originalRevisionId = (int) $approved->revision['id'];

        $this->approvedInput(10_000, 'SUPERSEDE', 'correction');
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'supersede-request-correction',
            $this->actors[2],
            'Doplatek syntetické prémie.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'supersede-reopen-correction',
            $this->actors[1],
            'Doplatek syntetické prémie.',
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'supersede-calculate-correction',
            $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'supersede-review-correction',
            $this->actors[1],
        );

        // Dokud běží oprava, platná je pořád ta PŮVODNÍ schválená revize.
        $documents = $this->container->get(
            \MyInvoice\Repository\Payroll\PayrollDocumentRepository::class,
        );
        self::assertIsArray($documents->approvedRevision(
            $this->supplierId,
            $runId,
            $originalRevisionId,
        ));

        $correction = $this->service->approve(
            $this->supplierId,
            $runId,
            (int) $reviewed->run['row_version'],
            'supersede-approve-correction',
            $this->actors[2],
        );
        $correctionRevisionId = (int) $correction->revision['id'];
        self::assertNotSame($originalRevisionId, $correctionRevisionId);

        $original = $this->runs->revision($this->supplierId, $originalRevisionId);
        self::assertSame('superseded', $original['status']);
        self::assertNotNull($original['superseded_at']);
        self::assertSame(
            $correctionRevisionId,
            (int) $original['superseded_by_revision_id'],
        );
        self::assertSame(
            'approved',
            $this->runs->revision($this->supplierId, $correctionRevisionId)['status'],
        );

        // Zdrojem NOVÝCH dokumentů je od téhle chvíle jen opravná revize.
        self::assertNull($documents->approvedRevision(
            $this->supplierId,
            $runId,
            $originalRevisionId,
        ));
        self::assertIsArray($documents->approvedRevision(
            $this->supplierId,
            $runId,
            $correctionRevisionId,
        ));

        // Odsunutá revize je konečná: přepsat ji nejde ani po řádcích.
        $this->expectException(\PDOException::class);
        $this->db->pdo()->prepare(
            'UPDATE payroll_run_revisions SET status = "approved" WHERE id = ?'
        )->execute([$originalRevisionId]);
    }

    public function testRevisionSummariesOmitSnapshotsButKeepMetadataAndHashes(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $revisionId = (int) $approved->revision['id'];

        $summaries = $this->runs->revisions($this->supplierId, $runId);

        self::assertCount(1, $summaries);
        self::assertSame($revisionId, $summaries[0]['id']);
        self::assertSame(1, $summaries[0]['revision_no']);
        self::assertSame('approved', $summaries[0]['status']);
        self::assertSame(
            $approved->revision['input_snapshot_hash'],
            $summaries[0]['input_snapshot_hash'],
        );
        self::assertSame(
            $approved->revision['result_snapshot_hash'],
            $summaries[0]['result_snapshot_hash'],
        );
        self::assertTrue($summaries[0]['has_input_snapshot']);
        self::assertTrue($summaries[0]['has_result_snapshot']);
        self::assertArrayNotHasKey('input_snapshot_json', $summaries[0]);
        self::assertArrayNotHasKey('result_snapshot_json', $summaries[0]);
        self::assertArrayNotHasKey('input_snapshot', $summaries[0]);
        self::assertArrayNotHasKey('result_snapshot', $summaries[0]);

        $fullRevision = $this->runs->revision($this->supplierId, $revisionId);
        self::assertIsArray($fullRevision['input_snapshot']);
        self::assertIsArray($fullRevision['result_snapshot']);

        $currentRevision = $this->runs->currentRevision($this->supplierId, $runId);
        self::assertIsArray($currentRevision['input_snapshot']);
        self::assertIsArray($currentRevision['result_snapshot']);

        $latestApproved = $this->runs->latestApprovedRevision(
            $this->supplierId,
            $runId,
        );
        self::assertIsArray($latestApproved['input_snapshot']);
        self::assertIsArray($latestApproved['result_snapshot']);
    }

    public function testCancelledUnapprovedRunReopensFromCurrentInputsAsRegularRevision(): void
    {
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-before-cancelled-reopen',
            $this->actors[0],
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-before-cancelled-reopen',
            $this->actors[0],
        );
        $cancelled = $this->service->cancel(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'cancel-before-fresh-reopen',
            $this->actors[0],
            'Po uzamčení byly opraveny mzdové vstupy.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            (int) $run['id'],
            (int) $cancelled->run['row_version'],
            'fresh-reopen-after-cancel',
            $this->actors[1],
            'Zakládám nový snapshot z opravených vstupů.',
        );

        self::assertSame('reopened', $reopened->run['status']);
        self::assertSame(2, $reopened->revision['revision_no']);
        self::assertSame('regular', $reopened->revision['revision_kind']);

        $recalculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $reopened->run['row_version'],
            'calculate-fresh-reopen',
            $this->actors[0],
        );
        self::assertSame(
            120_000,
            $recalculated->revision['result_snapshot']['totals']['source_amount_minor'],
        );
    }

    public function testCancelledCorrectionReopensAgainstApprovedBaselineAsCorrection(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $approvedRevisionId = (int) $approved->revision['id'];
        $this->approvedInput(10_000, 'CORRECTION_RETRY', 'correction');

        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'request-correction-before-cancel',
            $this->actors[2],
            'Oprava podkladů.',
        );
        $firstAttempt = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'first-correction-before-cancel',
            $this->actors[1],
            'První pokus opravy.',
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $firstAttempt->run['row_version'],
            'calculate-correction-before-cancel',
            $this->actors[0],
        );
        $cancelled = $this->service->cancel(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'cancel-correction-attempt',
            $this->actors[0],
            'Podklady korekce je nutné znovu upravit.',
        );

        $retried = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $cancelled->run['row_version'],
            'retry-correction-after-cancel',
            $this->actors[1],
            'Opakovaný pokus opravy.',
        );

        self::assertSame('correction', $retried->revision['revision_kind']);
        self::assertSame($approvedRevisionId, $retried->revision['previous_revision_id']);
        self::assertSame(3, $retried->revision['revision_no']);
        $this->assertRevisionTraceIsValid();
    }

    private function assertRevisionTraceIsValid(): void
    {
        $checks = array_column((new PayrollInvariantService($this->db))->checkAll(), null, 'code');
        self::assertTrue($checks['M4']['checked']);
        self::assertSame([], $checks['M4']['violations']);
    }

    /**
     * Vztah s pravidelnou složkou, ze které za měsíc nevznikl vstup (převzatá
     * měsíční mzda): kontrola to musí pojmenovat a vést na hromadné vytvoření
     * vstupů, ne do seznamu mzdových vstupů, který je pro ten měsíc prázdný.
     */
    public function testEmploymentWithPendingRecurringComponentPointsToQuickInputs(): void
    {
        $pdo = $this->db->pdo();
        $componentId = (int) $pdo->query(
            'SELECT component_id FROM payroll_inputs WHERE id = ' . $this->inputId
        )->fetchColumn();
        $pdo->prepare('DELETE FROM payroll_inputs WHERE supplier_id = ? AND id = ?')
            ->execute([$this->supplierId, $this->inputId]);
        $pdo->prepare(
            'INSERT INTO payroll_recurring_components
                (supplier_id, employment_id, component_id, calculation_kind,
                 amount_minor, valid_from, allocation_rule, is_active)
             VALUES (?, ?, ?, "fixed_amount", 120000, "2026-01-01", "full_month", 1)'
        )->execute([$this->supplierId, $this->employmentId, $componentId]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-pending-recurring',
            $this->actors[0],
        );
        $validations = array_values(array_filter(
            $this->runs->validations($this->supplierId, (int) $locked->revision['id']),
            static fn (array $row): bool => $row['code'] === 'employment_without_inputs',
        ));

        self::assertCount(1, $validations);
        self::assertSame('/payroll/quick-inputs?period=2026-06', $validations[0]['remediation_path']);
        self::assertStringContainsString('pravidelná mzdová složka', (string) $validations[0]['message']);
    }

    /**
     * Vztah má jiný vstup, ale pravidelná složka (měsíční mzda) za měsíc vstup
     * nemá, protože předpis skončil v ručním posouzení. Dřív to běh nehlásil
     * a mzda se tiše nevyplatila; teď to chce výjimku s důvodem.
     */
    public function testPendingRecurringComponentBesideOtherInputsRequiresOverride(): void
    {
        $pdo = $this->db->pdo();
        $componentId = (int) $pdo->query(
            'SELECT component_id FROM payroll_inputs WHERE id = ' . $this->inputId
        )->fetchColumn();
        $pdo->prepare(
            'INSERT INTO payroll_recurring_components
                (supplier_id, employment_id, component_id, calculation_kind,
                 amount_minor, valid_from, allocation_rule, is_active)
             VALUES (?, ?, ?, "fixed_amount", 120000, "2026-01-01", "full_month", 1)'
        )->execute([$this->supplierId, $this->employmentId, $componentId]);

        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-pending-recurring-beside',
            $this->actors[0],
        );
        $validations = array_values(array_filter(
            $this->runs->validations($this->supplierId, (int) $locked->revision['id']),
            static fn (array $row): bool => $row['code'] === 'recurring_component_without_input',
        ));

        self::assertCount(1, $validations);
        self::assertTrue((bool) $validations[0]['requires_override']);
    }

    /**
     * Díra mezi začátkem vedení mezd a zvoleným obdobím: měsíce bez jakéhokoli
     * nezrušeného běhu. Seznam běhů je ukazuje, aby běh nevznikl nad dírou.
     */
    public function testMissingPreviousPeriodsListsMonthsWithoutRunSinceStart(): void
    {
        self::assertSame(
            ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'],
            $this->runs->missingPreviousPeriods($this->supplierId, '2026-06-01'),
        );
        $this->db->pdo()->prepare(
            'INSERT INTO payroll_runs (supplier_id, period_start, payment_date) VALUES (?, "2026-03-01", "2026-04-15")'
        )->execute([$this->supplierId]);
        self::assertSame(
            ['2026-01', '2026-02', '2026-04', '2026-05'],
            $this->runs->missingPreviousPeriods($this->supplierId, '2026-06-01'),
        );
        self::assertSame([], $this->runs->missingPreviousPeriods($this->supplierId, '2026-01-01'));
    }

    /**
     * Nerozhodnutá nepřítomnost v období blokuje běh bez ohledu na druh mzdy.
     *
     * Snímek běhu bere jen schválené nepřítomnosti. U měsíční mzdy nerozhodnutou
     * zachytil předpis mzdy (krácení se bez rozhodnutí spočítat nedá), u hodinové
     * mzdy ji ale běh tiše vynechal: neschválená DPN přes celý měsíc nezastavila
     * nic a mzda se spočítala, jako by žádná nebyla.
     */
    public function testUndecidedAbsenceInPeriodBlocksRunWhateverTheWageKind(): void
    {
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO payroll_absences
                (supplier_id, employment_id, absence_type, date_from, date_to, status, correction_pending)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([$this->supplierId, $this->employmentId, 'dpn', '2026-05-20', '2026-06-30', 'requested', 0]);
        $requestedId = (int) $this->db->pdo()->lastInsertId();
        // Rozhodnutá nepřítomnost mimo období ani zamítnutá v období běh nedrží.
        $insert->execute([$this->supplierId, $this->employmentId, 'vacation', '2026-07-01', '2026-07-03', 'requested', 0]);
        $insert->execute([$this->supplierId, $this->employmentId, 'vacation', '2026-06-10', '2026-06-10', 'rejected', 0]);

        $builder = $this->container->get(PayrollRunSnapshotBuilder::class);
        $pending = static fn (array $validations): array => array_values(array_filter(
            $validations,
            static fn (PayrollRunValidation $validation): bool => $validation->code === 'absence_pending_decision',
        ));

        $blockers = $pending($builder->build($this->supplierId, '2026-06-01', '2026-07-15')->validations);
        self::assertCount(1, $blockers);
        self::assertSame('blocker', $blockers[0]->severity);
        self::assertSame('employment', $blockers[0]->entityType);
        self::assertSame($this->employmentId, $blockers[0]->entityId);

        // Schválená nepřítomnost s rozpracovanou opravou je taky nerozhodnutá.
        $this->db->pdo()->prepare(
            'UPDATE payroll_absences SET status = "approved", correction_pending = 1 WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $requestedId]);
        self::assertCount(1, $pending($builder->build($this->supplierId, '2026-06-01', '2026-07-15')->validations));

        $this->db->pdo()->prepare(
            'UPDATE payroll_absences SET correction_pending = 0 WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $requestedId]);
        self::assertSame([], $pending($builder->build($this->supplierId, '2026-06-01', '2026-07-15')->validations));
    }

    public function testSnapshotValidationBlocksApprovalWithoutChangingReviewedRun(): void
    {
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET status = "draft",
                    component_snapshot_json = NULL,
                    component_snapshot_hash = NULL,
                    approved_by = NULL,
                    approved_at = NULL
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $this->inputId]);
        $run = $this->createRun();
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-with-blocker',
            $this->actors[0],
        );
        $validations = $this->runs->validations(
            $this->supplierId,
            (int) $locked->revision['id'],
        );
        self::assertContains('draft_inputs_present', array_column($validations, 'code'));
        // Jeden problém, jedna hláška: neschválený vstup nehlásí ještě „bez vstupu".
        self::assertNotContains('employment_without_inputs', array_column($validations, 'code'));

        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-with-blocker',
            $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'review-with-blocker',
            $this->actors[1],
        );
        try {
            $this->service->approve(
                $this->supplierId,
                (int) $run['id'],
                (int) $reviewed->run['row_version'],
                'approve-with-blocker',
                $this->actors[2],
            );
            self::fail('Blokující validace nesmí dovolit schválení.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('blokující validace', $e->getMessage());
        }
        self::assertSame(
            'reviewed',
            $this->runs->find($this->supplierId, (int) $run['id'])['status'],
        );
        self::assertSame(
            0,
            (int) $this->scalar(
                'SELECT COUNT(*) FROM payroll_run_commands
                  WHERE supplier_id = ? AND run_id = ? AND command_name = "approve"',
                [$this->supplierId, $run['id']],
            ),
        );
    }

    public function testAuditEventsAreAppendOnlyAtDatabaseBoundary(): void
    {
        $run = $this->createRun();
        $eventId = (int) $this->scalar(
            'SELECT id FROM payroll_run_events
              WHERE supplier_id = ? AND run_id = ? AND event_type = "created"',
            [$this->supplierId, $run['id']],
        );
        self::assertGreaterThan(0, $eventId);

        $this->expectException(PDOException::class);
        $this->db->pdo()->prepare(
            'UPDATE payroll_run_events SET reason = "tamper"
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $eventId]);
    }

    /**
     * C-10 — datum výplaty nemělo horní mez, takže překlep „2027" prošel a
     * navěsil na sebe celý řetěz odvozených zákonných termínů. § 141 odst. 1
     * zákoníku práce: mzda je splatná nejpozději v měsíci NÁSLEDUJÍCÍM po
     * měsíci, ve kterém vzniklo právo na mzdu.
     */
    public function testRejectsPaymentDateBeyondTheFollowingMonth(): void
    {
        // Poslední přípustný den pro období 06/2026 je 31. 7. 2026.
        $run = $this->service->createRun(
            $this->supplierId,
            '2026-06-01',
            '2026-07-31',
            null,
            $this->actors[0],
        );
        self::assertSame('2026-07-31', (string) $run['payment_date']);

        foreach (['2026-08-01', '2027-07-15'] as $tooLate) {
            try {
                $this->service->createRun(
                    $this->supplierId,
                    '2026-06-01',
                    $tooLate,
                    null,
                    $this->actors[0],
                );
                self::fail(
                    "Datum výplaty {$tooLate} mimo § 141 mělo být odmítnuto.",
                );
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString(
                    '§ 141 odst. 1',
                    $exception->getMessage(),
                );
                self::assertStringContainsString(
                    '31. 7. 2026',
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Druhý běh za totéž období s jiným rozsahem účtárny musí varovat.
     *
     * Běh je klíčovaný i na `office_scope_id`, takže s jiným `office_id`
     * vznikne za jeden měsíc druhý a rezervace období tomu nebrání — takhle
     * vznikl duplicitní běh při průchodu rokem 2026. Uzávěrka roku se pak
     * dívá jen na to, jestli je aspoň jeden uzavřený, takže rozdělaný druhý
     * běh projde bez povšimnutí. Zakazovat to nejde (účtárny jsou legitimní),
     * ale účetní se to musí dozvědět při zakládání, ne až u uzávěrky.
     */
    public function testDruhyBehZaObdobiSJinouUctarnouVaruje(): void
    {
        $first = $this->createRun();
        self::assertSame([], $first['warnings'] ?? null);

        $officeId = $this->seedOfficeForDuplicateWarning();
        $second = $this->service->createRun(
            $this->supplierId,
            '2026-06-01',
            '2026-07-15',
            $officeId,
            $this->actors[0],
        );

        $warnings = $second['warnings'] ?? [];
        self::assertCount(1, $warnings);
        self::assertSame(
            'payroll_run_duplicate_period_scope',
            $warnings[0]['code'],
        );
        self::assertStringContainsString(
            '#' . (int) $first['id'],
            $warnings[0]['message'],
        );
        self::assertStringContainsString('06/2026', $warnings[0]['message']);
    }

    private function seedOfficeForDuplicateWarning(): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO payroll_offices (supplier_id, code, name)
             VALUES (?, ?, ?)'
        );
        $stmt->execute([
            $this->supplierId,
            'DUP',
            'Účtárna pro test duplicity',
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * KONTROLA PŘED ZAHÁJENÍM. Čtecí volání seznamu vrátí nálezy k prohlédnutí
     * a samo NIC neudělá — žádný běh, žádnou revizi, žádný zmrazený snímek.
     * Vzor je `GET /payroll/year-close/{year}` s jeho `blockers`.
     */
    /**
     * Chybějící IČO firmy zastaví snímek běhu. Kontrola před během to dřív
     * schovala za „Obnovte stránku"; teď řekne příčinu a odkáže na nastavení.
     */
    public function testReadinessNamesAFixableSnapshotCauseWithItsLink(): void
    {
        $this->db->pdo()->prepare('UPDATE supplier SET ic = "" WHERE id = ?')->execute([$this->supplierId]);

        $readiness = $this->container->get(\MyInvoice\Service\Payroll\Run\PayrollRunReadinessService::class)
            ->inspect($this->supplierId, '2026-06-01', '2026-07-15');

        $codes = array_column($readiness['findings'], 'code');
        self::assertNotContains('readiness_check_failed', $codes);
        $identity = array_values(array_filter(
            $readiness['findings'],
            static fn (array $finding): bool => $finding['code'] === 'employer_identity_incomplete',
        ));
        self::assertCount(1, $identity, json_encode($codes, JSON_THROW_ON_ERROR));
        self::assertSame('/admin/settings', $identity[0]['remediation_path']);
        self::assertStringContainsString('IČO', $identity[0]['message']);
        self::assertSame('blocker', $identity[0]['severity']);
    }

    public function testRunListReportsReadinessWithoutTouchingAnything(): void
    {
        $role = new EffectiveRole(
            90,
            'Syntetická mzdová účetní',
            'staff',
            true,
            [
                'payroll' => AccessLevel::READ->value,
                'payroll.inputs.write' => AccessLevel::WRITE->value,
                'payroll.calculate' => AccessLevel::WRITE->value,
            ],
        );
        $pdo = $this->db->pdo();
        $countRuns = static fn (): int => (int) $pdo
            ->query('SELECT COUNT(*) FROM payroll_runs')->fetchColumn();
        $countRevisions = static fn (): int => (int) $pdo
            ->query('SELECT COUNT(*) FROM payroll_run_revisions')->fetchColumn();
        $runsBefore = $countRuns();
        $revisionsBefore = $countRevisions();

        $response = $this->action->list(
            $this->apiRequest('GET', '/api/payroll/runs?period=2026-06', $role)
                ->withQueryParams(['period' => '2026-06']),
            new Response(),
        );

        self::assertSame(200, $response->getStatusCode());
        $readiness = $this->json($response)['readiness'];
        self::assertIsArray($readiness);
        self::assertSame('2026-06-01', $readiness['period_start']);
        self::assertIsBool($readiness['ready']);
        self::assertIsArray($readiness['findings']);
        self::assertIsBool($readiness['has_findings']);
        foreach ($readiness['findings'] as $finding) {
            self::assertSame([
                'code',
                'severity',
                // Zařazení podle jediné otázky, která účetní zajímá: dá se to
                // opravit potom? A jestli jde o jednorázové nastavení firmy,
                // nebo o práci, která se opakuje každý měsíc.
                'impact',
                'scope',
                'message',
                'remediation_path',
                'count',
                // Kolik záznamů se nálezu týká celkem; `entities` je oříznutý
                // na několik desítek jmen, takže jeho délka počet neříká.
                'entity_total',
                'entities',
                // Trvalé skrytí: jde-li varování skrýt a u koho všeho.
                'hideable',
                'subject_type',
                'subject_ids',
                // Varování, které v běhu čeká na výjimku (schválit do té doby nejde).
                'requires_override',
                // Hromadná oprava ze seznamu zaměstnanců, kterou nález nabízí.
                'bulk_actions',
            ], array_keys($finding));
            self::assertIsList($finding['bulk_actions']);
            self::assertIsInt($finding['entity_total']);
            self::assertGreaterThanOrEqual(count($finding['entities']), $finding['entity_total']);
            self::assertContains($finding['severity'], ['blocker', 'warning', 'info']);
            self::assertContains(
                $finding['impact'],
                ['blocking', 'approval', 'revision', 'anytime'],
            );
            self::assertContains($finding['scope'], ['setup', 'monthly', 'person']);
            self::assertNotSame('', trim((string) $finding['message']));
            foreach ($finding['entities'] as $entity) {
                // Nález MUSÍ umět jmenovat konkrétní věc; `label` je pro to
                // místo, i když ho zrovna tenhle nález nezná.
                self::assertArrayHasKey('label', $entity);
            }
        }
        self::assertSame($runsBefore, $countRuns());
        self::assertSame($revisionsBefore, $countRevisions());
    }

    /**
     * Sloučený krok „Spočítat mzdy" musí být jedno kliknutí, ale DVĚ auditní
     * události. Mezi zámkem a výpočtem se nic lidského nedělo, takže druhé
     * kliknutí byla jen ceremonie — stopa po obou příkazech ale zůstat musí.
     */
    public function testLockAndCalculateIsOneStepWithBothAuditEvents(): void
    {
        $run = $this->createRun();
        $result = $this->service->lockAndCalculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'combined-lock-and-calculate',
            $this->actors[0],
        );

        self::assertSame('draft', $result->from->value);
        self::assertSame('calculated', $result->to->value);
        self::assertSame('calculated', (string) $result->run['status']);
        self::assertNotNull($result->revision);
        self::assertNotNull($result->revision['result_snapshot_json']);

        $history = $this->runs->history($this->supplierId, (int) $run['id']);
        $events = array_map(
            static fn (array $event): string => (string) $event['event_type'],
            $history['events'],
        );
        self::assertContains('lock_inputs', $events);
        self::assertContains('calculate', $events);

        // Opakování s týmž klíčem nesmí spočítat znovu ani přidat druhé
        // události — obě poloviny se vrátí z potvrzenky.
        $replay = $this->service->lockAndCalculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'combined-lock-and-calculate',
            $this->actors[0],
        );
        self::assertTrue($replay->idempotentReplay);
        self::assertSame(
            count($history['events']),
            count($this->runs->history($this->supplierId, (int) $run['id'])['events']),
        );
    }

    /**
     * Schválení jde rovnou ze `calculated` — samostatná kontrola je u jedné
     * účetní druhý podpis téhož člověka. Stopa po ní ale zůstává: revize
     * dostane `reviewed_by` a do historie jde vlastní událost `review`.
     */
    public function testApproveFromCalculatedRecordsImplicitReview(): void
    {
        $run = $this->createRun();
        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'combined-before-approve',
            $this->actors[0],
        );
        self::assertSame('calculated', $calculated->to->value);

        $approved = $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'approve-without-separate-review',
            $this->actors[2],
        );

        self::assertSame('calculated', $approved->from->value);
        self::assertSame('approved', $approved->to->value);
        self::assertNotNull($approved->revision['reviewed_by']);

        $events = array_map(
            static fn (array $event): string => (string) $event['event_type'],
            $this->runs->history($this->supplierId, (int) $run['id'])['events'],
        );
        self::assertContains('review', $events);
        self::assertContains('approve', $events);
    }

    /**
     * B2: vstup schválený AŽ PO otevření opravné revize nesmí schválení
     * tiše minout. Snímek se zmrazil při `reopen`, `calculate` z něj počítá
     * dál, takže doplatek zůstal ve stavu `approved`, revize se schválila bez
     * něj a nikdo na to neupozornil — vstup už nikdy nezamkl žádný běh.
     */
    public function testApprovalOfReopenedRevisionDoesNotSilentlySkipLaterApprovedInput(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'late-input-request-correction',
            $this->actors[2],
            'Zapomenutý příplatek.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'late-input-reopen',
            $this->actors[1],
            'Zapomenutý příplatek.',
        );
        $lateInputId = $this->approvedInput(10_000, 'LATE_BONUS', 'correction');

        $calculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'late-input-calculate',
            $this->actors[0],
        );
        // Přepočet počítá ze zmrazeného snímku — pozdní vstup nevidí.
        self::assertSame(
            120_000,
            $calculated->revision['result_snapshot']['totals']['source_amount_minor'],
        );

        try {
            $this->service->approve(
                $this->supplierId,
                $runId,
                (int) $calculated->run['row_version'],
                'late-input-approve',
                $this->actors[2],
            );
            self::fail('Revize bez později schváleného vstupu se nesmí schválit tiše.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Obnovit podklady', $e->getMessage());
        }
        self::assertSame(
            'approved',
            (string) $this->scalar(
                'SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?',
                [$this->supplierId, $lateInputId],
            ),
        );
        self::assertSame(
            'calculated',
            (string) $this->runs->find($this->supplierId, $runId)['status'],
        );
    }

    /**
     * B2 — cesta ven: „Obnovit podklady" převezme pozdní vstup do otevřené
     * opravné revize, přepočet ho vezme a schválení ho zamkne.
     */
    public function testRefreshInputsTakesLaterApprovedInputIntoReopenedRevision(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $originalRevisionId = (int) $approved->revision['id'];
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'refresh-request-correction',
            $this->actors[2],
            'Zapomenutý příplatek.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'refresh-reopen',
            $this->actors[1],
            'Zapomenutý příplatek.',
        );
        $lateInputId = $this->approvedInput(10_000, 'REFRESH_BONUS', 'correction');
        $calculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'refresh-calculate-stale',
            $this->actors[0],
        );
        $staleRevisionId = (int) $calculated->revision['id'];

        // Seznam běhu varuje s počtem a nabízí obnovu.
        $listed = $this->listedRun($runId);
        self::assertContains('refresh_inputs', $listed['available_commands']);
        self::assertSame(1, $listed['source_drift']['inputs_added']);
        self::assertSame(1, $listed['source_drift']['total']);

        $refreshed = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'refresh-late-bonus',
            $this->actors[0],
        );
        self::assertFalse($refreshed->idempotentReplay);
        self::assertSame('calculated', $refreshed->from->value);
        self::assertSame('reopened', $refreshed->to->value);
        self::assertSame('correction', $refreshed->revision['revision_kind']);
        self::assertSame(3, $refreshed->revision['revision_no']);
        self::assertSame($originalRevisionId, $refreshed->revision['previous_revision_id']);
        $stale = $this->runs->revision($this->supplierId, $staleRevisionId);
        self::assertSame('abandoned', $stale['status']);
        self::assertSame(
            (int) $refreshed->revision['id'],
            (int) $stale['superseded_by_revision_id'],
        );
        // Opravná revize vstupy nezamyká, ať je jde opravit; zámek přijde se schválením.
        self::assertSame(
            'approved',
            (string) $this->scalar(
                'SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?',
                [$this->supplierId, $lateInputId],
            ),
        );

        // Idempotence: týž klíč vrátí týž výsledek a nezaloží další revizi.
        $replay = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'refresh-late-bonus',
            $this->actors[0],
        );
        self::assertTrue($replay->idempotentReplay);
        self::assertSame($refreshed->revision['id'], $replay->revision['id']);
        self::assertCount(3, $this->runs->revisions($this->supplierId, $runId));

        $recalculated = $this->service->calculate(
            $this->supplierId,
            $runId,
            (int) $refreshed->run['row_version'],
            'refresh-calculate-fresh',
            $this->actors[0],
        );
        self::assertSame(
            130_000,
            $recalculated->revision['result_snapshot']['totals']['source_amount_minor'],
        );
        self::assertSame(0, $this->listedRun($runId)['source_drift']['total']);

        $approvedCorrection = $this->service->approve(
            $this->supplierId,
            $runId,
            (int) $recalculated->run['row_version'],
            'refresh-approve',
            $this->actors[2],
        );
        self::assertSame('approved', $approvedCorrection->to->value);
        self::assertSame(
            'approved',
            $this->runs->revision($this->supplierId, (int) $approvedCorrection->revision['id'])['status'],
        );
        self::assertNull($this->listedRun($runId)['source_drift']);
        self::assertSame(
            'locked',
            (string) $this->scalar(
                'SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?',
                [$this->supplierId, $lateInputId],
            ),
        );

        $refreshEvents = array_values(array_filter(
            $this->runs->events($this->supplierId, $runId),
            static fn (array $event): bool => $event['event_type'] === 'refresh_inputs',
        ));
        self::assertCount(1, $refreshEvents);
        self::assertSame('calculated', $refreshEvents[0]['from_status']);
        self::assertSame('reopened', $refreshEvents[0]['to_status']);
    }

    /**
     * Obnova jen u otevřené revize vlastní firmy, se stejnými branami jako
     * sloučený krok; řádná revize zůstává řádnou a vrací se do `inputs_locked`.
     */
    public function testRefreshInputsIsTenantScopedGuardedAndOnlyForOpenRevision(): void
    {
        $run = $this->createRun();
        try {
            $this->service->refreshInputs(
                $this->supplierId,
                (int) $run['id'],
                (int) $run['row_version'],
                'refresh-draft-run',
                $this->actors[0],
            );
            self::fail('Koncept nemá snímek, který by šlo obnovit.');
        } catch (\DomainException) {
            self::addToAssertionCount(1);
        }

        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'refresh-guard-calculate',
            $this->actors[0],
        );
        try {
            $this->service->refreshInputs(
                $this->otherSupplierId,
                (int) $run['id'],
                (int) $calculated->run['row_version'],
                'refresh-foreign-service',
                $this->actors[0],
            );
            self::fail('Cizí firma nesmí obnovit podklady běhu.');
        } catch (\OutOfBoundsException) {
            self::addToAssertionCount(1);
        }

        $foreign = $this->action->command(
            $this->apiRequest(
                'POST',
                "/api/payroll/runs/{$run['id']}/commands/refresh_inputs",
                $this->payrollRole(),
            )->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->otherSupplierId)
                ->withHeader('Idempotency-Key', 'refresh-foreign-action')
                ->withParsedBody(['row_version' => (int) $calculated->run['row_version']]),
            new Response(),
            ['id' => (string) $run['id'], 'command' => 'refresh_inputs'],
        );
        self::assertSame(404, $foreign->getStatusCode());

        $calculateOnly = new EffectiveRole(
            94,
            'Syntetická účetní bez zápisu vstupů',
            'staff',
            true,
            [
                'payroll' => AccessLevel::READ->value,
                'payroll.calculate' => AccessLevel::WRITE->value,
            ],
        );
        $forbidden = $this->action->command(
            $this->apiRequest(
                'POST',
                "/api/payroll/runs/{$run['id']}/commands/refresh_inputs",
                $calculateOnly,
            )->withHeader('Idempotency-Key', 'refresh-without-inputs-write')
                ->withParsedBody(['row_version' => (int) $calculated->run['row_version']]),
            new Response(),
            ['id' => (string) $run['id'], 'command' => 'refresh_inputs'],
        );
        self::assertSame(403, $forbidden->getStatusCode());

        // Obnova bez nové skutečnosti revizi nezakládá (viz test níž), tady
        // musí mít podklady co převzít.
        $this->approvedInput(10_000, 'REFRESH_GUARD_BONUS', 'manual');
        $refreshedRun = $this->command(
            $this->payrollRole(),
            (int) $run['id'],
            'refresh_inputs',
            (int) $calculated->run['row_version'],
        );
        self::assertSame('inputs_locked', $refreshedRun['status']);
        $current = $this->runs->currentRevision($this->supplierId, (int) $run['id']);
        self::assertSame('regular', $current['revision_kind']);
        self::assertSame(2, $current['revision_no']);
        self::assertSame((int) $calculated->revision['id'], $current['previous_revision_id']);

        $recalculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $refreshedRun['row_version'],
            'refresh-guard-recalculate',
            $this->actors[0],
        );
        $approved = $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $recalculated->run['row_version'],
            'refresh-guard-approve',
            $this->actors[2],
        );
        $this->expectException(\DomainException::class);
        $this->service->refreshInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $approved->run['row_version'],
            'refresh-approved-run',
            $this->actors[0],
        );
    }

    /**
     * Obnova podkladů bez nové skutečnosti nezakládá revizi. Dřív přibyla
     * zahozená revize při každém kliknutí (i dvojkliku) se stejným otiskem
     * vstupů jako revize, kterou nahradila.
     */
    public function testRefreshInputsWithoutChangeKeepsTheOpenRevision(): void
    {
        $run = $this->createRun();
        $runId = (int) $run['id'];
        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            $runId,
            (int) $run['row_version'],
            'unchanged-refresh-calculate',
            $this->actors[0],
        );
        $revisionId = (int) $calculated->revision['id'];
        $version = (int) $calculated->run['row_version'];

        $first = $this->service->refreshInputs($this->supplierId, $runId, $version, 'unchanged-refresh-first', $this->actors[0]);
        // Dvojklik: druhý požadavek se stejnou verzí a jiným klíčem.
        $second = $this->service->refreshInputs($this->supplierId, $runId, $version, 'unchanged-refresh-second', $this->actors[0]);

        foreach ([$first, $second] as $result) {
            self::assertFalse($result->idempotentReplay);
            self::assertSame('inputs_unchanged', $result->outcome?->outcome);
            self::assertSame('calculated', $result->from->value);
            self::assertSame('calculated', $result->to->value);
            self::assertSame($revisionId, (int) $result->revision['id']);
            self::assertSame($version, (int) $result->run['row_version']);
        }
        self::assertCount(1, $this->runs->revisions($this->supplierId, $runId));
        self::assertSame('calculated', $this->runs->revision($this->supplierId, $revisionId)['status']);
        $events = array_values(array_filter(
            $this->runs->events($this->supplierId, $runId),
            static fn (array $event): bool => $event['event_type'] === 'refresh_inputs',
        ));
        self::assertCount(2, $events);
        self::assertTrue($events[0]['metadata']['inputs_unchanged']);
        self::assertSame($revisionId, $events[0]['revision_id']);

        $replay = $this->service->refreshInputs($this->supplierId, $runId, $version, 'unchanged-refresh-first', $this->actors[0]);
        self::assertTrue($replay->idempotentReplay);
        self::assertSame('inputs_unchanged', $replay->outcome?->outcome);

        // Výsledek dál platí: běh jde schválit bez přepočtu.
        $approved = $this->service->approve($this->supplierId, $runId, $version, 'unchanged-refresh-approve', $this->actors[2]);
        self::assertSame($revisionId, (int) $approved->revision['id']);
    }

    /** Skutečná změna podkladů revizi založí; další obnova bez změny už ne. */
    public function testRefreshInputsCreatesRevisionOnlyForRealChange(): void
    {
        $run = $this->createRun();
        $runId = (int) $run['id'];
        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            $runId,
            (int) $run['row_version'],
            'changed-refresh-calculate',
            $this->actors[0],
        );
        $this->approvedInput(10_000, 'CHANGED_REFRESH_BONUS', 'manual');
        $changed = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'changed-refresh-new',
            $this->actors[0],
        );
        self::assertNull($changed->outcome);
        self::assertSame('inputs_locked', $changed->to->value);
        self::assertSame(2, (int) $changed->revision['revision_no']);

        $again = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $changed->run['row_version'],
            'changed-refresh-again',
            $this->actors[0],
        );
        self::assertSame('inputs_unchanged', $again->outcome?->outcome);
        self::assertSame('inputs_locked', $again->to->value);
        self::assertSame((int) $changed->revision['id'], (int) $again->revision['id']);
        self::assertCount(2, $this->runs->revisions($this->supplierId, $runId));
    }

    /**
     * Obnova v otevřené opravě hned po znovuotevření: podklady jsou tytéž,
     * opravná revize zůstává (dřív revize navíc se stejným otiskem).
     */
    public function testRefreshInputsWithoutChangeKeepsOpenCorrectionRevision(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $requested = $this->service->requestCorrection(
            $this->supplierId,
            $runId,
            (int) $approved->run['row_version'],
            'unchanged-correction-request',
            $this->actors[2],
            'Kontrola opravy bez změny.',
        );
        $reopened = $this->service->reopen(
            $this->supplierId,
            $runId,
            (int) $requested->run['row_version'],
            'unchanged-correction-reopen',
            $this->actors[1],
            'Kontrola opravy bez změny.',
        );
        $refreshed = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $reopened->run['row_version'],
            'unchanged-correction-refresh',
            $this->actors[0],
        );
        self::assertSame('inputs_unchanged', $refreshed->outcome?->outcome);
        self::assertSame('reopened', $refreshed->to->value);
        self::assertSame((int) $reopened->revision['id'], (int) $refreshed->revision['id']);
        self::assertSame('correction', $refreshed->revision['revision_kind']);
        self::assertCount(2, $this->runs->revisions($this->supplierId, $runId));
        self::assertSame(
            'approved',
            $this->runs->revision($this->supplierId, (int) $approved->revision['id'])['status'],
        );
    }

    /**
     * Otisk vstupů nálezy snímku nezahrnuje. Nový neschválený vstup data osob
     * nezmění, ale blokátor ano: obnova ho musí do revize převzít, jinak by
     * v ní zůstaly staré kontroly.
     */
    public function testRefreshInputsWithChangedFindingsCreatesRevision(): void
    {
        $run = $this->createRun();
        $runId = (int) $run['id'];
        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            $runId,
            (int) $run['row_version'],
            'findings-refresh-calculate',
            $this->actors[0],
        );
        $draftId = $this->approvedInput(10_000, 'FINDINGS_REFRESH_DRAFT', 'manual');
        $this->db->pdo()->prepare(
            'UPDATE payroll_inputs SET status = "draft", approved_by = NULL, approved_at = NULL
              WHERE supplier_id = ? AND id = ?'
        )->execute([$this->supplierId, $draftId]);

        $refreshed = $this->service->refreshInputs(
            $this->supplierId,
            $runId,
            (int) $calculated->run['row_version'],
            'findings-refresh',
            $this->actors[0],
        );
        self::assertNull($refreshed->outcome);
        self::assertSame(2, (int) $refreshed->revision['revision_no']);
        self::assertContains(
            'draft_inputs_present',
            array_column($this->runs->validations($this->supplierId, (int) $refreshed->revision['id']), 'code'),
        );
    }

    /**
     * „Zahodit opravu" vrací běh na schválenou revizi: opravné revize se zahodí
     * se schválenou jako nástupcem, ukazatel revize klesne na schválenou,
     * vstupy schválené revize se znovu zamknou, vstup zadaný v opravě zůstane
     * odemčený pro příští opravu a běh se vrátí do stavu před žádostí.
     */
    public function testDiscardCorrectionReturnsRunToApprovedRevision(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $approvedRevisionId = (int) $approved->revision['id'];
        $approvedNo = (int) $approved->revision['revision_no'];
        $requested = $this->service->requestCorrection($this->supplierId, $runId, (int) $approved->run['row_version'], 'discard-request', $this->actors[2], 'Oprava, kterou nakonec nechceme.');
        $reopened = $this->service->reopen($this->supplierId, $runId, (int) $requested->run['row_version'], 'discard-reopen', $this->actors[1], 'Oprava, kterou nakonec nechceme.');
        self::assertSame('approved', $this->scalar('SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?', [$this->supplierId, $this->inputId]));
        $wrongInputId = $this->approvedInput(10_000, 'DISCARD_WRONG_BONUS', 'manual');
        $refreshed = $this->service->refreshInputs($this->supplierId, $runId, (int) $reopened->run['row_version'], 'discard-refresh', $this->actors[0]);
        $calculated = $this->service->calculate($this->supplierId, $runId, (int) $refreshed->run['row_version'], 'discard-calculate', $this->actors[0]);
        self::assertContains('discard_correction', $this->listedRun($runId)['available_commands']);

        $discarded = $this->service->discardCorrection($this->supplierId, $runId, (int) $calculated->run['row_version'], 'discard-run', $this->actors[2], 'Oprava nebyla potřeba.');

        self::assertFalse($discarded->idempotentReplay);
        self::assertSame('calculated', $discarded->from->value);
        self::assertSame('approved', $discarded->to->value);
        self::assertSame('correction_discarded', $discarded->outcome?->outcome);
        self::assertSame($approvedNo, $discarded->outcome->details['restored_revision_no']);
        // Revizi 2 zahodila už obnova podkladů (nástupce revize 3), zahodí se jen 3.
        self::assertSame(1, $discarded->outcome->details['discarded_revision_count']);
        self::assertSame(1, $discarded->outcome->details['source_changes_since_approval']);
        self::assertSame($approvedRevisionId, (int) $discarded->revision['id']);
        self::assertSame($approvedNo, (int) $discarded->run['current_revision_no']);
        self::assertSame($approvedRevisionId, (int) $this->runs->currentRevision($this->supplierId, $runId)['id']);
        foreach ($this->runs->revisions($this->supplierId, $runId) as $revision) {
            if ((int) $revision['revision_no'] === $approvedNo) {
                self::assertSame('approved', $revision['status']);
                continue;
            }
            self::assertSame('abandoned', $revision['status']);
            self::assertSame(
                (int) $revision['id'] === (int) $refreshed->revision['id'] ? $approvedRevisionId : (int) $refreshed->revision['id'],
                (int) $this->scalar(
                    'SELECT superseded_by_revision_id FROM payroll_run_revisions WHERE supplier_id = ? AND id = ?',
                    [$this->supplierId, (int) $revision['id']],
                ),
            );
        }
        self::assertSame('locked', $this->scalar('SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?', [$this->supplierId, $this->inputId]));
        self::assertSame('approved', $this->scalar('SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?', [$this->supplierId, $wrongInputId]));
        self::assertSame($approvedRevisionId, (int) $this->scalar('SELECT summary_revision_id FROM payroll_runs WHERE supplier_id = ? AND id = ?', [$this->supplierId, $runId]));
        $events = $this->runs->events($this->supplierId, $runId);
        $last = $events[array_key_last($events)];
        self::assertSame('discard_correction', $last['event_type']);
        self::assertSame($approvedRevisionId, $last['revision_id']);
        self::assertSame('Oprava nebyla potřeba.', $last['reason']);
        self::assertSame([(int) $refreshed->revision['id']], $last['metadata']['discarded_revision_ids']);
        $this->assertRevisionTraceIsValid();

        $replay = $this->service->discardCorrection($this->supplierId, $runId, (int) $calculated->run['row_version'], 'discard-run', $this->actors[2], 'Oprava nebyla potřeba.');
        self::assertTrue($replay->idempotentReplay);
        self::assertSame('correction_discarded', $replay->outcome?->outcome);

        $listed = $this->listedRun($runId);
        self::assertSame('approved', $listed['status']);
        self::assertNotContains('discard_correction', $listed['available_commands']);
        self::assertContains('request_correction', $listed['available_commands']);

        // Další oprava navazuje číslem na nejvyšší revizi a vezme vstup z opravy.
        $requestedAgain = $this->service->requestCorrection($this->supplierId, $runId, (int) $discarded->run['row_version'], 'discard-request-2', $this->actors[2], 'Teď už oprava doopravdy.');
        $reopenedAgain = $this->service->reopen($this->supplierId, $runId, (int) $requestedAgain->run['row_version'], 'discard-reopen-2', $this->actors[1], 'Teď už oprava doopravdy.');
        self::assertSame(4, (int) $reopenedAgain->revision['revision_no']);
        self::assertSame($approvedRevisionId, (int) $reopenedAgain->revision['previous_revision_id']);
        self::assertSame('correction', $reopenedAgain->revision['revision_kind']);
    }

    /** Zahodit jde jen otevřenou opravu; řádnou revizi ani schválený běh ne. */
    public function testDiscardCorrectionIsOnlyForOpenCorrection(): void
    {
        $run = $this->createRun();
        $calculated = $this->service->lockAndCalculate($this->supplierId, (int) $run['id'], (int) $run['row_version'], 'discard-regular-calc', $this->actors[0]);
        try {
            $this->service->discardCorrection($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'discard-regular', $this->actors[0]);
            self::fail('Řádná revize nemá schválený základ, na který by se šlo vrátit.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('discard_correction', $e->getMessage());
        }
        self::assertNotContains('discard_correction', $this->listedRun((int) $run['id'])['available_commands']);
        $approved = $this->service->approve($this->supplierId, (int) $run['id'], (int) $calculated->run['row_version'], 'discard-regular-approve', $this->actors[2]);
        $this->expectException(\DomainException::class);
        $this->service->discardCorrection($this->supplierId, (int) $run['id'], (int) $approved->run['row_version'], 'discard-approved', $this->actors[0]);
    }

    /**
     * Guard `payroll_runs` (migrace 2338) pustí pokles ukazatele revize jen na
     * schválenou revizi, nad kterou je vše zahozené. Jinak dál odmítá.
     */
    public function testRevisionPointerMayOnlyFallToApprovedRevisionWithAbandonedAbove(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $requested = $this->service->requestCorrection($this->supplierId, $runId, (int) $approved->run['row_version'], 'pointer-request', $this->actors[2], 'Kontrola guardu ukazatele.');
        $reopened = $this->service->reopen($this->supplierId, $runId, (int) $requested->run['row_version'], 'pointer-reopen', $this->actors[1], 'Kontrola guardu ukazatele.');

        // Nad schválenou revizí leží živá opravná revize.
        $this->assertPointerRejected($runId, 1);
        // Revize 0 neexistuje.
        $this->assertPointerRejected($runId, 0);

        $discarded = $this->service->discardCorrection($this->supplierId, $runId, (int) $reopened->run['row_version'], 'pointer-discard', $this->actors[2]);
        self::assertSame(1, (int) $discarded->run['current_revision_no']);
        $this->assertPointerRejected($runId, 0);

        // Po schválení další opravy: na odsunutou ani zahozenou revizi ne.
        $requestedAgain = $this->service->requestCorrection($this->supplierId, $runId, (int) $discarded->run['row_version'], 'pointer-request-2', $this->actors[2], 'Kontrola guardu ukazatele.');
        $reopenedAgain = $this->service->reopen($this->supplierId, $runId, (int) $requestedAgain->run['row_version'], 'pointer-reopen-2', $this->actors[1], 'Kontrola guardu ukazatele.');
        $calculated = $this->service->calculate($this->supplierId, $runId, (int) $reopenedAgain->run['row_version'], 'pointer-calculate-2', $this->actors[0]);
        $this->service->approve($this->supplierId, $runId, (int) $calculated->run['row_version'], 'pointer-approve-2', $this->actors[2]);
        self::assertSame(3, (int) $this->runs->find($this->supplierId, $runId)['current_revision_no']);
        $this->assertPointerRejected($runId, 2);
        $this->assertPointerRejected($runId, 1);
    }

    private function assertPointerRejected(int $runId, int $revisionNo): void
    {
        try {
            $this->db->pdo()->prepare(
                'UPDATE payroll_runs SET current_revision_no = ? WHERE supplier_id = ? AND id = ?'
            )->execute([$revisionNo, $this->supplierId, $runId]);
            self::fail("Ukazatel revize nesmí klesnout na {$revisionNo}.");
        } catch (\PDOException $e) {
            self::assertStringContainsString('revision pointer must not go backwards', $e->getMessage());
        }
    }

    /** HTTP: „Zahodit opravu" s právem `payroll.review`, bez něj 403. */
    public function testDiscardCorrectionAction(): void
    {
        $approved = $this->approveInitialRun();
        $runId = (int) $approved->run['id'];
        $requested = $this->service->requestCorrection($this->supplierId, $runId, (int) $approved->run['row_version'], 'action-discard-request', $this->actors[2], 'Oprava přes API.');
        $reopened = $this->service->reopen($this->supplierId, $runId, (int) $requested->run['row_version'], 'action-discard-reopen', $this->actors[1], 'Oprava přes API.');

        $withoutReview = new EffectiveRole(
            95,
            'Syntetická účetní bez kontroly mezd',
            'staff',
            true,
            [
                'payroll' => AccessLevel::READ->value,
                'payroll.calculate' => AccessLevel::WRITE->value,
                'payroll.inputs.write' => AccessLevel::WRITE->value,
            ],
        );
        $forbidden = $this->action->command(
            $this->apiRequest('POST', "/api/payroll/runs/{$runId}/commands/discard_correction", $withoutReview)
                ->withHeader('Idempotency-Key', 'action-discard-forbidden')
                ->withParsedBody(['row_version' => (int) $reopened->run['row_version']]),
            new Response(),
            ['id' => (string) $runId, 'command' => 'discard_correction'],
        );
        self::assertSame(403, $forbidden->getStatusCode(), (string) $forbidden->getBody());

        $response = $this->action->command(
            $this->apiRequest('POST', "/api/payroll/runs/{$runId}/commands/discard_correction", $this->payrollRole())
                ->withHeader('Idempotency-Key', 'action-discard')
                ->withParsedBody(['row_version' => (int) $reopened->run['row_version']]),
            new Response(),
            ['id' => (string) $runId, 'command' => 'discard_correction'],
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame('reopened', $body['from_status']);
        self::assertSame('approved', $body['to_status']);
        self::assertSame('correction_discarded', $body['outcome']['outcome']);
        self::assertSame((int) $approved->revision['revision_no'], (int) $body['run']['current_revision_no']);

        // Schválený běh opravu nemá: 422 s hláškou, ne 500.
        $again = $this->action->command(
            $this->apiRequest('POST', "/api/payroll/runs/{$runId}/commands/discard_correction", $this->payrollRole())
                ->withHeader('Idempotency-Key', 'action-discard-again')
                ->withParsedBody(['row_version' => (int) $body['run']['row_version']]),
            new Response(),
            ['id' => (string) $runId, 'command' => 'discard_correction'],
        );
        self::assertSame(422, $again->getStatusCode(), (string) $again->getBody());
    }

    /** HTTP: dvojklik na „Obnovit podklady" (dva klíče, tatáž verze) = jedna revize. */
    public function testRefreshInputsActionDoubleClickDoesNotCreateRevisions(): void
    {
        $run = $this->createRun();
        $runId = (int) $run['id'];
        $calculated = $this->service->lockAndCalculate(
            $this->supplierId,
            $runId,
            (int) $run['row_version'],
            'action-unchanged-calculate',
            $this->actors[0],
        );
        foreach (['action-unchanged-1', 'action-unchanged-2'] as $key) {
            $response = $this->action->command(
                $this->apiRequest('POST', "/api/payroll/runs/{$runId}/commands/refresh_inputs", $this->payrollRole())
                    ->withHeader('Idempotency-Key', $key)
                    ->withParsedBody(['row_version' => (int) $calculated->run['row_version']]),
                new Response(),
                ['id' => (string) $runId, 'command' => 'refresh_inputs'],
            );
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $body = $this->json($response);
            self::assertSame('inputs_unchanged', $body['outcome']['outcome']);
            self::assertSame('calculated', $body['to_status']);
            self::assertSame(1, (int) $body['run']['current_revision_no']);
        }
        self::assertCount(1, $this->runs->revisions($this->supplierId, $runId));
    }

    /** @return array<string,mixed> */
    private function listedRun(int $runId): array
    {
        $response = $this->action->list(
            $this->apiRequest('GET', '/api/payroll/runs?period=2026-06', $this->payrollRole())
                ->withQueryParams(['period' => '2026-06']),
            new Response(),
        );
        self::assertSame(200, $response->getStatusCode());
        foreach ($this->json($response)['runs'] as $run) {
            if ((int) $run['id'] === $runId) {
                return $run;
            }
        }
        self::fail("Běh {$runId} v seznamu chybí.");
    }

    private function createRun(?int $officeId = null): array
    {
        return $this->service->createRun(
            $this->supplierId,
            '2026-06-01',
            '2026-07-15',
            $officeId,
            $this->actors[0],
        );
    }

    private function approveInitialRun(?int $officeId = null): \MyInvoice\Service\Payroll\Run\PayrollRunCommandResult
    {
        $run = $this->createRun($officeId);
        $suffix = $officeId === null ? '' : "-office-{$officeId}";
        $locked = $this->service->lockInputs(
            $this->supplierId,
            (int) $run['id'],
            (int) $run['row_version'],
            'lock-for-correction' . $suffix,
            $this->actors[0],
        );
        $calculated = $this->service->calculate(
            $this->supplierId,
            (int) $run['id'],
            (int) $locked->run['row_version'],
            'calculate-for-correction' . $suffix,
            $this->actors[0],
        );
        $reviewed = $this->service->review(
            $this->supplierId,
            (int) $run['id'],
            (int) $calculated->run['row_version'],
            'review-for-correction' . $suffix,
            $this->actors[1],
        );
        return $this->service->approve(
            $this->supplierId,
            (int) $run['id'],
            (int) $reviewed->run['row_version'],
            'approve-for-correction' . $suffix,
            $this->actors[2],
        );
    }

    private function employmentOfficeId(): int
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT office_id FROM payroll_employments WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$this->supplierId, $this->employmentId]);

        return (int) $statement->fetchColumn();
    }

    private function inputStatus(): string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT status FROM payroll_inputs WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$this->supplierId, $this->inputId]);

        return (string) $statement->fetchColumn();
    }

    private function createActor(string $suffix): int
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO users
                (email, password_hash, name, role, locale, is_active)
             VALUES (?, ?, ?, "readonly", "cs", 1)'
        );
        $stmt->execute([
            "mz09-{$suffix}-" . bin2hex(random_bytes(4)) . '@invalid.example',
            '$2y$10$uses.only.synthetic.placeholder.hash00000000000000000',
            "Synthetic {$suffix}",
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array{int,int} */
    private function employment(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_employees
                (supplier_id, full_name, taxpayer_type, is_active)
             VALUES (?, "Synthetic Payroll Run Person", "employee", 1)'
        )->execute([$this->supplierId]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employee_profiles
                (supplier_id, employee_id, profile_status)
             VALUES (?, ?, "ready")'
        )->execute([$this->supplierId, $employeeId]);
        $pdo->prepare(
            'INSERT INTO payroll_offices (supplier_id, code, name, is_active)
             VALUES (?, "MZ09", "Syntetická účtárna", 1)'
        )->execute([$this->supplierId]);
        $officeId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_office_registration_versions
                (supplier_id, office_id, effective_from,
                 social_security_variable_symbol, source_reference)
             VALUES (?, ?, "2026-01-01", "0012345678", "synthetic:run-persistence")'
        )->execute([$this->supplierId, $officeId]);
        $pdo->prepare(
            'INSERT INTO payroll_employments
                (supplier_id, employee_id, office_id, code, relation_type, status,
                 start_date, actual_start_date, is_primary)
             VALUES (?, ?, ?, "SYN-MZ09", "employment", "active",
                     "2026-01-01", "2026-01-01", 1)'
        )->execute([$this->supplierId, $employeeId, $officeId]);
        $employmentId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payroll_employment_terms
                (supplier_id, employment_id, office_id, effective_from,
                 planned_start_on,
                 actual_start_on, weekly_hours, workload_basis_points,
                 social_insurance_participation,
                 health_insurance_participation, tax_regime,
                 tax_declaration_signed, is_primary)
             VALUES (?, ?, ?, "2026-01-01", "2026-01-01", "2026-01-01",
                     40, 10000, "automatic", "automatic", "advance", 1, 1)'
        )->execute([$this->supplierId, $employmentId, $officeId]);
        return [$employeeId, $employmentId];
    }

    /** Druhý (měsíční) vztah ve stejné účtárně. @return array{int,int} */
    private function colleagueEmployment(): array
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO payroll_employees (supplier_id, full_name, taxpayer_type, is_active) VALUES (?, "Synthetic Monthly Colleague", "employee", 1)')->execute([$this->supplierId]);
        $employeeId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO payroll_employee_profiles (supplier_id, employee_id, profile_status) VALUES (?, ?, "ready")')->execute([$this->supplierId, $employeeId]);
        $officeId = $this->employmentOfficeId();
        $pdo->prepare('INSERT INTO payroll_employments (supplier_id, employee_id, office_id, code, relation_type, status, start_date, actual_start_date, is_primary) VALUES (?, ?, ?, "SYN-MZ09-M", "employment", "active", "2026-01-01", "2026-01-01", 1)')->execute([$this->supplierId, $employeeId, $officeId]);
        $employmentId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO payroll_employment_terms (supplier_id, employment_id, office_id, effective_from, planned_start_on, actual_start_on, weekly_hours, workload_basis_points, social_insurance_participation, health_insurance_participation, tax_regime, tax_declaration_signed, is_primary) VALUES (?, ?, ?, "2026-01-01", "2026-01-01", "2026-01-01", 40, 10000, "automatic", "automatic", "advance", 1, 1)')->execute([$this->supplierId, $employmentId, $officeId]);
        $pdo->prepare('INSERT INTO payroll_enforcement_person_month_evidence (supplier_id, employee_id, period_start, claim_register_evidence_complete, dependants_evidence_complete, spouse_evidence_complete, pension_evidence, updated_by) VALUES (?, ?, "2026-06-01", 1, 1, 1, "none", ?)')->execute([$this->supplierId, $employeeId, $this->actors[0]]);
        $this->statutoryEvidence($employeeId);
        return [$employeeId, $employmentId];
    }

    private function statutoryEvidence(int $employeeId): void
    {
        $pdo = $this->db->pdo();
        $pdo->prepare('INSERT INTO payroll_person_tax_declarations (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "signed", "2026-01-01", "synthetic:tax")')->execute([$this->supplierId, $employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_tax_residences (supplier_id, employee_id, residence, country_code, effective_from, evidence_reference) VALUES (?, ?, "czech-resident", "CZ", "2026-01-01", "synthetic:residence")')->execute([$this->supplierId, $employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_health_coverage_history (supplier_id, employee_id, jurisdiction, insurer_status, insurer_code, insurer_evidence_reference, effective_from) VALUES (?, ?, "czech_regime_verified", "verified", "111", "synthetic:health", "2026-01-01")')->execute([$this->supplierId, $employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_jurisdictions (supplier_id, employee_id, jurisdiction, a1_status, effective_from) VALUES (?, ?, "czech_regime_verified", "not_applicable", "2026-01-01")')->execute([$this->supplierId, $employeeId]);
        $pdo->prepare('INSERT INTO payroll_person_social_discount_claims (supplier_id, employee_id, status, effective_from, evidence_reference) VALUES (?, ?, "not_claimed", "2026-01-01", NULL)')->execute([$this->supplierId, $employeeId]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $employeeId, 2026, 'social_insurance',
            ['assessment_base_minor_units' => 0], 'synthetic:social-opening', ['verified_zero' => true], 'hourly-social-opening-' . $employeeId, actorUserId: $this->actors[0]);
        $this->statutoryAccumulators->appendOpeningBalance($this->supplierId, $employeeId, 2026, 'income_tax',
            ['completed_months' => 0, 'advance_base_minor_units' => 0, 'withholding_base_minor_units' => 0,
                'advance_tax_minor_units' => 0, 'withholding_tax_minor_units' => 0, 'applied_non_refundable_credits_minor_units' => 0,
                'applied_child_credit_minor_units' => 0, 'tax_bonus_minor_units' => 0, 'bonus_qualifying_income_minor_units' => 0],
            'synthetic:tax-opening', ['verified_zero' => true], 'hourly-tax-opening-' . $employeeId, actorUserId: $this->actors[0]);
    }

    /** Hodinový vztah se schválenými hodinami a výslovně nulovou evidencí příplatků. */
    private function prepareHourlyEmployment(bool $cancelBase = true, int $rate = 20000, int $workedUnits = 480000): void
    {
        $pdo = $this->db->pdo();
        if ($cancelBase) $pdo->prepare('UPDATE payroll_inputs SET status = "cancelled" WHERE supplier_id = ? AND id = ?')->execute([$this->supplierId, $this->inputId]);
        $pdo->prepare('UPDATE payroll_employment_terms SET remuneration_type = "hourly", monthly_gross_minor = NULL, hourly_rate_minor = ?, remuneration_basis_kind = "contract", remuneration_basis = "Syntetická smlouva", weekly_hours = 40, workload_basis_points = 10000 WHERE supplier_id = ? AND employment_id = ?')->execute([$rate, $this->supplierId, $this->employmentId]);
        $this->saveApprovedHours($workedUnits);
        $this->statutoryEvidence($this->employeeId);
        $this->container->get(\MyInvoice\Repository\AccountingModeRepository::class)->record($this->supplierId, '2026-01-01', 'double_entry');
        $pdo->prepare('INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, 2026, "2026-01-01", "2026-12-31", "open")')->execute([$this->supplierId]);
        $this->container->get(\MyInvoice\Service\Accounting\ChartOfAccountsSeeder::class)->seedForSupplier($this->supplierId);
    }

    /** Uloží a schválí ruční souhrn a k němu výslovně nulovou evidenci příplatků. */
    private function saveApprovedHours(int $workedUnits, int $workedDays = 20): void
    {
        $time = $this->container->get(\MyInvoice\Repository\Payroll\PayrollTimeRepository::class);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        if (($month['status'] ?? null) === 'approved') {
            $time->reopenMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], 'Změna doložených hodin.', $this->actors[0]);
            $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        }
        $time->saveManualSummary($this->supplierId, $this->employmentId, '2026-06-01', (int) ($month['row_version'] ?? 0), 'Doložené hodiny', false,
            [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'worked_duration_units' => $workedUnits, 'overtime_duration_units' => 0, 'worked_days' => $workedDays]], $this->actors[0]);
        $month = $time->monthState($this->supplierId, $this->employmentId, '2026-06-01');
        $time->approveMonth($this->supplierId, $this->employmentId, '2026-06-01', (int) $month['row_version'], null, $this->actors[0]);
        $source = (new \MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence($this->db))->loadMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId];
        $repository = new \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository($this->db);
        $saved = $repository->latestMany($this->supplierId, [$this->employmentId], '2026-06-01')[$this->employmentId] ?? null;
        $body = ['row_version' => (int) ($saved['revision_no'] ?? 0), 'reason' => 'Výslovně bez dalších nároků',
            'work_source_hash' => \MyInvoice\Repository\Payroll\PayrollHourlyEvidenceRepository::bindingHash($source),
            'premium_segments' => [['date_from' => '2026-06-01', 'date_to' => '2026-06-30', 'night_duration_units' => 0, 'weekend_duration_units' => 0, 'holiday_work_duration_units' => 0, 'difficult_exposures' => [], 'holiday_work_days' => [], 'overtime_work_days' => []]],
            'nonworked_holidays' => [], 'holiday_time_off_grants' => [], 'overtime_time_off_allocations' => []];
        try {
            $repository->save($this->supplierId, $this->employmentId, '2026-06-01', $body, $this->actors[0], static fn() => null);
        } catch (\MyInvoice\Repository\Payroll\PayrollTimeLockedException) {
            // Zamčené vstupy: doklad se simuluje jako doplněný účetní před obnovou podkladů.
            $payload = \MyInvoice\Service\Payroll\PayrollHourlyEvidenceBody::normalize($body, '2026-06-01');
            $this->db->pdo()->prepare('INSERT INTO payroll_hourly_evidence_revisions (supplier_id, employment_id, period_start, revision_no, work_source_hash, payload_json, content_sha256, reason, created_by) VALUES (?, ?, "2026-06-01", ?, ?, ?, ?, ?, ?)')
                ->execute([$this->supplierId, $this->employmentId, $body['row_version'] + 1, $body['work_source_hash'], CanonicalJson::encode($payload),
                    hash('sha256', CanonicalJson::encode(['work_source_hash' => $body['work_source_hash'], 'payload' => $payload])), $body['reason'], $this->actors[0]]);
        }
    }

    private function approvedInput(
        int $amountMinor,
        string $code,
        string $sourceKind,
        string $enforcementTreatment = 'included',
        ?int $employeeId = null,
        ?int $employmentId = null,
    ): int {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO payroll_component_definitions
                (supplier_id, code, name, component_kind, value_kind,
                 frequency_kind, tax_treatment,
                 social_participation_treatment, social_treatment,
                 health_participation_treatment, health_treatment,
                 average_earning_treatment,
                 enforcement_treatment, jmhz_treatment, statistics_treatment,
                 accounting_debit_code, accounting_credit_code, valid_from)
             VALUES (?, ?, ?, "base_wage", "monetary", "regular", "included",
                     "included", "included", "included", "included",
                     "included", ?, "included",
                     "included", "521", "331", "2026-01-01")'
        )->execute([
            $this->supplierId,
            $code,
            "Synthetic {$code}",
            $enforcementTreatment,
        ]);
        $componentId = (int) $pdo->lastInsertId();
        $snapshot = [
            'code' => $code,
            'name' => "Synthetic {$code}",
            'component_kind' => 'base_wage',
            'value_kind' => 'monetary',
            'frequency_kind' => 'regular',
            'tax_treatment' => 'included',
            'social_participation_treatment' => 'included',
            'social_treatment' => 'included',
            'health_participation_treatment' => 'included',
            'health_treatment' => 'included',
            'average_earning_treatment' => 'included',
            'enforcement_treatment' => $enforcementTreatment,
            'jmhz_treatment' => 'included',
            'statistics_treatment' => 'included',
            'accounting_debit_code' => '521',
            'accounting_credit_code' => '331',
            'annual_limit_minor' => null,
            'component_id' => $componentId,
            'component_row_version' => 1,
            'valid_from' => '2026-01-01',
            'valid_to' => null,
        ];
        $json = CanonicalJson::encode($snapshot);
        $pdo->prepare(
            'INSERT INTO payroll_inputs
                (supplier_id, employee_id, employment_id, component_id,
                 period_start, amount_minor, source_kind, status,
                 component_snapshot_json, component_snapshot_hash,
                 approved_by, approved_at)
             VALUES (?, ?, ?, ?, "2026-06-01", ?, ?, "approved", ?, ?, ?, NOW())'
        )->execute([
            $this->supplierId,
            $employeeId ?? $this->employeeId,
            $employmentId ?? $this->employmentId,
            $componentId,
            $amountMinor,
            $sourceKind,
            $json,
            hash('sha256', $json, true),
            $this->actors[0],
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** @return array<string,mixed> */
    private function employerPolicyInput(
        bool $automaticPostingEnabled = true,
    ): array {
        return [
            'valid_from' => '2026-01-01',
            'valid_to' => null,
            'payday_day' => 10,
            'payday_month_offset' => 1,
            'payday_business_day_rule' => 'previous_business_day',
            'balance_rounding_mode' => 'exact_minor_units',
            'home_office_policy' => 'not_used',
            'travel_expense_policy' => 'not_used',
            'automatic_posting_enabled' => $automaticPostingEnabled,
            'delivery_channel' => 'disabled',
            'delivery_verified_on' => null,
            'source_kind' => 'manual',
            'source_reference' => 'synthetic:payroll-run-policy',
        ];
    }

    private function apiRequest(
        string $method,
        string $uri,
        EffectiveRole $role,
        string $authMethod = 'session',
    ): \Psr\Http\Message\ServerRequestInterface {
        return (new ServerRequestFactory())
            ->createServerRequest($method, $uri)
            ->withAttribute(
                SupplierScopeMiddleware::ATTR_CURRENT_ID,
                $this->supplierId,
            )
            ->withAttribute(AuthMiddleware::ATTR_USER, [
                'id' => $this->actors[0],
                'role' => 'readonly',
            ])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $authMethod)
            ->withAttribute('auth.effective_role', $role);
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
