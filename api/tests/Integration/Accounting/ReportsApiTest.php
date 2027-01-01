<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Accounting;

use MyInvoice\Action\Accounting\Reports\AccountStatementAction;
use MyInvoice\Action\Accounting\Reports\EntityCategoryAction;
use MyInvoice\Action\Accounting\Reports\FinancialStatementAction;
use MyInvoice\Action\Accounting\Reports\GeneralLedgerAction;
use MyInvoice\Action\Accounting\Reports\ReportingSettingsAction;
use MyInvoice\Action\Accounting\Reports\TrialBalanceAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\Accounting\Reports\GeneralLedgerDetailService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Integrační testy REST API účetních sestav (Epic F2, T16, vzor AccountingApiTest):
 * GET endpointy vrací 200 + tvar odpovědi, cizí supplier → 404, chybějící
 * period_id → 422, RBAC (readonly smí GET, PUT reporting-settings jen
 * admin/accountant) a exporty (Content-Type pro pdf|xlsx, 422 na csv).
 *
 * Vše běží v jedné transakci, kterou tearDown rollbackne. Soft-skip bez cfg.php.
 */
#[Group('integration')]
final class ReportsApiTest extends TestCase
{
    private const YEAR = 2099;

    private Connection $db;
    private GeneralLedgerAction $generalLedgerAction;
    private TrialBalanceAction $trialBalanceAction;
    private AccountStatementAction $accountStatementAction;
    private FinancialStatementAction $financialStatementAction;
    private EntityCategoryAction $entityCategoryAction;
    private ReportingSettingsAction $reportingSettingsAction;
    private PostingService $posting;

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
        try {
            $container = Bootstrap::buildContainer();
            $this->db                       = $container->get(Connection::class);
            $this->generalLedgerAction      = $container->get(GeneralLedgerAction::class);
            $this->trialBalanceAction       = $container->get(TrialBalanceAction::class);
            $this->accountStatementAction   = $container->get(AccountStatementAction::class);
            $this->financialStatementAction = $container->get(FinancialStatementAction::class);
            $this->entityCategoryAction     = $container->get(EntityCategoryAction::class);
            $this->reportingSettingsAction  = $container->get(ReportingSettingsAction::class);
            $posting                        = $container->get(PostingService::class);
            $this->posting                  = $posting;
            $periods                        = $container->get(AccountingPeriodRepository::class);
            $seeder                         = $container->get(ChartOfAccountsSeeder::class);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DI nedostupné: ' . $e->getMessage());
        }

        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT id FROM supplier ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        $this->userId     = (int) ($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí základní data (supplier/user) v DB.');
        }
        $hasSeed = (int) $pdo->query(
            "SELECT COUNT(*) FROM statement_versions WHERE version_code = 'vyhl500-2002/2024'"
        )->fetchColumn();
        if ($hasSeed < 2) {
            $this->markTestSkipped('Seed výkazů 1012 není aplikovaný (statement_versions).');
        }

        $pdo->beginTransaction();
        $this->inTx = true;

        // Izolovaný supplier (kopie FK hodnot z prvního): kumulativní PS rozvahových
        // účtů (R6) jde přes celou historii deníku, sdílený dev supplier s reálnými
        // zápisy by rozbil bilanční asserty a previousPeriod.
        $isoStmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id, "double_entry"
               FROM supplier WHERE id = ?'
        );
        $isoStmt->execute(['Izolovaný test s.r.o.', 'izolace@example.com', $this->supplierId]);
        $this->supplierId = (int) $pdo->lastInsertId();

        $seeder->seedForSupplier($this->supplierId);
        $this->periodId = $periods->create($this->supplierId, self::YEAR, self::YEAR . '-01-01', self::YEAR . '-12-31');

        // jeden zaúčtovaný zápis, ať mají sestavy data
        $posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 1210.00],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 1000.00],
            ['account_code' => '343', 'side' => 'credit', 'amount' => 210.00],
        ], ['entry_date' => self::YEAR . '-06-15', 'posted_by' => $this->userId]);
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

    // ── GET endpointy (readonly smí číst) ──────────────────────────────────

    public function testGeneralLedgerReturnsData(): void
    {
        $res = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', ['period_id' => (string) $this->periodId]);
        self::assertSame(200, $res['status']);
        self::assertArrayHasKey('accounts', $res['body']);
        self::assertArrayHasKey('months', $res['body']);
        self::assertArrayHasKey('totals', $res['body']);
        self::assertArrayHasKey('draft_count', $res['body']);
        self::assertNotEmpty($res['body']['accounts']);
    }

    public function testGeneralLedgerFiltersAccountRangeAndRecountsTotals(): void
    {
        $all = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', ['period_id' => (string) $this->periodId]);
        $res = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'account_from' => '6', 'account_to' => '6']);

        self::assertSame(200, $res['status']);
        self::assertSame('6', $res['body']['account_from']);
        self::assertSame('6', $res['body']['account_to']);
        $codes = array_column($res['body']['accounts'], 'account_code');
        self::assertNotEmpty($codes);
        self::assertSame([], array_values(array_filter($codes, static fn (string $c): bool => !str_starts_with($c, '6'))));
        self::assertGreaterThan(count($codes), count($all['body']['accounts']));
        $turnover = 0;
        foreach ($res['body']['accounts'] as $a) $turnover += (int) round($a['turnover_d'] * 100);
        self::assertSame($turnover, (int) round($res['body']['totals']['turnover_d'] * 100));
        // Celkem sečte jen vybrané účty (602), ne celou knihu (602 + 343).
        self::assertNotSame($all['body']['totals']['turnover_d'], $res['body']['totals']['turnover_d']);

        foreach ([['account_from' => '6', 'account_to' => '5'], ['account_from' => '5%'], ['account_to' => ['5']]] as $bad) {
            $err = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', $bad + ['period_id' => (string) $this->periodId]);
            self::assertSame(422, $err['status'], json_encode($bad));
            self::assertSame('validation_failed', $err['body']['error']['code']);
            // Rozsah se ověřuje před obdobím i sestavením knihy: neexistující období ho nepřebije.
            foreach (['get', 'export'] as $method) {
                $early = $this->call($this->generalLedgerAction, $method, 'GET', 'readonly', $bad + ['period_id' => '999999999', 'format' => 'pdf']);
                self::assertSame(422, $early['status'], $method . ' ' . json_encode($bad));
            }
        }
    }

    /** „Skrýt účty s nulovým obratem i zůstatkem": účet, na kterém se zápis a storno vyrušily, zmizí. */
    public function testGeneralLedgerHidesAccountsWithZeroTurnoverAndBalance(): void
    {
        foreach ([['518', '321'], ['321', '518']] as [$debit, $credit]) {
            $this->posting->postDocument($this->supplierId, 'manual', null, [
                ['account_code' => $debit, 'side' => 'debit', 'amount' => 500.00],
                ['account_code' => $credit, 'side' => 'credit', 'amount' => 500.00],
            ], ['entry_date' => self::YEAR . '-07-01', 'posted_by' => $this->userId]);
        }
        $query = ['period_id' => (string) $this->periodId];
        $all = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', $query);
        $hidden = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', $query + ['hide_zero' => '1']);

        self::assertSame(200, $hidden['status']);
        self::assertContains('518', array_column($all['body']['accounts'], 'account_code'));
        self::assertNotContains('518', array_column($hidden['body']['accounts'], 'account_code'));
        self::assertContains('602', array_column($hidden['body']['accounts'], 'account_code'));
        // 518 i 321 mají MD 500 = D 500 a nulové zůstatky, součty knihy je vynechají celé.
        self::assertEqualsWithDelta((float) $all['body']['totals']['turnover_md'] - 1000.0, (float) $hidden['body']['totals']['turnover_md'], 0.001);
        self::assertEqualsWithDelta((float) $hidden['body']['totals']['turnover_md'], (float) $hidden['body']['totals']['turnover_d'], 0.001);

        $pdf = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly', $query + ['hide_zero' => '1', 'format' => 'pdf']);
        self::assertSame(200, $pdf->getStatusCode());
    }

    public function testGeneralLedgerReturnsAllPeriodsWithoutPeriodId(): void
    {
        $res = $this->call($this->generalLedgerAction, 'get', 'GET', 'readonly', ['all_periods' => '1']);

        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['all_periods']);
        self::assertNull($res['body']['period']);
        self::assertSame(self::YEAR . '-01-01', $res['body']['from']);
        self::assertSame(self::YEAR . '-12-31', $res['body']['to']);
        self::assertNotEmpty($res['body']['accounts']);
    }

    public function testTrialBalanceReturnsChecks(): void
    {
        $res = $this->call($this->trialBalanceAction, 'get', 'GET', 'readonly', ['period_id' => (string) $this->periodId]);
        self::assertSame(200, $res['status']);
        self::assertArrayHasKey('rows', $res['body']);
        self::assertArrayHasKey('totals', $res['body']);
        self::assertArrayHasKey('checks', $res['body']);
        self::assertTrue($res['body']['checks']['turnover_balanced']);
        self::assertTrue($res['body']['checks']['matches_journal']);
    }

    public function testAccountStatementReturnsItems(): void
    {
        $accountId = $this->accountId('311');
        $res = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly',
            ['from' => self::YEAR . '-01-01', 'to' => self::YEAR . '-12-31'],
            ['accountId' => (string) $accountId]);
        self::assertSame(200, $res['status']);
        self::assertSame('311', $res['body']['account']['code']);
        self::assertArrayHasKey('items', $res['body']);
        self::assertArrayHasKey('opening_balance', $res['body']);
        self::assertArrayHasKey('closing_balance', $res['body']);
        self::assertCount(1, $res['body']['items']);
    }

    public function testAccountStatementValidatesLedgerFilters(): void
    {
        $args = ['accountId' => (string) $this->accountId('311')];
        $range = ['from' => self::YEAR . '-01-01', 'to' => self::YEAR . '-12-31'];
        foreach ([
            'neplatná dimenze' => ['dimension_value_id' => 'abc'],
            'pole místo textu' => ['vendor' => ['a', 'b']],
            'pole místo ID protiúčtu' => ['counter_account_id' => ['1', '2']],
            'den PS po from' => ['opening_date' => self::YEAR . '-01-02'],
            'den PS není datum' => ['opening_date' => '2099-02-31'],
            'neplatný rozpad' => ['include_analytics' => '2'],
        ] as $case => $query) {
            $res = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly', $range + $query, $args);
            self::assertSame(422, $res['status'], $case);
        }
        $ok = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly',
            $range + ['vendor' => 'Neexistuje', 'counter_account_id' => (string) $this->accountId('602')], $args);
        self::assertSame(200, $ok['status']);
        self::assertSame(0, $ok['body']['total']);
        self::assertSame('Neexistuje', $ok['body']['vendor']);
        self::assertSame($this->accountId('602'), $ok['body']['counter_filter']['account_id']);
        // Prázdná hodnota a „0" filtr nezapnou stejně jako v hlavní knize.
        $off = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly',
            $range + ['vendor' => '0', 'client' => ' ', 'counter_account_id' => (string) $this->accountId('602')], $args);
        self::assertSame(200, $off['status']);
        self::assertNull($off['body']['vendor']);
        $scoped = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly',
            $range + ['opening_date' => self::YEAR . '-01-01', 'include_analytics' => '0'], $args);
        self::assertSame(200, $scoped['status']);
        self::assertSame(self::YEAR . '-01-01', $scoped['body']['opening_date']);
        self::assertFalse($scoped['body']['include_analytics']);
        // Export filtr neuvádí v hlavičce, proto ho odmítne místo tichého zúžení.
        foreach ([['item' => 'x'], ['opening_date' => self::YEAR . '-01-01'], ['include_analytics' => '0']] as $query) {
            $export = $this->call($this->accountStatementAction, 'export', 'GET', 'readonly', $range + ['format' => 'xlsx'] + $query, $args);
            self::assertSame(422, $export['status'], (string) array_key_first($query));
        }
    }

    public function testBalanceSheetAndIncomeStatementReturnData(): void
    {
        $query = ['period_id' => (string) $this->periodId, 'as_of' => self::YEAR . '-12-31', 'scope' => 'full'];

        $bs = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly', $query);
        self::assertSame(200, $bs['status']);
        self::assertSame('balance_sheet', $bs['body']['statement_type']);
        self::assertSame('full', $bs['body']['scope']);
        self::assertArrayHasKey('assets', $bs['body']);
        self::assertArrayHasKey('liabilities', $bs['body']);
        self::assertArrayHasKey('checks', $bs['body']);
        self::assertArrayHasKey('entity', $bs['body']);
        self::assertTrue($bs['body']['checks']['balanced']);

        $is = $this->call($this->financialStatementAction, 'incomeStatement', 'GET', 'readonly', $query);
        self::assertSame(200, $is['status']);
        self::assertSame('income_statement', $is['body']['statement_type']);
        self::assertArrayHasKey('rows', $is['body']);
        self::assertNotEmpty($is['body']['rows']);
    }

    public function testMissingCarryForwardExplainsAnExactDifferenceWithoutBalancingTheStatement(): void
    {
        $periods = new AccountingPeriodRepository($this->db);
        $year = self::YEAR + 1;
        $next = $periods->create($this->supplierId, $year, "$year-01-01", "$year-12-31");
        $query = ['period_id' => (string) $next, 'as_of' => "$year-12-31", 'scope' => 'full'];
        $bs = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly', $query);
        self::assertSame(200, $bs['status']);
        self::assertFalse($bs['body']['checks']['balanced']);
        self::assertSame(1000.0, (float) $bs['body']['checks']['open_previous_result']);
        $accounts = $this->call($this->financialStatementAction, 'accountView', 'GET', 'readonly', ['period_id' => (string) $next, 'as_of' => "$year-12-31"]);
        self::assertSame(200, $accounts['status']);
        self::assertFalse($accounts['body']['checks']['profit_matches']);
        self::assertEquals(['fiscal_year' => self::YEAR, 'amount' => 1000.0], $accounts['body']['checks']['open_previous_result']);
        $report = (new \MyInvoice\Service\Accounting\Reports\TrialBalanceService(new \MyInvoice\Repository\LedgerReportRepository($this->db), $periods))
            ->build($this->supplierId, $next, null, null);
        self::assertFalse($report['checks']['opening_balanced']);
        self::assertEquals(['fiscal_year' => self::YEAR, 'amount' => 1000.0], $report['checks']['open_previous_result']);
        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE id = ?")->execute([$this->periodId]);
        $bs = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly', $query);
        self::assertSame(200, $bs['status']);
        self::assertArrayNotHasKey('open_previous_result', $bs['body']['checks']);
    }

    public function testEntityCategoryReturnsData(): void
    {
        $res = $this->call($this->entityCategoryAction, 'get', 'GET', 'readonly', ['period_id' => (string) $this->periodId]);
        self::assertSame(200, $res['status']);
        self::assertArrayHasKey('category', $res['body']);
        self::assertArrayHasKey('criteria', $res['body']);
        self::assertArrayHasKey('thresholds', $res['body']);
        self::assertArrayHasKey('scope', $res['body']);
    }

    // ── validace a tenant izolace ──────────────────────────────────────────

    public function testMissingPeriodIdReturns422(): void
    {
        foreach ([
            [$this->trialBalanceAction, 'get'],
            [$this->generalLedgerAction, 'get'],
            [$this->financialStatementAction, 'balanceSheet'],
            [$this->entityCategoryAction, 'get'],
        ] as [$action, $method]) {
            $res = $this->call($action, $method, 'GET', 'readonly');
            self::assertSame(422, $res['status'], $action::class . '::' . $method . ' bez period_id → 422.');
            self::assertSame('validation_failed', $res['body']['error']['code']);
        }
    }

    /**
     * D4 (audit 2026-07): as_of mimo hranice zvoleného období → 422 (analogicky ke
     * kontrole from/to v GeneralLedgerAction). Platný as_of uvnitř období → 200.
     */
    public function testBalanceSheetAsOfMustBeWithinPeriod(): void
    {
        // as_of před začátkem období
        $before = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'as_of' => (self::YEAR - 1) . '-12-31']);
        self::assertSame(422, $before['status'], 'as_of před obdobím → 422.');
        self::assertSame('validation_failed', $before['body']['error']['code']);

        // as_of po konci období
        $after = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'as_of' => (self::YEAR + 1) . '-01-01']);
        self::assertSame(422, $after['status'], 'as_of po období → 422.');

        // stejná kontrola i pro výsledovku
        $isOut = $this->call($this->financialStatementAction, 'incomeStatement', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'as_of' => (self::YEAR + 1) . '-01-01']);
        self::assertSame(422, $isOut['status'], 'as_of mimo období platí i pro VZZ.');

        // as_of uvnitř období → 200
        $ok = $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'as_of' => self::YEAR . '-06-30']);
        self::assertSame(200, $ok['status'], 'as_of uvnitř období projde.');
    }

    public function testForeignSupplierReturns404(): void
    {
        $foreign = $this->cloneForeignSupplier();

        $res = $this->call($this->trialBalanceAction, 'get', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId], [], [], $foreign);
        self::assertSame(404, $res['status'], 'Cizí supplier nevidí období (ownership = 404).');
        self::assertSame('not_found', $res['body']['error']['code']);

        $accountId = $this->accountId('311');
        $res2 = $this->call($this->accountStatementAction, 'get', 'GET', 'readonly',
            ['from' => self::YEAR . '-01-01', 'to' => self::YEAR . '-12-31'],
            ['accountId' => (string) $accountId], [], $foreign);
        self::assertSame(404, $res2['status'], 'Cizí supplier nevidí účet osnovy.');
    }

    // ── RBAC reporting-settings ────────────────────────────────────────────

    public function testTurnoverConflictDetailsPreviewAndCommonAccount(): void
    {
        $this->posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code'=>'311', 'side'=>'debit', 'amount'=>150.01],
            ['account_code'=>'641', 'side'=>'credit', 'amount'=>120.01],
            ['account_code'=>'648', 'side'=>'credit', 'amount'=>30],
        ], ['entry_date'=>self::YEAR . '-03-01', 'posted_by'=>$this->userId]);
        $repo = new \MyInvoice\Repository\AccountingSupplierSettingsRepository($this->db);
        $bad = ['income_statement'=>['III.1.'], 'income_statement_purpose'=>[]];
        $query = ['period_id'=>(string) $this->periodId, 'scope'=>'auto'];
        $put = fn(array $payload) => $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [], $payload);
        $report = fn() => $this->call($this->financialStatementAction, 'balanceSheet', 'GET', 'readonly', $query);
        $invalid = $put(['avg_employees'=>7, 'net_turnover_extra_rows'=>$bad]);
        self::assertSame(422, $invalid['status']);
        self::assertNull($repo->get($this->supplierId)['avg_employees']);
        $repo->setNetTurnoverExtraRows($this->supplierId, $bad);
        $error = $report()['body']['error'];
        self::assertSame('net_turnover_membership_conflict', $error['code']);
        self::assertSame(self::YEAR, $error['mapping_fiscal_year']);
        self::assertSame($this->periodId, $error['mapping_period_id']);
        self::assertSame(120.01, $error['difference']);
        self::assertSame('641', $error['accounts'][0]['account_code']);
        self::assertSame(120.01, $error['accounts'][0]['nature_amount']);
        self::assertNull($error['accounts'][0]['purpose_amount']);
        self::assertSame(200, $put(['avg_employees'=>7, 'net_turnover_extra_rows'=>$bad])['status']);
        $good = $bad + ['accounts'=>['641']];
        $preview = $put(['net_turnover_extra_rows'=>$good, 'turnover_preview_only'=>true]);
        self::assertSame(200, $preview['status']);
        self::assertSame(1120.01, $preview['body']['amount']);
        $next = (new AccountingPeriodRepository($this->db))->create($this->supplierId, 2100, '2100-01-01', '2100-12-31');
        $historical = ['net_turnover_extra_rows'=>$bad, 'turnover_preview_only'=>true, 'turnover_period_id'=>$this->periodId];
        self::assertSame(422, $put($historical)['status']);
        self::assertSame(404, $put(['turnover_period_id'=>PHP_INT_MAX] + $historical)['status']);
        self::assertSame(2100, $put(['turnover_period_id'=>$next] + $historical)['body']['fiscal_year']);
        self::assertSame($bad, $repo->getNetTurnoverExtraRows($this->supplierId));
        self::assertSame(422, $put(['net_turnover_extra_rows'=>$bad + ['accounts'=>['311']]])['status']);
        self::assertSame(200, $put(['net_turnover_extra_rows'=>$good])['status']);
        self::assertSame(200, $report()['status']);
        self::assertSame($good, $repo->getNetTurnoverExtraRows($this->supplierId));
    }

    public function testReportingSettingsRbac(): void
    {
        $get = $this->call($this->reportingSettingsAction, 'get', 'GET', 'readonly');
        self::assertSame(200, $get['status'], 'Readonly smí číst nastavení.');
        self::assertArrayHasKey('avg_employees', $get['body']);
        self::assertArrayHasKey('statement_scope_override', $get['body']);

        $denied = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'readonly', [], [],
            ['avg_employees' => 5]);
        self::assertSame(403, $denied['status'], 'Readonly nesmí zapisovat nastavení.');

        $ok = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['avg_employees' => 42, 'statement_scope_override' => 'micro']);
        self::assertSame(200, $ok['status'], 'Účetní smí zapisovat nastavení.');
        self::assertSame(42, (int) $ok['body']['avg_employees']);
        self::assertSame('micro', $ok['body']['statement_scope_override']);

        $admin = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'admin', [], [],
            ['avg_employees' => null, 'statement_scope_override' => null]);
        self::assertSame(200, $admin['status'], 'Admin smí zapisovat nastavení.');
        self::assertNull($admin['body']['avg_employees']);

        $invalid = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['statement_scope_override' => 'huge']);
        self::assertSame(422, $invalid['status']);
        self::assertSame('validation_failed', $invalid['body']['error']['code']);
    }

    /**
     * Task 14: účetní politika časového rozlišení drobného majetku (§DM) se ukládá
     * přes reporting-settings PUT bez nutnosti spouštět uzávěrku a čte se zpět v GET.
     */
    public function testReportingSettingsPersistsSmallAssetAccrualPolicy(): void
    {
        // flat_pct s procentem → uloží mode i pct
        $flat = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['small_asset_accrual_mode' => 'flat_pct', 'small_asset_accrual_pct' => 40]);
        self::assertSame(200, $flat['status']);
        self::assertSame('flat_pct', $flat['body']['small_asset_accrual_mode']);
        self::assertEqualsWithDelta(40.0, (float) $flat['body']['small_asset_accrual_pct'], 0.001);

        $get = $this->call($this->reportingSettingsAction, 'get', 'GET', 'readonly');
        self::assertSame('flat_pct', $get['body']['small_asset_accrual_mode']);
        self::assertEqualsWithDelta(40.0, (float) $get['body']['small_asset_accrual_pct'], 0.001);

        // přepnutí na pro_rata → pct se vynuluje na NULL
        $pro = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['small_asset_accrual_mode' => 'pro_rata']);
        self::assertSame(200, $pro['status']);
        self::assertSame('pro_rata', $pro['body']['small_asset_accrual_mode']);
        self::assertNull($pro['body']['small_asset_accrual_pct']);

        // flat_pct bez procenta → 422
        $noPct = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['small_asset_accrual_mode' => 'flat_pct']);
        self::assertSame(422, $noPct['status']);

        // procento mimo rozsah → 422
        $badPct = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['small_asset_accrual_mode' => 'flat_pct', 'small_asset_accrual_pct' => 150]);
        self::assertSame(422, $badPct['status']);

        // neznámý režim → 422
        $badMode = $this->call($this->reportingSettingsAction, 'update', 'PUT', 'accountant', [], [],
            ['small_asset_accrual_mode' => 'weird']);
        self::assertSame(422, $badMode['status']);
    }

    // ── exporty ────────────────────────────────────────────────────────────

    public function testExportContentTypesAndFormatWhitelist(): void
    {
        $query = ['period_id' => (string) $this->periodId];

        $xlsx = $this->raw($this->trialBalanceAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'xlsx']);
        self::assertSame(200, $xlsx->getStatusCode());
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsx->getHeaderLine('Content-Type'),
        );
        self::assertStringContainsString('obratova-predvaha', $xlsx->getHeaderLine('Content-Disposition'));

        $pdf = $this->raw($this->trialBalanceAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'pdf']);
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        $pdf->getBody()->rewind();
        self::assertStringStartsWith('%PDF', (string) $pdf->getBody(), 'Bytes jsou skutečné PDF.');

        $csv = $this->call($this->trialBalanceAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'csv']);
        self::assertSame(422, $csv['status'], 'format=csv není ve whitelistu.');
        self::assertSame('validation_failed', $csv['body']['error']['code']);
    }

    public function testGeneralLedgerDetailExportAndItsValidation(): void
    {
        $query = ['period_id' => (string) $this->periodId, 'include_documents' => '1'];
        // Rozsah s účtem, na kterém je zápis fixture (602), ať rozpis opravdu nese doklad.
        $pdf = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'pdf', 'account_from' => '6', 'account_to' => '6']);
        self::assertSame(200, $pdf->getStatusCode());
        self::assertStringContainsString('hlavni-kniha-doklady-' . self::YEAR . '.pdf', $pdf->getHeaderLine('Content-Disposition'));
        $text = (new PdfParser())->parseContent((string) $pdf->getBody())->getText();
        self::assertStringContainsString('602', $text);
        self::assertStringContainsString('15.06.' . self::YEAR, $text, 'Rozpis obsahuje řádek dokladu.');
        self::assertStringNotContainsString('311 -', $text, 'Účet mimo rozsah v rozpisu není.');
        self::assertStringNotContainsString('Bez stornovaných', $text);
        // Stornovaný pár na 602 je v rozpisu bez volby, s volbou ne.
        $posting = Bootstrap::buildContainer()->get(PostingService::class);
        $pair = $posting->postDocument($this->supplierId, 'manual', null, [
            ['account_code' => '311', 'side' => 'debit', 'amount' => 500.00],
            ['account_code' => '602', 'side' => 'credit', 'amount' => 500.00],
        ], ['entry_date' => self::YEAR . '-07-01', 'posted_by' => $this->userId]);
        $posting->reverse($this->supplierId, $pair, ['entry_date' => self::YEAR . '-07-10', 'posted_by' => $this->userId, 'user_id' => $this->userId]);
        $plain = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'pdf', 'account_from' => '6', 'account_to' => '6']);
        $text = (new PdfParser())->parseContent((string) $plain->getBody())->getText();
        self::assertStringContainsString('01.07.' . self::YEAR, $text);
        self::assertStringContainsString('10.07.' . self::YEAR, $text);
        $withoutReversed = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'pdf', 'account_from' => '6', 'account_to' => '6', 'without_reversed' => '1']);
        self::assertSame(200, $withoutReversed->getStatusCode());
        $text = (new PdfParser())->parseContent((string) $withoutReversed->getBody())->getText();
        self::assertStringContainsString('Bez stornovaných zápisů', $text, 'Hlavička uvádí volbu.');
        self::assertStringContainsString('15.06.' . self::YEAR, $text, 'Nestornovaný zápis zůstává.');
        self::assertStringNotContainsString('01.07.' . self::YEAR, $text, 'Stornovaný zápis chybí.');
        self::assertStringNotContainsString('10.07.' . self::YEAR, $text, 'Storno chybí.');
        self::assertStringContainsString('hlavni-kniha-doklady-' . self::YEAR . '-bez-storna.pdf', $withoutReversed->getHeaderLine('Content-Disposition'));
        $audit = $this->db->pdo()->prepare("SELECT payload FROM activity_log WHERE supplier_id = ? AND action = 'report.accounting_export' ORDER BY id DESC LIMIT 1");
        $audit->execute([$this->supplierId]);
        self::assertTrue(json_decode((string) $audit->fetchColumn(), true)['without_reversed'] ?? null, 'Audit exportu volbu zaznamená.');
        // S filtrem protistrany storno v knize není: hlavička netvrdí, že se něco vynechalo.
        $byItem = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly',
            $query + ['format' => 'pdf', 'item' => 'neexistující položka', 'without_reversed' => '1']);
        self::assertSame(200, $byItem->getStatusCode());
        $text = (new PdfParser())->parseContent((string) $byItem->getBody())->getText();
        self::assertStringContainsString('se nevynechává nic', $text);
        self::assertStringNotContainsString('vynechány zápisy se stornem', $text);
        // Rozpis do XLSX se zatím nenabízí (součty a kontingenční tabulky by sečetly PS a obraty dvakrát).
        $xlsx = $this->call($this->generalLedgerAction, 'export', 'GET', 'readonly', $query + ['format' => 'xlsx']);
        self::assertSame(422, $xlsx['status']);
        self::assertSame('validation_failed', $xlsx['body']['error']['code']);

        $summary = $this->raw($this->generalLedgerAction, 'export', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'format' => 'xlsx', 'account_from' => '5', 'account_to' => '6']);
        self::assertSame(200, $summary->getStatusCode());
        self::assertStringContainsString('hlavni-kniha-' . self::YEAR . '.xlsx', $summary->getHeaderLine('Content-Disposition'));

        foreach ([
            ['include_documents' => '2'],
            ['account_from' => '6', 'account_to' => '5'],
            ['account_from' => '5%'],
            ['account_from' => ['5']],
            ['without_reversed' => '2'],
            ['without_reversed' => ['1']],
            // Vynechání storen patří jen k rozpisu dokladů.
            ['include_documents' => '0', 'without_reversed' => '1'],
            ['include_documents' => ['1']],
        ] as $bad) {
            $res = $this->call($this->generalLedgerAction, 'export', 'GET', 'readonly', $bad + $query + ['format' => 'pdf']);
            self::assertSame(422, $res['status'], json_encode($bad));
            self::assertSame('validation_failed', $res['body']['error']['code']);
        }
    }

    public function testGeneralLedgerDetailExportStopsAtSizeLimitBeforeRendering(): void
    {
        // Akce musí limit rozpisu opravdu zavolat; limit 1 řádek se nevejde ani na jeden účet.
        $container = Bootstrap::buildContainer();
        $action = $container->make(GeneralLedgerAction::class, [
            'details' => $container->make(GeneralLedgerDetailService::class, ['maxLines' => 1]),
        ]);
        $query = ['period_id' => (string) $this->periodId, 'include_documents' => '1', 'format' => 'pdf'];
        $res = $this->call($action, 'export', 'GET', 'readonly', $query);
        self::assertSame(422, $res['status']);
        self::assertSame('export_too_large', $res['body']['error']['code']);
        // Souhrn limit nemá.
        self::assertSame(200, $this->raw($action, 'export', 'GET', 'readonly', ['period_id' => (string) $this->periodId, 'format' => 'pdf'])->getStatusCode());
    }

    public function testGeneralLedgerExportReadsSummaryAndDetailInOneSnapshot(): void
    {
        // API testy běží ve vnější transakci, kde snímek nic neotevírá; proto se ověřuje, že akce
        // celé sestavení (souhrn, rozpis i sazbu) předá snímku a vrátí to, co v něm vzniklo.
        $container = Bootstrap::buildContainer();
        $inside = [];
        $snapshot = $this->createMock(\MyInvoice\Infrastructure\Database\ReadOnlySnapshot::class);
        $snapshot->expects(self::exactly(2))->method('read')->willReturnCallback(static function (callable $read) use (&$inside): mixed {
            $result = $read();
            $inside[] = $result[1]['mime'];
            return $result;
        });
        $action = $container->make(GeneralLedgerAction::class, ['snapshot' => $snapshot]);
        $query = ['period_id' => (string) $this->periodId, 'format' => 'pdf'];
        $detail = $this->raw($action, 'export', 'GET', 'readonly', $query + ['include_documents' => '1']);
        self::assertSame(200, $detail->getStatusCode());
        $summary = $this->raw($action, 'export', 'GET', 'readonly', $query);
        self::assertSame(200, $summary->getStatusCode());
        self::assertSame(['application/pdf', 'application/pdf'], $inside, 'PDF vzniklo uvnitř snímku.');
    }

    public function testBalanceSheetExportXlsx(): void
    {
        $res = $this->raw($this->financialStatementAction, 'exportBalanceSheet', 'GET', 'readonly',
            ['period_id' => (string) $this->periodId, 'as_of' => self::YEAR . '-12-31', 'scope' => 'full', 'format' => 'xlsx']);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $res->getHeaderLine('Content-Type'),
        );
        self::assertStringContainsString('rozvaha', $res->getHeaderLine('Content-Disposition'));
    }

    /** `layout` přepíná stránku PDF po účtech; neznámá hodnota je chyba vstupu, bez hodnoty platí vedle sebe. */
    public function testStatementAccountsExportLayout(): void
    {
        $query = ['period_id' => (string) $this->periodId, 'as_of' => self::YEAR . '-12-31', 'part' => 'balance', 'format' => 'pdf'];
        foreach ([[[], '841\.89\d* 595\.28'], [['layout' => 'side'], '841\.89\d* 595\.28'], [['layout' => 'stack'], '595\.28\d* 841\.89']] as [$extra, $box]) {
            $res = $this->raw($this->financialStatementAction, 'exportAccountView', 'GET', 'readonly', $query + $extra);
            self::assertSame(200, $res->getStatusCode());
            self::assertMatchesRegularExpression('#/MediaBox \[0 0 ' . $box . '#', (string) $res->getBody());
        }
        $res = $this->call($this->financialStatementAction, 'exportAccountView', 'GET', 'readonly', ['layout' => 'grid'] + $query);
        self::assertSame(422, $res['status']);
        self::assertSame('validation_failed', $res['body']['error']['code']);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function accountId(string $code): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM chart_of_accounts WHERE supplier_id = ? AND account_code = ?');
        $stmt->execute([$this->supplierId, $code]);
        return (int) $stmt->fetchColumn();
    }

    /** Skutečný (nikoli neexistující) druhý double_entry supplier — od G6 gate
     *  (accounting_mode) 403uje neexistující/tax_evidence tenanta dřív, než se
     *  stihne vyhodnotit ownership 404 (viz Stock modul precedent, GuardsStockEnabled). */
    private function cloneForeignSupplier(): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, accounting_mode)
             SELECT ?, "Testovací", "Praha", "11000", country_id, ?, default_currency_id, default_vat_rate_id, "double_entry"
               FROM supplier WHERE id = ?'
        );
        $stmt->execute(['Cizí tenant s.r.o.', 'foreign-' . uniqid() . '@example.com', $this->supplierId]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $args
     * @param array<string,mixed>  $body
     */
    private function raw(object $action, string $method, string $httpMethod, string $role, array $query = [], array $args = [], array $body = [], ?int $supplierId = null): ResponseInterface
    {
        $req = (new ServerRequestFactory())
            ->createServerRequest($httpMethod, '/api/accounting/reports')
            ->withQueryParams($query)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId ?? $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role]);
        if ($body !== []) {
            $req = $req->withParsedBody($body);
        }
        return $args === []
            ? $action->{$method}($req, new Psr7Response())
            : $action->{$method}($req, new Psr7Response(), $args);
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $args
     * @param array<string,mixed>  $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(object $action, string $method, string $httpMethod, string $role, array $query = [], array $args = [], array $body = [], ?int $supplierId = null): array
    {
        $resp = $this->raw($action, $method, $httpMethod, $role, $query, $args, $body, $supplierId);
        $resp->getBody()->rewind();
        $decoded = json_decode((string) $resp->getBody(), true);
        return ['status' => $resp->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
