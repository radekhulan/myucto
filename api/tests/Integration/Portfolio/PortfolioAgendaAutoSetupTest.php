<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Portfolio;

use DateTimeImmutable;
use MyInvoice\Action\Portfolio\PortfolioAgendaAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\UserRoleProfile;
use MyInvoice\Service\Portfolio\PortfolioAgendaService;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Nastavit automaticky: návrhy přehledu agend se uloží jako pravidla jen tam, kde firma
 * žádné uložené pravidlo nemá, v rozsahu práv uživatele a bez zásahu do stavů období.
 */
#[Group('integration')]
final class PortfolioAgendaAutoSetupTest extends TestCase
{
    use IsolatedSupplierTrait;

    private PDO $pdo;
    private PortfolioAgendaService $agendas;
    private PortfolioAgendaAction $action;
    private int $companyA;
    private int $companyB;
    private int $other;
    private int $userId;
    private ServerRequestInterface $request;

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        $this->agendas = $container->get(PortfolioAgendaService::class);
        $this->action = $container->get(PortfolioAgendaAction::class);
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->pdo->beginTransaction();
        $this->companyA = $this->createIsolatedSupplier($this->pdo, $source);
        $this->companyB = $this->createIsolatedSupplier($this->pdo, $source);
        $this->other = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare("UPDATE supplier SET country_id = (SELECT id FROM countries WHERE iso2 = 'CZ'), taxpayer_type = 'po',
            is_vat_payer = 1, vat_period = 'monthly', accounting_mode = 'double_entry', flat_tax_band = 'none',
            oss_enabled = 0, oss_valid_from = NULL, oss_valid_to = NULL WHERE id IN (?, ?, ?)")
            ->execute([$this->companyA, $this->companyB, $this->other]);
        $this->pdo->prepare('UPDATE supplier_vat_status_history SET is_vat_payer = 1 WHERE supplier_id IN (?, ?, ?)')
            ->execute([$this->companyA, $this->companyB, $this->other]);
        $accountant = $this->role('accountant');
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, 'fixture-disabled', 'Fixture', ?, 1)")
            ->execute(['agenda-auto-' . bin2hex(random_bytes(5)) . '@example.invalid', $accountant]);
        $this->userId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role_id) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([$this->userId, $this->companyA, $accountant, $this->userId, $this->companyB, $this->role('readonly')]);
        $this->request = (new ServerRequestFactory())->createServerRequest('POST', '/api/portfolio/agendas/auto-setup')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, $container->get(UserRoleProfile::class)->enrich(['id' => $this->userId, 'is_active' => true]));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testDryRunProposesMonthlyCorporatePayerWithEmployeesOnlyForEditableCompanies(): void
    {
        $this->employment($this->companyA, '2087-03-01', null);
        $this->employment($this->companyB, '2087-01-01', null);

        $result = $this->agendas->autoSetup($this->request, 2087, true);

        self::assertTrue($result['dry_run']);
        self::assertSame([$this->companyA], array_values(array_unique(array_column($result['proposals'], 'company_id'))));
        $byAgenda = $this->byAgenda($result['proposals']);
        self::assertSame([['2087-01-01', true, 'monthly', 'vat']], $byAgenda['vat']);
        self::assertSame([['2087-01-01', true, 'monthly', 'corporate_vat']], $byAgenda['control_report']);
        self::assertSame([['2087-01-01', true, 'yearly', 'corporate_tax']], $byAgenda['corporate_tax']);
        self::assertSame([['2087-01-01', true, 'monthly', 'double_entry']], $byAgenda['accounting']);
        self::assertSame([['2087-01-01', true, 'yearly', 'double_entry']], $byAgenda['closing']);
        self::assertSame([['2087-03-01', true, 'monthly', 'employment']], $byAgenda['payroll']);
        self::assertSame([['2087-03-01', true, 'monthly', 'employment']], $byAgenda['jmhz']);
        self::assertArrayNotHasKey('personal_tax', $byAgenda);
        self::assertArrayNotHasKey('social_insurance', $byAgenda);
        self::assertArrayNotHasKey('summary_report', $byAgenda);
        self::assertSame(count($result['proposals']), $result['rules']);
        self::assertSame(1, $result['companies']);
        self::assertSame(0, $this->ruleCount($this->companyA));

        $board = $this->board()['companies'][0]['agendas'];
        self::assertSame(10, $board['payroll']['total']);
        self::assertSame('employment', $board['payroll']['periods'][0]['default_reason']);
    }

    public function testQuarterlyIndividualPayerGetsQuarterlyVatAndSelfEmployedInsurance(): void
    {
        $this->pdo->prepare("UPDATE supplier SET taxpayer_type = 'fo', vat_period = 'quarterly', accounting_mode = 'tax_evidence' WHERE id = ?")
            ->execute([$this->companyA]);

        $byAgenda = $this->byAgenda($this->agendas->autoSetup($this->request, 2087, true)['proposals']);

        self::assertSame([['2087-01-01', true, 'quarterly', 'vat']], $byAgenda['vat']);
        self::assertSame([['2087-01-01', true, 'quarterly', 'vat']], $byAgenda['control_report']);
        self::assertSame([['2087-01-01', true, 'yearly', 'personal_tax']], $byAgenda['personal_tax']);
        self::assertSame([['2087-01-01', true, 'yearly', 'self_employed']], $byAgenda['social_insurance']);
        self::assertSame([['2087-01-01', true, 'yearly', 'self_employed']], $byAgenda['health_insurance']);
        self::assertArrayNotHasKey('corporate_tax', $byAgenda);
        self::assertArrayNotHasKey('accounting', $byAgenda);

        $this->pdo->prepare("UPDATE supplier SET flat_tax_band = 'band1' WHERE id = ?")->execute([$this->companyA]);
        $flat = $this->byAgenda($this->agendas->autoSetup($this->request, 2087, true)['proposals']);
        self::assertArrayNotHasKey('social_insurance', $flat);
        self::assertArrayNotHasKey('personal_tax', $flat);
    }

    public function testApplyKeepsManualRulesAndPeriodStatesAndIsIdempotent(): void
    {
        self::assertNotNull($this->agendas->saveRule($this->request, $this->companyA, 'vat', [
            'effective_from' => '2087-01-01', 'enabled' => true, 'cadence' => 'quarterly', 'row_version' => 0,
        ]));
        self::assertNotNull($this->agendas->saveRule($this->request, $this->companyA, 'corporate_tax', [
            'effective_from' => '2087-01-01', 'enabled' => false, 'cadence' => 'yearly', 'row_version' => 0,
        ]));
        $this->agendas->savePeriod($this->request, $this->companyA, 'control_report', [
            'period_start' => '2087-02-01', 'cadence' => 'monthly', 'manual_status' => 'waiting', 'note' => 'Fixture', 'row_version' => 0,
        ]);
        $before = $this->rules($this->companyA, ['vat', 'corporate_tax']);
        $states = $this->pdo->query('SELECT * FROM portfolio_agenda_periods WHERE supplier_id = ' . $this->companyA)->fetchAll(PDO::FETCH_ASSOC);

        $result = $this->agendas->autoSetup($this->request, 2087, false);

        self::assertFalse($result['dry_run']);
        self::assertSame([], $result['skipped']);
        $codes = array_column($result['proposals'], 'agenda');
        self::assertNotContains('vat', $codes);
        self::assertNotContains('corporate_tax', $codes);
        self::assertContains('control_report', $codes);
        self::assertContains('accounting', $codes);
        self::assertSame($result['rules'], $this->ruleCount($this->companyA) - 2);
        self::assertSame(0, $this->ruleCount($this->companyB));
        self::assertSame(0, $this->ruleCount($this->other));
        self::assertSame($before, $this->rules($this->companyA, ['vat', 'corporate_tax']));
        self::assertSame($states, $this->pdo->query('SELECT * FROM portfolio_agenda_periods WHERE supplier_id = ' . $this->companyA)->fetchAll(PDO::FETCH_ASSOC));

        $board = $this->board()['companies'][0]['agendas'];
        self::assertSame(4, $board['vat']['total']);
        self::assertSame(0, $board['corporate_tax']['total']);
        self::assertSame(12, $board['control_report']['total']);
        self::assertSame([], array_filter(array_column($board['control_report']['periods'], 'default_reason')));
        self::assertSame('waiting', $board['control_report']['periods'][1]['manual_status']);

        $log = $this->pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE action = 'portfolio_agenda.auto_setup' AND entity_id = ?");
        $log->execute([$this->companyA]);
        self::assertSame(1, (int) $log->fetchColumn());

        $again = $this->agendas->autoSetup($this->request, 2087, false);
        self::assertSame(0, $again['rules']);
        self::assertSame([], $again['proposals']);
        self::assertSame(0, $this->agendas->autoSetup($this->request, 2087, true)['rules']);
    }

    public function testEndedRegistrationAndEmploymentAddDisabledVersion(): void
    {
        $this->pdo->prepare("UPDATE supplier SET vat_period = 'quarterly', taxpayer_type = 'fo' WHERE id = ?")->execute([$this->companyA]);
        $this->pdo->prepare('UPDATE supplier_vat_status_history SET is_vat_payer = 0 WHERE supplier_id = ?')->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer) VALUES
            (?, '2087-04-12', 1), (?, '2087-08-03', 0)")->execute([$this->companyA, $this->companyA]);
        $this->employment($this->companyA, '2087-02-10', '2087-05-31');

        $result = $this->agendas->autoSetup($this->request, 2087, false);
        $byAgenda = $this->byAgenda($result['proposals']);

        self::assertSame([['2087-04-01', true, 'quarterly', 'vat'], ['2087-10-01', false, 'quarterly', 'validity_ended']], $byAgenda['vat']);
        self::assertSame([['2087-02-01', true, 'monthly', 'employment'], ['2087-06-01', false, 'monthly', 'validity_ended']], $byAgenda['payroll']);
        $board = $this->board()['companies'][0]['agendas'];
        self::assertSame(['2087-04-01', '2087-07-01'], array_column($board['vat']['periods'], 'start'));
        self::assertSame(4, $board['payroll']['total']);
        $next = $this->agendas->overview($this->request, 2088, null, new DateTimeImmutable('2088-03-30'))['companies'][0]['agendas'];
        self::assertSame(0, $next['vat']['total']);
    }

    public function testPayrollStatementsSummaryReportAndAdvancesFollowRecords(): void
    {
        $run = $this->payrollRun($this->companyA, '2026-02-01', 1500);
        self::assertGreaterThan(0, $run);
        $this->summaryFiling($this->companyA, 2025, null, 3);
        $this->summaryFiling($this->companyA, 2025, null, 4);
        $this->pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, due_date, amount, status) VALUES
            (?, 'po', 'tax', 2026, 1, '2026-06-15', 1000, 'planned'), (?, 'po', 'tax', 2026, 2, '2026-12-15', 1000, 'planned')")
            ->execute([$this->companyA, $this->companyA]);

        $byAgenda = $this->byAgenda($this->agendas->autoSetup($this->request, 2026, true)['proposals']);

        self::assertSame([['2026-01-01', true, 'yearly', 'payroll_statement'], ['2027-01-01', false, 'yearly', 'statement_abolished']], $byAgenda['payroll_income_tax']);
        self::assertSame([['2026-01-01', true, 'yearly', 'withholding'], ['2027-01-01', false, 'yearly', 'statement_abolished']], $byAgenda['withholding_tax']);
        self::assertSame([['2026-01-01', true, 'quarterly', 'summary_history']], $byAgenda['summary_report']);
        self::assertSame([['2026-01-01', true, 'yearly', 'tax_advances']], $byAgenda['tax_advances']);

        $this->pdo->prepare("UPDATE payroll_runs SET status = 'cancelled' WHERE id = ?")->execute([$run]);
        $this->payrollRun($this->companyA, '2026-03-01', 0);
        $this->summaryFiling($this->companyA, 2025, 12, null);
        $changed = $this->byAgenda($this->agendas->autoSetup($this->request, 2026, true)['proposals']);
        self::assertArrayNotHasKey('withholding_tax', $changed);
        self::assertSame([['2026-01-01', true, 'monthly', 'summary_history']], $changed['summary_report']);

        $saved = $this->agendas->autoSetup($this->request, 2026, false);
        self::assertSame([], $saved['skipped']);
        $board = $this->agendas->overview($this->request, 2026, null, new DateTimeImmutable('2026-12-20'))['companies'][0]['agendas'];
        self::assertSame(1, $board['payroll_income_tax']['total']);
        self::assertSame(12, $board['summary_report']['total']);
        $later = $this->agendas->overview($this->request, 2027, null, new DateTimeImmutable('2027-12-20'))['companies'][0]['agendas'];
        self::assertSame(0, $later['payroll_income_tax']['total']);
    }

    public function testActionValidatesBodyAndRequiresSession(): void
    {
        $invalid = $this->action->autoSetup($this->request->withParsedBody(['year' => '2087', 'dry_run' => true]), new Response());
        self::assertSame(422, $invalid->getStatusCode());
        $flag = $this->action->autoSetup($this->request->withParsedBody(['year' => 2087, 'dry_run' => 'no']), new Response());
        self::assertSame(422, $flag->getStatusCode());

        $preview = $this->action->autoSetup($this->request->withParsedBody(['year' => 2087]), new Response());
        self::assertSame(200, $preview->getStatusCode());
        $body = json_decode((string) $preview->getBody(), true);
        $data = $body['data'] ?? $body;
        self::assertTrue($data['dry_run']);
        self::assertNotSame([], $data['proposals']);
        self::assertSame(0, $this->ruleCount($this->companyA));

        $token = $this->action->autoSetup($this->request->withAttribute(AuthMiddleware::ATTR_METHOD, 'api_token')
            ->withParsedBody(['year' => 2087, 'dry_run' => false]), new Response());
        self::assertSame(403, $token->getStatusCode());
        self::assertSame(0, $this->ruleCount($this->companyA));
    }

    /** @return array<string,list<array{string,bool,string,string}>> */
    private function byAgenda(array $proposals): array
    {
        $result = [];
        foreach ($proposals as $proposal) {
            self::assertSame($this->companyA, $proposal['company_id']);
            $result[$proposal['agenda']][] = [$proposal['effective_from'], $proposal['enabled'], $proposal['cadence'], $proposal['reason']];
        }
        return $result;
    }

    private function employment(int $supplierId, string $start, ?string $end): void
    {
        $this->pdo->prepare("INSERT INTO payroll_employees (supplier_id, full_name) VALUES (?, 'Fixture Employee')")->execute([$supplierId]);
        $employee = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO payroll_employments (supplier_id, employee_id, code, relation_type, status, start_date, end_date)
            VALUES (?, ?, ?, 'employment', ?, ?, ?)")
            ->execute([$supplierId, $employee, 'E' . $employee, $end === null ? 'active' : 'ended', $start, $end]);
    }

    private function payrollRun(int $supplierId, string $period, int $withholding): int
    {
        $this->pdo->prepare("INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status, current_revision_no)
            VALUES (?, ?, ?, 'approved', 1)")->execute([$supplierId, $period, $period]);
        $run = (int) $this->pdo->lastInsertId();
        $hash = hash('sha256', 'fixture:' . $run);
        $this->pdo->prepare("INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, status, schema_version,
            ruleset_manifest_hash, input_snapshot_json, input_snapshot_hash, result_snapshot_json, result_snapshot_hash, idempotency_key_hash)
            VALUES (?, ?, 1, 'approved', 'fixture', ?, '{}', ?, '{\"people\":[]}', ?, ?)")
            ->execute([$supplierId, $run, $hash, $hash, $hash, hash('sha256', 'idem:' . $run, true)]);
        $revision = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO payroll_statutory_results (supplier_id, revision_id, calculation_kind, schema_version, result_status,
            ruleset_id, ruleset_hash, input_snapshot_json, input_snapshot_hash, result_snapshot_json, result_snapshot_hash, result_set_hash)
            VALUES (?, ?, 'income_tax', 'fixture', 'calculated', 'fixture', ?, '{}', ?, ?, ?, ?)")
            ->execute([$supplierId, $revision, $hash, $hash, json_encode(['withholding_tax_minor_units' => $withholding]), $hash, $hash]);
        return $run;
    }

    private function summaryFiling(int $supplierId, int $year, ?int $month, ?int $quarter): void
    {
        $this->pdo->prepare("INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, period_quarter,
            xml_content, xml_size_bytes, xml_sha256, validation_status, status, submitted_at)
            VALUES (?, 'dphshv', ?, ?, ?, '<f/>', 4, ?, 'passed', 'accepted', '2026-01-20 10:00:00')")
            ->execute([$supplierId, $year, $month, $quarter, hash('sha256', '<f/>')]);
    }

    private function role(string $key): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM roles WHERE system_key = ?');
        $statement->execute([$key]);
        return (int) $statement->fetchColumn();
    }

    private function ruleCount(int $supplierId): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM portfolio_agenda_rules WHERE supplier_id = ?');
        $count->execute([$supplierId]);
        return (int) $count->fetchColumn();
    }

    private function rules(int $supplierId, array $codes): array
    {
        $statement = $this->pdo->prepare('SELECT agenda_code, effective_from, enabled, cadence, row_version FROM portfolio_agenda_rules
            WHERE supplier_id = ? AND agenda_code IN (?, ?) ORDER BY agenda_code, effective_from');
        $statement->execute([$supplierId, ...$codes]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function board(): array
    {
        return $this->agendas->overview($this->request, 2087, null, new DateTimeImmutable('2087-03-30'));
    }
}
