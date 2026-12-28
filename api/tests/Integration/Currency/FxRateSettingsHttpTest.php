<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Currency;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Middleware\TenantDomainMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Tenant\TenantDomainContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Nastavení pevných kurzů přes API: roční kurz patří k účetnímu období (§ 24 odst. 7 ZoÚ), měsíční ke kalendářnímu měsíci. */
#[Group('integration')]
final class FxRateSettingsHttpTest extends TestCase
{
    private const URL = '/api/accounting/fx-rate-settings';

    private Connection $db;
    private \Slim\App $app;
    private AccountingPeriodRepository $periods;
    private AccountingSupplierSettingsRepository $settings;
    private int $supplierId = 0;
    private int $userId = 0;
    /** @var list<string> dny, na které se aplikace zeptala ČNB */
    private array $asked = [];

    protected function setUp(): void
    {
        $container = Bootstrap::buildContainer();
        $cnb = $this->createStub(CnbExchangeRateClient::class);
        $cnb->method('getRate')->willReturnCallback(function (string $code, \DateTimeImmutable $day): array {
            $this->asked[] = $code . ' ' . $day->format('Y-m-d');
            return ['rate' => 24.35, 'rate_date' => $day->format('Y-m-d'), 'fallback_used' => false, 'source' => 'fresh'];
        });
        $container->set(CnbExchangeRateClient::class, $cnb);
        $this->db = $container->get(Connection::class);
        $this->periods = $container->get(AccountingPeriodRepository::class);
        $this->settings = $container->get(AccountingSupplierSettingsRepository::class);
        $this->app = \Slim\Factory\AppFactory::create(new ResponseFactory(), $container);
        \MyInvoice\Routes::register($this->app);
        $pdo = $this->db->pdo();
        $this->userId = (int) $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO supplier (company_name, street, city, zip, country_id, email, default_currency_id, default_vat_rate_id, taxpayer_type, accounting_mode, accounting_enabled)
            SELECT 'Syntetická firma s.r.o.', 'Zkušební 1', 'Vzorov', '10000', (SELECT id FROM countries WHERE iso2 = 'CZ' LIMIT 1), 'kurzy@example.com',
                (SELECT id FROM currencies WHERE code = 'CZK' ORDER BY id LIMIT 1), (SELECT id FROM vat_rates ORDER BY id LIMIT 1), 'po', 'double_entry', 1");
        $this->supplierId = (int) $pdo->lastInsertId();
        $this->periods->create($this->supplierId, 2025, '2025-01-01', '2025-12-31');
        $this->periods->create($this->supplierId, 2026, '2026-01-01', '2026-06-30');
        $this->periods->create($this->supplierId, 20262, '2026-07-01', '2027-06-30');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) $this->db->pdo()->rollBack();
    }

    public function testAnnualRateOfSecondPeriodStartsWithItsFirstDay(): void
    {
        [$status, $body] = $this->request('GET', '');
        self::assertSame(200, $status);
        self::assertSame([null, false], [$body['annual_period_from'], $body['annual_period_undecided']]);
        $listed = array_column($body['periods'], null, 'fiscal_year');
        self::assertSame(['fiscal_year' => 20262, 'label' => '2026/2', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30'], $listed[20262]);
        self::assertSame(['2026-01-01', '2026-06-30'], [$listed[2026]['starts_on'], $listed[2026]['ends_on']]);
        self::assertSame(['2027', '2026/2', '2026', '2025'], array_column($body['periods'], 'label'), 'Seznam jde od nejnovějšího.');

        foreach ([[20262, 0, '2026-07-01'], [2026, 0, '2026-01-01'], [2027, 0, '2027-07-01'], [2026, 9, '2026-09-01']] as [$year, $month, $day]) {
            [$status, $body] = $this->request('GET', "/cnb-prefill?currency=EUR&fiscal_year=$year&month=$month");
            self::assertSame([200, $day], [$status, $body['rate_date'] ?? null], "$year/$month");
        }
        self::assertSame(['EUR 2026-07-01', 'EUR 2026-01-01', 'EUR 2027-07-01', 'EUR 2026-09-01'], $this->asked);

        [$status, $body] = $this->request('PUT', '/rates', ['currency' => 'EUR', 'fiscal_year' => 20262, 'month' => 0, 'rate' => 24.35]);
        self::assertSame([200, [20262]], [$status, array_column($body['rates'], 'fiscal_year')]);
    }

    /** @return array<string,array{0:int,1:int}> */
    public static function invalid(): array
    {
        return ['měsíc u druhého období' => [20262, 3], 'první část s pořadím' => [20261, 0], 'mimo rozsah' => [1999, 0], 'nesmysl' => [202600, 0]];
    }

    #[DataProvider('invalid')]
    public function testInvalidPeriodIsRejectedWithoutWriting(int $year, int $month): void
    {
        [$status, $body] = $this->request('PUT', '/rates', ['currency' => 'EUR', 'fiscal_year' => $year, 'month' => $month, 'rate' => 25]);
        self::assertSame([422, 'validation_failed'], [$status, $body['error']['code'] ?? null]);
        self::assertSame(422, $this->request('GET', "/cnb-prefill?currency=EUR&fiscal_year=$year&month=$month")[0]);
        self::assertSame([], $this->request('GET', '')[1]['rates']);
        self::assertSame([], $this->asked);
    }

    public function testChoiceOfFirstPeriod(): void
    {
        [$status, $body] = $this->request('PUT', '/annual-period', ['fiscal_year' => 20262]);
        self::assertSame([409, 'annual_period_not_needed'], [$status, $body['error']['code'] ?? null], 'Firma bez starších kurzů nic nevolí.');

        $this->settings->setFxRateMode($this->supplierId, 'fixed_annual');
        $this->settings->setFxAnnualPeriodFrom($this->supplierId, AccountingSupplierSettingsRepository::FX_ANNUAL_UNDECIDED);
        self::assertSame([null, true], array_values(array_intersect_key($this->request('GET', '')[1], ['annual_period_from' => 1, 'annual_period_undecided' => 1])));
        foreach ([['fiscal_year' => 2019], ['fiscal_year' => '20262'], []] as $wrong) {
            self::assertSame(422, $this->request('PUT', '/annual-period', $wrong)[0]);
        }
        self::assertSame(403, $this->request('PUT', '/annual-period', ['fiscal_year' => 20262], 'readonly')[0]);
        [$status, $body] = $this->request('PUT', '/annual-period', ['fiscal_year' => 20262]);
        self::assertSame([200, '2026-07-01', false], [$status, $body['annual_period_from'], $body['annual_period_undecided']]);
        self::assertSame('2026-07-01', $this->request('GET', '')[1]['annual_period_from']);
        self::assertSame(1, (int) $this->db->pdo()->query("SELECT COUNT(*) FROM activity_log WHERE action = 'accounting.fx_annual_period_changed' AND entity_id = {$this->supplierId}")->fetchColumn());
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function request(string $method, string $path, array $body = [], string $role = 'admin'): array
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, self::URL . $path)
            ->withParsedBody($body)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => $role])
            ->withAttribute('auth.effective_role', new EffectiveRole(124, 'Synthetic', 'staff', true, $role === 'admin' ? ['accounting' => 2] : ['accounting' => 1], null))
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(TenantDomainMiddleware::ATTR_CONTEXT, new TenantDomainContext('canonical', 'example.test', 'https://example.test'));
        parse_str((string) parse_url(self::URL . $path, PHP_URL_QUERY), $query);
        $response = $this->app->handle($request->withQueryParams($query));
        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }
}
