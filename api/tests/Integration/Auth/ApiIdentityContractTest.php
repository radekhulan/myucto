<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\ApiScopeMiddleware;
use MyInvoice\Middleware\ApiVersionRewriteMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\PermissionMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Routes;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

#[Group('integration')]
final class ApiIdentityContractTest extends TestCase
{
    use IsolatedSupplierTrait;

    private \PDO $pdo;
    private ContainerInterface $container;
    private App $app;
    private int $company;
    private int $otherCompany;
    private int $user;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            self::markTestSkipped('cfg.php neexistuje, test vyžaduje testovací databázi.');
        }

        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $sourceCompany = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $sourceCompany, 'Testovací databáze musí obsahovat výchozí firmu.');

        $this->pdo->beginTransaction();
        $this->company = $this->createIsolatedSupplier($this->pdo, $sourceCompany);
        $this->otherCompany = $this->createIsolatedSupplier($this->pdo, $sourceCompany);
        $role = (int) $this->pdo->query("SELECT id FROM roles WHERE system_key = 'readonly'")->fetchColumn();
        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute(['api-contract-' . bin2hex(random_bytes(6)) . '@example.test', 'disabled', 'API contract', $role]);
        $this->user = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')
            ->execute([$this->user, $this->company]);

        AppFactory::setContainer($this->container);
        $this->app = AppFactory::create();
        Routes::register($this->app);
        $this->app->addRoutingMiddleware();
        $this->app->add(ApiScopeMiddleware::class);
        $this->app->add(PermissionMiddleware::class);
        $this->app->add(SupplierScopeMiddleware::class);
        $this->app->add(AuthMiddleware::class);
        $this->app->add(new ApiVersionRewriteMiddleware());
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    public function testUnboundTokenStaysUnboundWithOneCompany(): void
    {
        $token = $this->issueToken(null);
        $me = $this->get('/api/v1/auth/api-me', $token);
        self::assertSame($this->company, $me['supplier']['id']);
        self::assertArrayHasKey('supplier_id', $me['token']);
        self::assertNull($me['token']['supplier_id']);
    }

    public function testUnboundTokenCanSelectBetweenAssignedCompanies(): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')
            ->execute([$this->user, $this->otherCompany]);
        $token = $this->issueToken(null);
        foreach ([$this->company, $this->otherCompany] as $company) {
            $me = $this->get('/api/v1/auth/api-me', $token, $company);
            self::assertSame($company, $me['supplier']['id']);
            self::assertArrayHasKey('supplier_id', $me['token']);
            self::assertNull($me['token']['supplier_id']);
        }
        self::assertFalse($me['user']['is_superadmin']);
        self::assertIsInt($me['user']['role']['id']);
        self::assertSame('readonly', $me['user']['role']['system_key']);
        self::assertTrue($me['user']['role']['is_active']);

        $suppliers = $this->get('/api/v1/suppliers', $token);
        self::assertTrue(array_is_list($suppliers));
        self::assertSame([$this->company, $this->otherCompany], array_column($suppliers, 'id'));
        self::assertIsBool($suppliers[0]['is_vat_payer']);
        self::assertIsInt($suppliers[0]['clients_count']);
        self::assertIsInt($suppliers[0]['invoices_count']);
    }

    public function testBoundTokenCannotSelectOrReadAnotherCompany(): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')
            ->execute([$this->user, $this->otherCompany]);
        $token = $this->issueToken($this->company);
        $me = $this->get('/api/v1/auth/api-me', $token, $this->otherCompany);
        self::assertSame($this->company, $me['supplier']['id']);
        self::assertSame($this->company, $me['token']['supplier_id']);
        $suppliers = $this->get('/api/v1/suppliers', $token);
        self::assertSame([$this->company], array_column($suppliers, 'id'));
        $foreign = $this->get('/api/v1/suppliers/' . $this->otherCompany, $token, expectedStatus: 404);
        self::assertSame('not_found', $foreign['error']['code']);
    }

    public function testBrowserSessionHasNoTokenMetadata(): void
    {
        $manager = $this->container->get(SessionManager::class);
        $clock = $this->container->get(SecurityClock::class);
        $session = $manager->createInTransaction(
            $this->pdo,
            $clock->capture($this->pdo),
            $this->user,
            '127.0.0.1',
            'Synthetic API contract test',
            SessionAuthContext::legacy(),
        );
        $cookie = (string) $this->container->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
        $me = $this->get('/api/v1/auth/api-me', cookies: [$cookie => $session['token']]);
        self::assertSame('session', $me['auth_method']);
        self::assertSame($this->company, $me['supplier']['id']);
        self::assertNull($me['token']);
    }

    public function testRoleTokenCreatesDraftWithoutReadAccessAndRespectsCompanyPermissions(): void
    {
        $roleId = $this->createInvoiceTokenRole();
        $accountant = (int) $this->pdo->query("SELECT id FROM roles WHERE system_key = 'accountant'")->fetchColumn();
        $this->pdo->prepare('UPDATE user_suppliers SET role_id = ? WHERE user_id = ? AND supplier_id = ?')
            ->execute([$accountant, $this->user, $this->company]);
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')
            ->execute([$this->user, $this->otherCompany]);
        $token = $this->issueToken(null, $roleId);
        $legacy = $this->issueToken(null);

        $me = $this->get('/api/v1/auth/api-me', $token, $this->company);
        self::assertSame($roleId, $me['token']['role_id']);
        self::assertSame('Synthetic invoice intake', $me['token']['role_name']);
        self::assertNull($this->get('/api/v1/auth/api-me', $legacy)['token']['role_id']);

        $this->pdo->prepare("INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, is_default)
                             VALUES (?, 'CZK', 'CZK', 'Kč', 'Česká koruna', 'Czech Koruna', 1)")
            ->execute([$this->company]);
        $this->pdo->prepare('UPDATE supplier SET default_currency_id = ? WHERE id = ?')
            ->execute([(int) $this->pdo->lastInsertId(), $this->company]);
        $client = $this->container->get(ClientRepository::class)->create(
            ['company_name' => 'Synthetic customer'],
            $this->company,
        );
        $body = ['client_id' => $client, 'issue_date' => '2026-02-01', 'items' => []];
        $draft = $this->call('/api/v1/invoices', $token, $this->company, expectedStatus: 201, method: 'POST', body: $body);
        self::assertSame('draft', $draft['status']);
        foreach (['/api/v1/invoices', '/api/v1/invoices/' . $draft['id']] as $path) {
            self::assertSame('forbidden_permission', $this->get($path, $token, $this->company, expectedStatus: 403)['error']['code']);
            $this->get($path, $legacy, $this->company);
        }
        $this->call('/api/v1/invoices/' . $draft['id'], $token, $this->company, expectedStatus: 403, method: 'HEAD');
        self::assertSame('forbidden_permission', $this->call('/api/v1/invoices', $token, $this->otherCompany,
            expectedStatus: 403, method: 'POST', body: $body)['error']['code']);
        self::assertSame('insufficient_scope', $this->call('/api/v1/invoices', $legacy, $this->company,
            expectedStatus: 403, method: 'POST', body: $body)['error']['code']);

        $this->pdo->prepare("UPDATE role_permissions SET access_level = 0 WHERE role_id = ? AND permission_key = 'invoices.create'")
            ->execute([$roleId]);
        self::assertSame('forbidden_permission', $this->call('/api/v1/invoices', $token, $this->company,
            expectedStatus: 403, method: 'POST', body: $body)['error']['code']);
    }

    public function testTokenFailsWhenItsRoleIsDisabledOrDeleted(): void
    {
        $roleId = $this->createInvoiceTokenRole();
        $token = $this->issueToken($this->company, $roleId);
        $this->pdo->prepare('UPDATE roles SET is_active = 0 WHERE id = ?')->execute([$roleId]);
        self::assertSame('invalid_token', $this->get('/api/v1/auth/api-me', $token, expectedStatus: 401)['error']['code']);

        $this->pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$roleId]);
        self::assertSame('invalid_token', $this->get('/api/v1/auth/api-me', $token, expectedStatus: 401)['error']['code']);
    }

    public function testVersionAndAuthenticationErrorShapes(): void
    {
        $version = $this->get('/api/v1/version');
        self::assertSame(['current', 'latest', 'has_update', 'release_url'], array_keys($version));
        self::assertIsString($version['current']);
        self::assertTrue($version['latest'] === null || is_string($version['latest']));
        self::assertIsBool($version['has_update']);
        self::assertTrue($version['release_url'] === null || is_string($version['release_url']));

        foreach (['/api/v1/auth/api-me', '/api/v1/suppliers'] as $path) {
            $noLogin = $this->get($path, expectedStatus: 401);
            self::assertSame('unauthenticated', $noLogin['error']['code']);
            $denied = $this->get($path, 'synthetic-invalid-token', expectedStatus: 401);
            self::assertSame('invalid_token', $denied['error']['code']);
        }
    }

    private function createInvoiceTokenRole(): int
    {
        $this->pdo->exec("INSERT INTO roles (name, role_type) VALUES ('Synthetic invoice intake', 'staff')");
        $roleId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO role_permissions (role_id, permission_key, access_level)
                             VALUES (?, 'invoices.create', 2)")->execute([$roleId]);
        return $roleId;
    }

    private function issueToken(?int $company, ?int $roleId = null): string
    {
        return $this->container->get(ApiTokenService::class)->generateInTransaction(
            $this->pdo, $this->user, $company, 'API contract test', 'read', seatGate: false, roleId: $roleId,
        )['plaintext'];
    }

    private function get(
        string $path,
        ?string $token = null,
        ?int $supplierId = null,
        array $cookies = [],
        int $expectedStatus = 200,
    ): array {
        return $this->call($path, $token, $supplierId, $cookies, $expectedStatus);
    }

    private function call(
        string $path,
        ?string $token = null,
        ?int $supplierId = null,
        array $cookies = [],
        int $expectedStatus = 200,
        string $method = 'GET',
        ?array $body = null,
    ): array {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'https://example.test' . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withCookieParams($cookies);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }
        if ($supplierId !== null) {
            $request = $request->withHeader('X-Supplier-Id', (string) $supplierId);
        }
        $response = $this->app->handle($request);
        $raw = (string) $response->getBody();
        self::assertSame($expectedStatus, $response->getStatusCode(), $raw);
        return $method === 'HEAD' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
