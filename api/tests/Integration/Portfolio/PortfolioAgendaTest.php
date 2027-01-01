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

#[Group('integration')]
final class PortfolioAgendaTest extends TestCase
{
    use IsolatedSupplierTrait;

    private PDO $pdo;
    private PortfolioAgendaService $agendas;
    private PortfolioAgendaAction $action;
    private int $companyA;
    private int $companyB;
    private int $other;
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
        $accountant = $this->role('accountant');
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, 'fixture-disabled', 'Fixture', ?, 1)")
            ->execute(['agenda-' . bin2hex(random_bytes(5)) . '@example.invalid', $accountant]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id, role_id) VALUES (?, ?, ?), (?, ?, ?)')
            ->execute([$id, $this->companyA, $accountant, $id, $this->companyB, $this->role('readonly')]);
        $this->request = (new ServerRequestFactory())->createServerRequest('GET', '/api/portfolio/agendas')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, $container->get(UserRoleProfile::class)->enrich(['id' => $id, 'is_active' => true]));
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testTenantAndTargetRoleScopeAreEnforced(): void
    {
        self::assertNotNull($this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule()));
        self::assertNull($this->agendas->saveRule($this->request, $this->companyB, 'vat', $this->rule()));
        self::assertNull($this->agendas->saveRule($this->request, $this->other, 'vat', $this->rule()));
        $board = $this->board();
        self::assertSame([$this->companyA, $this->companyB], array_column($board['companies'], 'id'));
        self::assertTrue($board['companies'][0]['can_edit']);
        self::assertFalse($board['companies'][1]['can_edit']);
        $foreign = $this->action->saveRule($this->request->withParsedBody($this->rule()), new Response(), [
            'supplierId' => (string) $this->other, 'agendaCode' => 'vat',
        ]);
        self::assertSame(404, $foreign->getStatusCode());
    }

    public function testWatchFromIsSavedOnlyForEditableCompaniesAndSilencesOlderDeadlines(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'control_report', $this->rule());
        self::assertSame('overdue', $this->board(2)['companies'][0]['agendas']['control_report']['periods'][0]['attention']);

        self::assertSame(['companies' => 1], $this->agendas->saveWatchFrom($this->request, '2087-04-01', null));
        $board = $this->board(2);
        self::assertSame(['2087-04-01', null], array_column($board['companies'], 'watch_from'));
        $period = $board['companies'][0]['agendas']['control_report']['periods'][0];
        self::assertNull($period['attention']);
        self::assertFalse($period['watched']);

        self::assertSame(['companies' => 0], $this->agendas->saveWatchFrom($this->request, '2087-04-01', [$this->companyB, $this->other]));
        $invalid = $this->action->watchFrom($this->request->withParsedBody(['watch_from' => '2087-02-31']), new Response());
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame(['companies' => 1], $this->agendas->saveWatchFrom($this->request, null, [$this->companyA]));
        self::assertSame('overdue', $this->board(2)['companies'][0]['agendas']['control_report']['periods'][0]['attention']);
    }

    public function testMonthlyAndQuarterlyEvidenceAndCompletionsUseTheSamePeriods(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule('quarterly'));
        $this->agendas->saveRule($this->request, $this->companyA, 'control_report', $this->rule());
        $this->filing('dphdp3', null, 1, 'accepted');
        $this->filing('dphkh1', 2, null, 'downloaded');
        $monthly = $this->board(2)['companies'][0]['agendas'];
        self::assertSame('2087-01-01', $monthly['vat']['periods'][0]['start']);
        self::assertSame('accepted', $monthly['vat']['periods'][0]['source_status']);
        self::assertTrue($monthly['vat']['periods'][0]['completed']);
        self::assertSame('generated', $monthly['control_report']['periods'][0]['source_status']);
        self::assertFalse($monthly['control_report']['periods'][0]['completed']);
        self::assertSame('/reports/kh?year=2087&month=2&period=monthly', $monthly['control_report']['periods'][0]['agenda_link']);
        self::assertSame('/reports/dph?year=2087&month=1&period=quarterly', $monthly['vat']['periods'][0]['agenda_link']);
        self::assertSame('overdue', $monthly['control_report']['periods'][0]['attention']);
        $yearly = $this->board()['companies'][0]['agendas'];
        self::assertSame(4, $yearly['vat']['total']);
        self::assertSame(1, $yearly['vat']['completed']);
        self::assertSame(12, $yearly['control_report']['total']);
        $items = $this->agendas->completions($this->request, 2087, new DateTimeImmutable('2087-03-30'));
        self::assertSame([$this->companyA . ':vat:2087-01-01:quarterly'], array_column($items, 'key'));
    }

    public function testDefaultsUseProfileAndHistoricalRegistrationWithoutWritingRules(): void
    {
        $this->pdo->prepare("UPDATE supplier SET country_id = (SELECT id FROM countries WHERE iso2 = 'CZ'),
            taxpayer_type = 'po', vat_period = 'quarterly', oss_enabled = 0, oss_valid_from = '2087-04-12',
            oss_valid_to = '2087-06-30', accounting_mode = 'double_entry' WHERE id = ?")->execute([$this->companyA]);
        $this->pdo->prepare("UPDATE supplier_vat_status_history SET is_vat_payer = 0 WHERE supplier_id = ?")
            ->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO supplier_vat_status_history (supplier_id, effective_from, is_vat_payer) VALUES
            (?, '2087-04-12', 1), (?, '2087-08-03', 0)")->execute([$this->companyA, $this->companyA]);
        $this->filing('dphdp3', null, 2, 'accepted');

        $agendas = $this->board()['companies'][0]['agendas'];
        self::assertSame(['2087-04-01', '2087-07-01'], array_column($agendas['vat']['periods'], 'start'));
        self::assertSame(['filing', 'vat'], array_column($agendas['vat']['periods'], 'default_reason'));
        self::assertSame([true, false], array_column($agendas['vat']['periods'], 'completed'));
        self::assertNull($agendas['vat']['periods'][1]['deadline']);
        self::assertNull($agendas['vat']['periods'][1]['source_status']);
        self::assertSame(5, $agendas['control_report']['total']);
        self::assertSame('monthly', $agendas['control_report']['periods'][0]['cadence']);
        self::assertSame(['2087-04-01'], array_column($agendas['oss']['periods'], 'start'));
        self::assertSame(1, $agendas['corporate_tax']['total']);
        self::assertSame(12, $agendas['accounting']['total']);
        self::assertSame(0, $agendas['accounting']['completed']);
        self::assertSame(1, $agendas['closing']['total']);
        self::assertSame(0, $agendas['personal_tax']['total']);
        self::assertSame(0, $agendas['summary_report']['total']);
        self::assertSame(0, $agendas['audit']['total']);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM portfolio_agenda_rules WHERE supplier_id = ?');
        $count->execute([$this->companyA]);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    public function testSavedPeriodAndManualDisablingTakePrecedenceOverSuggestions(): void
    {
        $this->pdo->prepare("UPDATE supplier SET country_id = (SELECT id FROM countries WHERE iso2 = 'CZ'),
            taxpayer_type = 'fo', flat_tax_band = 'none', vat_period = 'quarterly' WHERE id IN (?, ?)")
            ->execute([$this->companyA, $this->companyB]);
        $this->pdo->prepare('UPDATE supplier_vat_status_history SET is_vat_payer = 1 WHERE supplier_id IN (?, ?)')
            ->execute([$this->companyA, $this->companyB]);
        $period = ['period_start' => '2087-01-01', 'cadence' => 'quarterly', 'manual_status' => 'ready', 'row_version' => 0];
        self::assertNull($this->agendas->savePeriod($this->request, $this->companyB, 'vat', $period));
        self::assertSame(['row_version' => 1], $this->agendas->savePeriod($this->request, $this->companyA, 'vat', $period));
        $midQuarter = $this->action->saveRule($this->request->withParsedBody($this->rule('monthly', '2087-02-01')), new Response(), [
            'supplierId' => (string) $this->companyA, 'agendaCode' => 'vat',
        ]);
        self::assertSame(422, $midQuarter->getStatusCode());
        self::assertStringContainsString('agenda_period_invalid', (string) $midQuarter->getBody());
        self::assertSame(['row_version' => 1], $this->agendas->saveRule($this->request, $this->companyA, 'vat',
            array_replace($this->rule('quarterly', '2087-04-01'), ['enabled' => false])
        ));
        $this->filing('dphdp3', null, 2, 'accepted');
        $companies = $this->board()['companies'];
        self::assertSame(['2087-01-01'], array_column($companies[0]['agendas']['vat']['periods'], 'start'));
        self::assertSame('ready', $companies[0]['agendas']['vat']['periods'][0]['manual_status']);
        self::assertSame(1, $companies[0]['agendas']['personal_tax']['total']);
        self::assertSame(4, $companies[1]['agendas']['vat']['total']);
        self::assertFalse($companies[1]['can_edit']);
        $later = $this->agendas->overview($this->request, 2088, null, new DateTimeImmutable('2089-01-01'));
        self::assertSame(0, $later['companies'][0]['agendas']['vat']['total']);
        self::assertFalse($later['companies'][0]['agendas']['vat']['rule']['enabled']);

        $this->pdo->prepare('UPDATE supplier SET vat_period = NULL WHERE id = ?')->execute([$this->companyA]);
        $savedAgenda = $this->board()['companies'][0]['agendas']['vat'];
        self::assertSame('saved_period', $savedAgenda['periods'][0]['default_reason']);
        self::assertSame('ready', $savedAgenda['periods'][0]['manual_status']);
    }

    public function testFutureRegistrationAndAccountingModeDoNotCreateSuggestionsForThePast(): void
    {
        $this->pdo->prepare("UPDATE supplier SET country_id = (SELECT id FROM countries WHERE iso2 = 'CZ'),
            is_vat_payer = 1, vat_period = 'monthly', taxpayer_type = 'po', accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->companyA]);
        $this->pdo->prepare("UPDATE supplier_vat_status_history SET effective_from = '2088-01-01', is_vat_payer = 1 WHERE supplier_id = ?")
            ->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO supplier_accounting_modes (supplier_id, effective_from, accounting_mode) VALUES
            (?, '2088-01-01', 'double_entry')")->execute([$this->companyA]);

        $past = $this->board()['companies'][0]['agendas'];
        foreach (['vat', 'control_report', 'accounting', 'closing'] as $code) {
            self::assertSame(0, $past[$code]['total'], $code);
        }
        $next = $this->agendas->overview($this->request, 2088, null, new DateTimeImmutable('2089-01-01'))['companies'][0]['agendas'];
        self::assertSame(12, $next['vat']['total']);
        self::assertSame(12, $next['accounting']['total']);
    }

    public function testManualProgressAndExtendedDeadlineAreIndependentOfEvidence(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule());
        $this->filing('dphdp3', 2, null, 'submitted');
        $update = [
            'period_start' => '2087-02-01', 'cadence' => 'monthly', 'manual_status' => 'waiting',
            'deadline_override' => '2087-04-04', 'deadline_reason' => 'Fixture extension', 'row_version' => 0,
        ];
        self::assertSame(['row_version' => 1], $this->agendas->savePeriod($this->request, $this->companyA, 'vat', $update));
        $period = $this->board(2)['companies'][0]['agendas']['vat']['periods'][0];
        self::assertSame('waiting', $period['manual_status']);
        self::assertSame('submitted', $period['source_status']);
        self::assertTrue($period['completed']);
        self::assertSame('2087-04-04', $period['deadline']);
        self::assertNotSame('2087-04-04', $period['computed_deadline']);
        self::assertNull($period['attention']);
        $stale = $this->action->savePeriod($this->request->withParsedBody($update), new Response(), [
            'supplierId' => (string) $this->companyA, 'agendaCode' => 'vat',
        ]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertStringContainsString('agenda_row_conflict', (string) $stale->getBody());
    }

    public function testCadenceChangePreservesClosedPeriodsAndPriorProgress(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule());
        $this->agendas->savePeriod($this->request, $this->companyA, 'vat', [
            'period_start' => '2087-02-01', 'cadence' => 'monthly', 'manual_status' => 'done', 'row_version' => 0,
        ]);
        $this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule('quarterly', '2087-07-01'));
        $annual = $this->board()['companies'][0]['agendas']['vat'];
        self::assertSame(8, $annual['total']);
        self::assertSame(1, $annual['completed']);
        self::assertSame('2087-07-01', $annual['periods'][6]['start']);
        self::assertSame('2087-09-30', $annual['periods'][6]['end']);
    }

    public function testClosingAndPayrollCompletionUseTheSelectedPeriodAndProductionEvidence(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'closing', $this->rule('yearly'));
        $this->agendas->saveRule($this->request, $this->companyA, 'payroll', $this->rule());
        $this->agendas->saveRule($this->request, $this->companyA, 'jmhz', $this->rule());
        $this->pdo->prepare("UPDATE supplier SET accounting_mode = 'tax_evidence' WHERE id = ?")->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO tax_evidence_closings (supplier_id, year, status) VALUES (?, 2087, 'final')")
            ->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO payroll_runs (supplier_id, period_start, payment_date, status) VALUES
            (?, '2087-02-01', '2087-03-10', 'posted'), (?, '2087-03-01', '2087-04-10', 'approved')")->execute([$this->companyA, $this->companyA]);
        $obligation = $this->pdo->prepare("INSERT INTO payroll_obligations (
            supplier_id, environment, agenda_code, subject_type, subject_reference, period_start, period_end,
            obligation_kind, preferred_channel, status, source_event_type, source_event_reference, source_event_hash,
            request_fingerprint, idempotency_key_hash) VALUES
            (?, ?, 'JMHZ27', 'employer', 'fixture-employer', ?, ?, 'regular', 'manual_upload', ?, 'fixture', ?, ?, ?, ?)");
        foreach ([['test', '2087-02-01', '2087-02-28', 'fulfilled'], ['production', '2087-02-01', '2087-02-28', 'submitted'],
            ['production', '2087-03-01', '2087-03-31', 'fulfilled']] as [$environment, $from, $to, $status]) {
            $key = $environment . ':' . $from;
            $obligation->execute([$this->companyA, $environment, $from, $to, $status, $key, hash('sha256', $key), hash('sha256', 'request:' . $key), hash('sha256', 'idem:' . $key, true)]);
        }
        $february = $this->board(2)['companies'][0]['agendas'];
        $march = $this->board(3)['companies'][0]['agendas'];
        self::assertSame('closed', $february['closing']['periods'][0]['source_status']);
        self::assertSame('posted', $february['payroll']['periods'][0]['source_status']);
        self::assertFalse($march['payroll']['periods'][0]['completed']);
        self::assertFalse($february['jmhz']['periods'][0]['completed']);
        self::assertSame('accepted', $march['jmhz']['periods'][0]['source_status']);
    }

    /** Termín DPPO běží od konce účetního období, jehož přiznání nese rok přehledu. */
    public function testCorporateTaxDeadlineFollowsTheAccountingPeriod(): void
    {
        $this->pdo->prepare('UPDATE supplier SET fiscal_year_start_month = 1 WHERE id = ?')->execute([$this->companyA]);
        $this->agendas->saveRule($this->request, $this->companyA, 'corporate_tax', $this->rule('yearly'));
        $deadline = fn (): ?string => $this->board()['companies'][0]['agendas']['corporate_tax']['periods'][0]['computed_deadline'];
        self::assertSame('2088-05-03', $deadline(), 'Kalendářní rok beze změny.');

        $this->pdo->prepare('UPDATE supplier SET fiscal_year_start_month = 7 WHERE id = ?')->execute([$this->companyA]);
        self::assertSame('2088-11-01', $deadline(), 'Nezaložené období doplní nastavení firmy.');

        $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2087, '2087-04-01', '2088-03-31', 'open')")->execute([$this->companyA]);
        self::assertSame('2088-08-02', $deadline());
    }

    public function testIncomeTaxLinksCarryTheReturnYear(): void
    {
        $this->pdo->prepare("UPDATE supplier SET fiscal_year_start_month = 7, taxpayer_type = 'po', accounting_mode = 'double_entry' WHERE id = ?")
            ->execute([$this->companyA]);
        $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status)
            VALUES (?, 2087, '2087-07-01', '2088-06-30', 'open')")->execute([$this->companyA]);
        foreach (['corporate_tax', 'social_insurance'] as $code) {
            $this->agendas->saveRule($this->request, $this->companyA, $code, $this->rule('yearly'));
        }
        $this->agendas->saveRule($this->request, $this->companyA, 'tax_advances', $this->rule('quarterly'));
        $insert = $this->pdo->prepare("INSERT INTO tax_advance_schedules (supplier_id, taxpayer_type, advance_kind, period_year, seq_no, amount, due_date, status)
            VALUES (?, 'po', 'tax', ?, ?, 1000, ?, ?)");
        $insert->execute([$this->companyA, 2086, 3, '2087-03-15', 'paid']);
        $insert->execute([$this->companyA, 2086, 4, '2087-06-15', 'planned']);
        $insert->execute([$this->companyA, 2087, 1, '2087-09-15', 'planned']);

        $agendas = $this->board()['companies'][0]['agendas'];
        self::assertSame('/reports/income-tax?year=2087', $agendas['corporate_tax']['periods'][0]['source_link']);
        self::assertSame('/reports/income-tax?year=2087', $agendas['social_insurance']['periods'][0]['source_link']);
        self::assertSame([
            '/reports/income-tax?year=2086&tab=zalohy', '/reports/income-tax?year=2086&tab=zalohy',
            '/reports/income-tax?year=2087&tab=zalohy', '/reports/income-tax',
        ], array_column($agendas['tax_advances']['periods'], 'source_link'));
    }

    /** Dvě období začaly v témže roce: agenda vede na první nepodané a hotová je, až jsou podaná obě. */
    public function testCorporateTaxCoversBothPeriodsOfTheYear(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'corporate_tax', $this->rule('yearly'));
        foreach ([[2086, '2086-01-01', '2086-12-31'], [2087, '2087-01-01', '2087-06-30'], [20872, '2087-07-01', '2088-06-30']] as $period) {
            $this->pdo->prepare("INSERT INTO accounting_periods (supplier_id, fiscal_year, starts_on, ends_on, status) VALUES (?, ?, ?, ?, 'open')")
                ->execute([$this->companyA, ...$period]);
        }
        $agenda = function (): array {
            $period = $this->board()['companies'][0]['agendas']['corporate_tax']['periods'][0];
            return [$period['computed_deadline'], $period['completed']];
        };
        // Před změnou roku tři měsíce bez prodloužení (§ 38ma odst. 2 ZDP).
        self::assertSame(['2087-10-01', false], $agenda());
        self::assertSame('/reports/income-tax?year=2087', $this->board()['companies'][0]['agendas']['corporate_tax']['periods'][0]['source_link']);
        $this->filing('dppdp9', null, null, 'accepted');
        self::assertSame(['2088-11-01', false], $agenda(), 'Čtyři měsíce po 30. 6. 2088, 1. 11. 2088 je pondělí.');
        self::assertSame('/reports/income-tax?year=20872', $this->board()['companies'][0]['agendas']['corporate_tax']['periods'][0]['source_link']);
        $this->pdo->prepare("UPDATE tax_submissions SET period_year = 20872 WHERE supplier_id = ? AND form_code = 'dppdp9'")->execute([$this->companyA]);
        self::assertFalse($agenda()[1]);
        $this->filing('dppdp9', null, null, 'accepted');
        self::assertTrue($agenda()[1]);
    }

    /** Úhrada DPH: nezaplaceno, neověřeno bez výpisu, v příkazu, ručně hotovo a rozdělení plateb po obdobích. */
    public function testVatPaymentIsMatchedToItsOwnPeriod(): void
    {
        $this->agendas->saveRule($this->request, $this->companyA, 'vat', $this->rule());
        $this->filing('dphdp3', 1, null, 'submitted', self::vatXml(1000));
        $this->filing('dphdp3', 2, null, 'downloaded', self::vatXml(2000));
        $this->filing('dphdp3', 3, null, 'submitted', self::vatXml(0, 500));
        $january = fn (string $today = '2087-04-30'): ?array => $this->vatPayment(0, $today);

        self::assertSame('to_pay', $january('2087-02-10')['status']);
        self::assertSame('unverified', $january()['status']);
        self::assertSame('/bank', $january()['link']);
        self::assertSame('refund', $this->vatPayment(2)['status']);
        self::assertNull($this->vatPayment(3));

        $this->bankPayment('2087-03-24', -2000);
        self::assertSame('unpaid', $january()['status'], 'Platba za únor nesmí zakrýt nezaplacený leden.');
        self::assertSame('/purchase-invoices/payment-orders', $january()['link']);
        self::assertSame('paid', $this->vatPayment(1)['status']);
        self::assertSame('2087-03-24', $this->vatPayment(1)['paid_at']);

        $this->bankPayment('2087-04-02', -400);
        self::assertSame(['unpaid', 400.0], [$january()['status'], $january()['paid_amount']]);

        $this->agendas->savePeriod($this->request, $this->companyA, 'vat', [
            'period_start' => '2087-01-01', 'cadence' => 'monthly', 'manual_status' => 'done', 'row_version' => 0,
        ]);
        self::assertSame('confirmed', $january()['status']);
    }

    private function vatPayment(int $index, string $today = '2087-04-30'): ?array
    {
        return $this->agendas->overview($this->request, 2087, null, new DateTimeImmutable($today))['companies'][0]['agendas']['vat']['periods'][$index]['payment'];
    }

    private static function vatXml(int $payable, int $refund = 0): string
    {
        return '<Pisemnost><DPHDP3><VetaD dapdph_forma="B"/><VetaP c_ufo="454" dic="24681357"/><Veta6 dano_da="' . $payable . '" dano_no="' . $refund . '"/></DPHDP3></Pisemnost>';
    }

    private function bankPayment(string $date, float $amount): void
    {
        $this->pdo->prepare("INSERT INTO bank_statements (supplier_id, source, file_name, file_hash, account_number, currency, statement_date)
            VALUES (?, 'gpc', 'fixture.gpc', ?, '1000000005', 'CZK', ?)")
            ->execute([$this->companyA, hash('sha256', $date . $amount), $date]);
        $this->pdo->prepare("INSERT INTO bank_transactions (statement_id, posted_at, amount, currency, variable_symbol, counterparty_account)
            VALUES (?, ?, ?, 'CZK', '24681357', '705-77627311/0710')")->execute([(int) $this->pdo->lastInsertId(), $date, $amount]);
    }

    private function role(string $key): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM roles WHERE system_key = ?');
        $statement->execute([$key]);
        return (int) $statement->fetchColumn();
    }

    private function rule(string $cadence = 'monthly', string $date = '2087-01-01'): array
    {
        return ['effective_from' => $date, 'enabled' => true, 'cadence' => $cadence, 'row_version' => 0];
    }

    private function filing(string $form, ?int $month, ?int $quarter, string $status, string $xml = '<f/>'): void
    {
        $this->pdo->prepare("INSERT INTO tax_submissions (supplier_id, form_code, period_year, period_month, period_quarter,
            xml_content, xml_size_bytes, xml_sha256, validation_status, status, submitted_at)
            VALUES (?, ?, 2087, ?, ?, ?, ?, ?, 'passed', ?, '2087-03-01 10:00:00')")
            ->execute([$this->companyA, $form, $month, $quarter, $xml, strlen($xml), hash('sha256', $xml), $status]);
    }

    private function board(?int $month = null): array
    {
        return $this->agendas->overview($this->request, 2087, $month, new DateTimeImmutable('2087-03-30'));
    }
}
