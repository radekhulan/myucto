<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Tax;

use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\CsrfMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Výsledek minulého roku ve schvalovacím řízení (931) je během roku běžný stav organizace.
 * Připravenost DPPO 504 ani Daň z příjmů na něm nesmí skončit interní chybou serveru.
 */
final class NonprofitDppoPendingResultTest extends TestCase
{
    private NonprofitDppoDataProviderTest $fixture;
    private PDO $pdo;
    private \Slim\App $app;
    private int $supplier;
    private int $period;
    private int $actor;

    protected function setUp(): void
    {
        $this->fixture = new NonprofitDppoDataProviderTest('testCanonicalJ6AndNativeStatementsUseTrueFiscalInterval');
        $this->invoke('setUp');
        $this->pdo = $this->property('db')->pdo();
        $this->supplier = $this->property('supplier');
        $this->period = $this->property('period');
        $this->actor = $this->property('actor');
        $this->invoke('profile');
        $this->invoke('post', '602', '800000.00');
        $this->invoke('confirm');
        $container = $this->property('container');
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $this->app->add($container->get(CsrfMiddleware::class));
    }

    protected function tearDown(): void
    {
        $this->invoke('tearDown');
    }

    public function testReadinessWithoutPendingResultIsReady(): void
    {
        [$status, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        self::assertTrue($body['capabilities']['calculation_ready'], json_encode($body));
    }

    public function testReadinessReportsPendingResultInsteadOfServerError(): void
    {
        $this->openPendingResult('12500.00');
        [$status, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        $steps = array_column($body['capabilities']['readiness_steps'], null, 'step');
        self::assertSame('ok', $steps['sources']['status']);
        self::assertSame('ok', $steps['profile_match']['status']);
        self::assertSame('failed', $steps['return_data']['status']);
        self::assertSame('statement_result_pending_approval_unresolved', $steps['return_data']['code']);
        self::assertStringContainsString('931', $steps['return_data']['message']);
        self::assertStringContainsString('Rozhodnutí o výsledku hospodaření', $steps['return_data']['message']);
    }

    /** Kterýkoli výkaz 504, který nejde sestavit, je chyba podkladů s kódem výkazu, ne chyba serveru. */
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenStatements')]
    public function testOtherStatementFailuresAreReportedToo(string $account, string $code): void
    {
        $this->openBalance($account, 'liability', '700.00');
        [$status, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        $step = array_column($body['capabilities']['readiness_steps'], null, 'step')['return_data'];
        self::assertSame(['failed', $code], [$step['status'], $step['code']], json_encode($body));
        [$status, $body] = $this->http('GET', '/api/tax-return/po/2026');
        self::assertSame(422, $status, json_encode($body));
        self::assertSame($code, $body['error']['code']);
        if ($code === 'statement_account_unmapped') {
            self::assertStringContainsString($account, $step['message']);
            self::assertStringContainsString($account, $body['error']['message']);
        }
    }

    public static function brokenStatements(): array
    {
        return [
            'účet bez řádku výkazu' => ['399', 'statement_account_unmapped'],
            'zůstatek na účtu výsledku běžného období' => ['933', 'statement_current_result_inconsistent'],
        ];
    }

    /** Uložení, kontrola před finalizací ani finalizace neskončí chybou serveru; odmítnuté uložení nic nezmění. */
    public function testReturnActionsReportPendingResultAndKeepDraft(): void
    {
        $this->draft([]);
        $this->openPendingResult('12500.00');
        $before = $this->draftRow();
        foreach ([['PUT', 'inputs', ['inputs' => ['filing_deadline' => '2027-04-01'], 'row_version' => (int) $before['row_version']]],
            ['GET', 'prefinalize-check', []]] as [$method, $action, $payload]) {
            [$status, $body] = $this->http($method, '/api/tax-return/po/2026/' . $action, $payload);
            self::assertSame(422, $status, $action . json_encode($body));
            self::assertSame('statement_result_pending_approval_unresolved', $body['error']['code'], $action);
        }
        [$status, $body] = $this->http('POST', '/api/tax-return/po/2026/finalize',
            ['row_version' => (int) $before['row_version'], 'nonprofit_filing_proof_hash' => str_repeat('a', 64)]);
        self::assertGreaterThanOrEqual(400, $status, json_encode($body));
        self::assertLessThan(500, $status, json_encode($body));
        self::assertSame($before, $this->draftRow());
    }

    /** Cesta, na kterou uživatele posílá hláška: zápis rozhodnutí v uzávěrce prvního roku připravenost opraví. */
    public function testRecordingTheDecisionMakesReadinessPass(): void
    {
        $this->openPendingResult('12500.00');
        $this->account('932', 'liability');
        $closing = $this->property('container')->get(\MyInvoice\Service\Accounting\Closing\ClosingService::class);
        $suggestion = $closing->incomeTaxPreview($this->supplier, $this->period);
        self::assertSame('statement_result_pending_approval_unresolved', $suggestion['suggested_unavailable']['code'] ?? null);
        $preview = $closing->profitDistributionPreview($this->supplier, $this->period, '2025-09-01');
        self::assertSame('opening', $preview['source']);
        $closing->runProfitDistribution($this->supplier, $this->period, ['decision_date' => '2025-09-01',
            'decision_reference' => 'SYN-DPPO-931', 'decision_authority' => 'Synthetic body',
            'target_row_version' => $preview['target_period']['row_version'], 'snapshot_hash' => $preview['snapshot_hash'],
            'allocations' => array_map(static fn (array $cell): array => ['cell_key' => $cell['key'], 'role' => 'result.retained_profit',
                'amount' => abs($cell['available_cents']) / 100], $preview['cells'])], ['user_id' => $this->actor]);
        [$status, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
        self::assertSame(200, $status, json_encode($body));
        self::assertTrue($body['capabilities']['calculation_ready'], json_encode($body));
    }

    public function testReadinessMessageFollowsRequestLanguage(): void
    {
        $this->openPendingResult('12500.00');
        $locale = \MyInvoice\I18n\Locale::current();
        \MyInvoice\I18n\Locale::set('en');
        try {
            [, $body] = $this->http('POST', '/api/accounting/periods/' . $this->period . '/nonprofit-legal-profile/readiness');
            [$status, $estimate] = $this->http('GET', '/api/accounting/reports/statement-accounts/tax-estimate?period_id=' . $this->period);
        } finally {
            \MyInvoice\I18n\Locale::set($locale);
        }
        $step = array_column($body['capabilities']['readiness_steps'], null, 'step')['return_data'];
        self::assertStringContainsString('pending approval', $step['message']);
        self::assertStringContainsString('pending approval', $body['capabilities']['preparation_findings'][0]['message']);
        self::assertSame([200, 'tax_unavailable'], [$status, $estimate['reason'] ?? null], json_encode($estimate));
        self::assertStringContainsString('pending approval', $estimate['message']);
    }

    /** Odhad se vynechá u každé chyby podkladů (obě třídy výjimek), chyba serveru se neskryje. */
    #[\PHPUnit\Framework\Attributes\DataProvider('forecastFailures')]
    public function testForecastAndEstimateHandleEveryTaxFailure(?\RuntimeException $failure): void
    {
        $deadline = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        $this->draft(['filing_deadline' => $deadline]);
        $returns = $this->createStub(\MyInvoice\Service\Tax\Return\TaxReturnService::class);
        if ($failure === null) {
            $returns->method('balanceDueReadOnly')->willReturn(['status' => 'draft', 'balance_due' => 2100.0, 'filing_deadline_input' => $deadline]);
        } else {
            $returns->method('balanceDueReadOnly')->willThrowException($failure);
            $returns->method('previewReadOnly')->willThrowException($failure);
        }
        $container = $this->property('container');
        $sources = $container->make(\MyInvoice\Service\Accounting\Obligations\ExistingObligationSourceService::class, ['taxReturns' => $returns]);
        if ($failure === null) {
            self::assertSame(2100.0, $sources->dppoForecastForYear($this->supplier, 2026)['remaining'] ?? null);
            return;
        }
        if ($failure->httpStatus >= 500) {
            $estimate = $container->make(\MyInvoice\Service\Accounting\Reports\YearEndTaxEstimateService::class, ['taxReturns' => $returns]);
            try {
                $estimate->estimate($this->supplier, $this->period);
                self::fail('Odhad nesmí skrýt chybu serveru.');
            } catch (\MyInvoice\Service\Tax\Return\TaxReturnException | \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException $error) {
                self::assertSame($failure, $error);
            }
            $this->expectExceptionObject($failure);
            $sources->dppoForecastForYear($this->supplier, 2026);
            return;
        }
        self::assertNull($sources->dppoForecastForYear($this->supplier, 2026));
        $estimate = $container->make(\MyInvoice\Service\Accounting\Reports\YearEndTaxEstimateService::class, ['taxReturns' => $returns]);
        self::assertSame('tax_unavailable', $estimate->estimate($this->supplier, $this->period)['reason']);
    }

    public static function forecastFailures(): array
    {
        return [
            'přiznání jde spočítat' => [null],
            'chyba přiznání' => [new \MyInvoice\Service\Tax\Return\TaxReturnException('missing_tax_constants', 'Synthetic', 422)],
            'změněné posouzení' => [new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException('nonprofit_tax_joint_changed', 'Synthetic', 409)],
            'chyba serveru' => [new \MyInvoice\Service\Tax\Return\TaxReturnException('synthetic_failure', 'Synthetic', 500)],
            'nedostupné posouzení' => [new \MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException('synthetic_failure', 'Synthetic', 503)],
        ];
    }

    /** Přehled, predikce CRM i ostatní položky čtou odhad doplatku DPPO; nespočitatelné přiznání je nesmí shodit. */
    public function testObligationForecastSkipsReturnThatCannotBeComputed(): void
    {
        $this->openPendingResult('12500.00');
        $deadline = (new \DateTimeImmutable('+30 days'))->format('Y-m-d');
        $this->draft(['filing_deadline' => $deadline]);
        $sources = $this->property('container')->get(\MyInvoice\Service\Accounting\Obligations\ExistingObligationSourceService::class);
        self::assertNull($sources->dppoForecastForYear($this->supplier, 2026));
        self::assertNotContains('dppo_forecast', array_column($sources->taxForecasts($this->supplier, date('Y-m-d'), $deadline), 'source_kind'));
    }

    public function testIncomeTaxReturnReportsPendingResultInsteadOfServerError(): void
    {
        $this->openPendingResult('12500.00');
        [$status, $body] = $this->http('GET', '/api/tax-return/po/2026');
        self::assertSame(422, $status, json_encode($body));
        self::assertSame('statement_result_pending_approval_unresolved', $body['error']['code']);
    }

    private function openPendingResult(string $amount): void
    {
        $this->openBalance('931', 'liability', $amount);
    }

    private function draft(array $inputs): void
    {
        $this->pdo->prepare("INSERT INTO income_tax_returns(supplier_id,year,taxpayer_type,status,inputs) VALUES(?,2026,'po','draft',?)")
            ->execute([$this->supplier, json_encode((object) $inputs)]);
    }

    private function draftRow(): array
    {
        $statement = $this->pdo->prepare("SELECT status,inputs,row_version FROM income_tax_returns WHERE supplier_id=? AND year=2026 AND taxpayer_type='po'");
        $statement->execute([$this->supplier]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private function account(string $code, string $type): int
    {
        $this->pdo->prepare("INSERT INTO chart_of_accounts(supplier_id,account_code,name,account_type) VALUES(?,?,'Synthetic opening balance',?)")->execute([$this->supplier, $code, $type]);
        return (int) $this->pdo->lastInsertId();
    }

    private function openBalance(string $code, string $type, string $amount): void
    {
        $pending = $this->account($code, $type);
        $bank = $this->property('accounts')['221'];
        $this->pdo->prepare("INSERT INTO journal_entries(supplier_id,period_id,entry_date,source_type) VALUES(?,?,'2025-07-01','opening')")->execute([$this->supplier, $this->period]);
        $entry = (int) $this->pdo->lastInsertId();
        foreach ([[$bank, 'debit'], [$pending, 'credit']] as $no => [$account, $side]) {
            $this->pdo->prepare('INSERT INTO journal_entry_lines(supplier_id,entry_id,line_no,account_id,side,amount) VALUES(?,?,?,?,?,?)')
                ->execute([$this->supplier, $entry, $no + 1, $account, $side, $amount]);
        }
        $this->pdo->prepare('UPDATE journal_entries SET posted_at=NOW() WHERE id=?')->execute([$entry]);
    }

    private function invoke(string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($this->fixture, $method))->invoke($this->fixture, ...$arguments);
    }

    private function property(string $name): mixed
    {
        return (new \ReflectionProperty($this->fixture, $name))->getValue($this->fixture);
    }

    private function http(string $method, string $path, array $payload = []): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withParsedBody($payload)->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->actor, 'role' => 'accountant'])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['csrf_token' => 'synthetic-dppo-http-csrf'])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic DPPO', 'staff', true,
                ['accounting' => 2, 'accounting.periods.close' => 2, 'reports' => 2, 'reports.finalize' => 2], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplier)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'))
            ->withHeader('Origin', 'https://example.test')
            ->withHeader('X-CSRF-Token', 'synthetic-dppo-http-csrf');
        $response = $this->app->handle($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }
}
