<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Action\Auth\MobileOidcAction;
use MyInvoice\Action\Auth\PasswordTokenAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Symfony\Component\Clock\NativeClock;
use MyInvoice\Middleware\AppDemoAccessMiddleware;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\RoleRepository;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\MfaStepUpService;
use MyInvoice\Service\Auth\MobileOidcAccess;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\Auth\TotpService;
use MyInvoice\Service\Demo\AppDemoAccess;
use MyInvoice\Service\OAuth\Pkce;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

#[Group('integration')]
final class MobileAuthorizationTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const PERMISSIONS = ['profile.tokens' => 2, 'invoices.create' => 2, 'invoices.issue' => 2, 'invoices.mark_paid' => 2, 'eet.accept_payment' => 2];
    private const ORIGIN = 'https://eet.myucto.online';

    private \DI\Container $container;
    private \PDO $pdo;
    private Connection $db;
    private int $role = 0;
    private int $user = 0;
    private int $company = 0;
    private int $other = 0;
    private string $email;
    private string $verifier;
    private string $session;
    private int $identity;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            self::markTestSkipped('Test vyžaduje cfg.php a izolovanou testovací databázi.');
        }
        $container = Bootstrap::buildContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $this->container = $container;
        $this->db = $container->get(Connection::class);
        $this->pdo = $this->db->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->company = $this->createIsolatedSupplier($this->pdo, $source);
        $this->other = $this->createIsolatedSupplier($this->pdo, $source);
        $unique = bin2hex(random_bytes(6));
        $this->email = 'mobile-' . $unique . '@example.test';
        $role = $container->get(RoleRepository::class)->create('Mobile ' . $unique, 'staff', self::PERMISSIONS);
        $this->role = $role['id'];
        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$this->email, 'disabled', 'Mobile', $this->role]);
        $this->user = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->user, $this->company]);
        $this->pdo->prepare("INSERT INTO user_external_identities (user_id, provider, issuer, subject, linked_by) VALUES (?, 'google', 'https://accounts.google.com', ?, 'self')")
            ->execute([$this->user, $unique]);
        $this->identity = (int) $this->pdo->lastInsertId();
        $this->verifier = bin2hex(random_bytes(32));
        $this->session = $container->get(SessionManager::class)->create($this->user, '127.0.0.1', 'integration',
            new SessionAuthContext('oidc:google', 'basic', externalIdentityId: $this->identity))['token'];
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo) || $this->user === 0) return;
        $this->pdo->prepare('DELETE FROM mobile_oidc_authorizations WHERE user_id = ?')->execute([$this->user]);
        $this->pdo->prepare('DELETE FROM mobile_oidc_codes WHERE user_id = ?')->execute([$this->user]);
        $this->pdo->prepare('DELETE FROM myeet_checkouts WHERE user_id = ?')->execute([$this->user]);
        $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->user]);
        $this->pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$this->role]);
        $this->pdo->prepare('DELETE FROM supplier WHERE id IN (?, ?)')->execute([$this->company, $this->other]);
    }

    public function testAuthorizationRequiresProofBoundToSelectedCompanyAndRedeemsOnce(): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->user, $this->other]);
        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        $action = $this->action();
        $params = $this->authorizationParams();
        $options = $this->authorize($action, 'GET', $params);
        self::assertSame(200, $options->getStatusCode());
        self::assertSame($this->email, $this->body($options)['email']);
        $companyIds = array_column($this->body($options)['companies'], 'id');
        self::assertContains($this->company, $companyIds);
        self::assertContains($this->other, $companyIds);

        $post = $params + ['supplier_id' => $this->company];
        $challenge = $this->body($this->authorize($action, 'POST', $post));
        self::assertSame(['totp'], $challenge['methods']);
        self::assertSame(MfaStepUpService::mobileAuthorizationOperation($challenge['authorization']), $challenge['operation']);
        $other = $this->body($this->authorize($action, 'POST', $params + ['supplier_id' => $this->other]));
        self::assertNotSame($challenge['operation'], $other['operation']);

        self::assertSame(403, $this->authorize($action, 'POST', ['authorization' => $other['authorization'], 'password' => 'a password'])->getStatusCode());
        $grants = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_codes WHERE user_id = ?');
        $grants->execute([$this->user]);
        self::assertSame(0, (int) $grants->fetchColumn());

        $proof = ['authorization' => $challenge['authorization'], 'totp_code' => (new TotpService())->currentCode($secret)];
        $verified = $this->authorize($action, 'POST', $proof + ['supplier_id' => $this->other]);
        self::assertSame(200, $verified->getStatusCode(), (string) $verified->getBody());
        parse_str((string) parse_url($this->body($verified)['redirect_url'], PHP_URL_QUERY), $return);
        self::assertSame($params['state'], $return['state']);
        self::assertSame(403, $this->authorize($action, 'POST', $proof)->getStatusCode());

        $payload = ['code' => $return['code'], 'code_verifier' => $this->verifier, 'device_name' => 'Synthetic device'];
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/public/mobile-auth/token')->withParsedBody($payload);
        self::assertSame(201, $action->token($request, new \Slim\Psr7\Response())->getStatusCode());
        self::assertSame(400, $action->token($request, new \Slim\Psr7\Response())->getStatusCode());
        $token = $this->pdo->prepare('SELECT supplier_id FROM api_tokens WHERE user_id = ?');
        $token->execute([$this->user]);
        self::assertSame($this->company, (int) $token->fetchColumn());
    }

    public function testCompanyAfterMyeetGracePeriodIsNotOffered(): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->user, $this->other]);
        $license = $this->pdo->prepare(
            'INSERT INTO myeet_checkouts (order_id, payment_id, payload_hash, user_id, supplier_id, sale_managed, license_valid_until, license_readonly_until)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?)'
        );
        $license->execute(['ME' . bin2hex(random_bytes(12)), (string) random_int(1000000000, 9999999999), str_repeat('a', 64),
            $this->user, $this->company, time() - 120, time() - 60]);
        $license->execute(['ME' . bin2hex(random_bytes(12)), (string) random_int(1000000000, 9999999999), str_repeat('b', 64),
            $this->user, $this->other, time() - 120, time() + 600]);
        $action = $this->action();

        $companyIds = array_column($this->body($this->authorize($action, 'GET', $this->authorizationParams()))['companies'], 'id');
        self::assertNotContains($this->company, $companyIds, 'Po lhůtě jen pro čtení se firma do mobilu nepřipojí.');
        self::assertContains($this->other, $companyIds, 'Ve lhůtě jen pro čtení zůstává čtení a export z mobilu.');

        $this->pdo->prepare('DELETE FROM user_suppliers WHERE user_id = ? AND supplier_id = ?')->execute([$this->user, $this->other]);
        $ended = $this->authorize($this->action(), 'GET', $this->authorizationParams());
        self::assertSame(402, $ended->getStatusCode());
        self::assertSame('myeet_license_expired', $this->body($ended)['error']['code'] ?? null);
    }

    public function testAuthorizeErrorsReturnToAppOnlyWithValidState(): void
    {
        $action = $this->action();
        $this->pdo->prepare('DELETE FROM user_suppliers WHERE user_id = ?')->execute([$this->user]);
        $params = $this->authorizationParams();
        $location = 'myucto://oauth/callback?state=' . $params['state'] . '&error=mobile_company_unavailable';

        $json = $this->authorize($action, 'GET', $params);
        self::assertSame(403, $json->getStatusCode());
        self::assertSame('mobile_company_unavailable', $this->body($json)['error']['code'] ?? null);
        self::assertSame($location, $this->body($json)['error']['redirect_url'] ?? null);
        $html = $this->authorize($action, 'GET', $params, 'text/html');
        self::assertSame(303, $html->getStatusCode());
        self::assertSame($location, $html->getHeaderLine('Location'));

        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->user, $this->company]);
        $this->pdo->prepare(
            'INSERT INTO myeet_checkouts (order_id, payment_id, payload_hash, user_id, supplier_id, sale_managed, license_valid_until, license_readonly_until)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?)'
        )->execute(['ME' . bin2hex(random_bytes(12)), (string) random_int(1000000000, 9999999999), str_repeat('c', 64),
            $this->user, $this->company, time() - 120, time() - 60]);
        $params['redirect_uri'] = 'myucto-dev://oauth/callback';
        $expired = $this->authorize($this->action(), 'GET', $params, 'text/html');
        self::assertSame(303, $expired->getStatusCode());
        self::assertSame('myucto-dev://oauth/callback?state=' . $params['state'] . '&error=myeet_license_expired', $expired->getHeaderLine('Location'));

        foreach ([['state' => 'abc'], ['state' => strtoupper($params['state'])], ['redirect_uri' => 'https://example.test/callback'],
            ['redirect_uri' => 'myucto://oauth/callback/../x']] as $invalid) {
            foreach (['application/json', 'text/html'] as $accept) {
                $res = $this->authorize($action, 'GET', $invalid + $params, $accept);
                self::assertSame(400, $res->getStatusCode());
                self::assertSame('', $res->getHeaderLine('Location'));
                self::assertStringNotContainsString('redirect_url', (string) $res->getBody());
            }
        }
    }

    public function testPasswordConfirmationIsOptInAndBoundToAuthorization(): void
    {
        $password = 'Synthetic local password';
        $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$this->container->get(PasswordHasher::class)->hash($password), $this->user]);
        $params = $this->authorizationParams() + ['supplier_id' => $this->company];
        $ordinary = $this->authorize($this->action(), 'POST', $params);
        self::assertArrayHasKey('redirect_url', $this->body($ordinary));

        $this->verifier = Pkce::verifier();
        $params = $this->authorizationParams() + ['supplier_id' => $this->company];
        $action = $this->action(requirePassword: true);
        $challenge = $this->body($this->authorize($action, 'POST', $params + ['password' => $password]));
        self::assertSame(['password'], $challenge['methods']);
        self::assertArrayNotHasKey('redirect_url', $challenge);
        $proof = ['authorization' => $challenge['authorization'], 'password' => $password];
        $approved = $this->authorize($action, 'POST', $proof);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());
        self::assertSame(403, $this->authorize($action, 'POST', $proof)->getStatusCode());
        parse_str((string) parse_url($this->body($approved)['redirect_url'], PHP_URL_QUERY), $returned);
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/public/mobile-auth/token')
            ->withParsedBody(['code' => $returned['code'], 'code_verifier' => $this->verifier, 'device_name' => 'Synthetic device']);
        self::assertSame(201, $action->token($request, new \Slim\Psr7\Response())->getStatusCode());
    }

    public function testPublicDemoCredentialsAndWritesRequireDedicatedPlaygroundCompany(): void
    {
        $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $password = 'Synthetic public password';
        $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$this->container->get(PasswordHasher::class)->hash($password), $this->user]);
        $this->pdo->prepare("INSERT INTO eet_units (supplier_id,unit_number,name,kind,valid_from) VALUES (?,1,'Test','premises',CURRENT_DATE)")->execute([$this->company]);
        $unit = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO eet_devices (supplier_id,unit_id,code,name) VALUES (?,?,'TEST','Test')")->execute([$this->company,$unit]);
        $device = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO eet_settings (supplier_id,enabled,environment,active_from,default_device_id) VALUES (?,1,'playground',CURRENT_DATE,?)")
            ->execute([$this->company,$device]);
        $config = new Config([
            'app' => ['url' => self::ORIGIN], 'db' => ['name' => $database], 'auth' => ['password_token' => ['enabled' => true]],
            'app_demo' => ['enabled' => true, 'user_id' => $this->user, 'supplier_id' => $this->company, 'expected_host' => 'eet.myucto.online',
                'expected_database' => $database, 'email' => $this->email, 'password' => $password],
        ]);
        $demo = new AppDemoAccess($config, $this->db, new MfaPolicyService($config), new LoginPolicyService($config, new OidcProviderRegistry($config)));
        self::assertSame(['enabled' => false], $demo->status('other.example.test'));
        self::assertSame(['enabled' => true, 'email' => $this->email, 'password' => $password], $demo->status('eet.myucto.online'));
        $login = $this->container->make(PasswordTokenAction::class, ['appDemo' => $demo, 'config' => $config]);
        $credentials = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/auth/password-token', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withParsedBody(['email' => $this->email, 'password' => $password, 'device_name' => 'Shared phone']);
        for ($requestNumber = 0; $requestNumber < 2; $requestNumber++) {
            $issued = $login($credentials, new \Slim\Psr7\Response());
            self::assertSame(201, $issued->getStatusCode());
            self::assertEqualsWithDelta(86400, strtotime($this->body($issued)['expires_at']) - time(), 5);
        }
        $valid = $this->pdo->prepare('SELECT COUNT(*) FROM api_tokens WHERE user_id = ? AND supplier_id = ? AND revoked_at IS NULL');
        $valid->execute([$this->user, $this->company]);
        self::assertSame(2, (int) $valid->fetchColumn());

        $middleware = new AppDemoAccessMiddleware($demo, new ResponseFactory());
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new \Slim\Psr7\Response(204));
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/mobile/receipts')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->user])->withAttribute(AuthMiddleware::ATTR_METHOD, 'bearer')
            ->withAttribute(AuthMiddleware::ATTR_API_TOKEN, ['supplier_id' => $this->company])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->company);
        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(204, $middleware->process($request->withMethod('GET'), $handler)->getStatusCode());
        $cancelReceipt = $request->withUri($request->getUri()->withPath('/api/mobile/receipts/12/cancel'));
        $cancelDenied = $middleware->process($cancelReceipt, $handler);
        self::assertSame(403, $cancelDenied->getStatusCode());
        self::assertSame('app_demo_read_only', $this->body($cancelDenied)['error']['code']);
        $passwordChange = $request->withUri($request->getUri()->withPath('/api/auth/change-password'));
        self::assertSame(403, $middleware->process($passwordChange, $handler)->getStatusCode());
        self::assertSame(403, $middleware->process($request->withMethod('GET')->withoutAttribute(AuthMiddleware::ATTR_API_TOKEN), $handler)->getStatusCode());
        self::assertSame(403, $middleware->process($request->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->other), $handler)->getStatusCode());
        $this->pdo->prepare("UPDATE eet_settings SET environment = 'production' WHERE supplier_id = ?")->execute([$this->company]);
        self::assertSame(['enabled' => false], $demo->status('eet.myucto.online'));
        self::assertSame(403, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(403, $middleware->process($request->withMethod('GET'), $handler)->getStatusCode());
    }

    private function authorizationParams(): array
    {
        return [
            'provider' => 'google', 'state' => bin2hex(random_bytes(32)), 'code_challenge' => Pkce::challenge($this->verifier),
            'redirect_uri' => 'myucto://oauth/callback',
        ];
    }

    private function action(bool $requirePassword = false): MobileOidcAction
    {
        $config = new Config(['app' => ['url' => self::ORIGIN], 'myeet' => ['sale_managed' => true], 'auth' => [
            'mobile_oidc' => ['enabled' => true, 'require_password_without_mfa' => $requirePassword], 'oidc' => ['enabled' => true, 'providers' => [
                'google' => ['enabled' => true, 'client_id' => '123-synthetic.apps.googleusercontent.com', 'client_secret' => 'synthetic'],
            ]],
        ]]);
        $myeet = new MyeetCompanyAccess($this->db, $config, new NativeClock());
        $suppliers = new SupplierAccessResolver($this->db, $this->container->get(\MyInvoice\Repository\UserSupplierRepository::class), myeet: $myeet);
        $access = $this->container->make(MobileOidcAccess::class, [
            'config' => $config, 'providers' => new OidcProviderRegistry($config),
            'myeet' => $myeet, 'supplierAccess' => $suppliers,
            'roles' => $this->container->make(PermissionResolver::class, ['supplierAccess' => $suppliers]),
        ]);
        return $this->container->make(MobileOidcAction::class, ['access' => $access]);
    }

    private function authorize(MobileOidcAction $action, string $method, array $params, string $accept = 'application/json'): Response
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, self::ORIGIN . '/api/auth/mobile/authorize')
            ->withHeader('Accept', $accept)->withQueryParams($params)->withParsedBody($params)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->user, 'email' => $this->email, 'role_id' => $this->role])
            ->withAttribute(AuthMiddleware::ATTR_SESSION, ['auth_method' => 'oidc:google', 'external_identity_id' => $this->identity, 'created_at' => time()])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_TOKEN, $this->session);
        return $action->authorize($request, new \Slim\Psr7\Response());
    }

    private function body(Response $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
