<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\MyeetRenewal;
use MyInvoice\Service\Auth\SecurityClock;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

#[Group('integration')]
final class MyeetCompanyAccessTest extends TestCase
{
    use IsolatedSupplierTrait;

    private const ORIGIN = 'https://eet.myucto.online';
    private \PDO $pdo;
    private string $syncToken;
    private string $order;
    private int $company;
    private int $other;
    private int $owner;
    private int $member;
    private int $support;
    private bool $committedFixtures = false;

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            self::markTestSkipped('Test vyžaduje izolovanou testovací databázi.');
        }
        $this->syncToken = bin2hex(random_bytes(32));
        $this->order = 'ME' . bin2hex(random_bytes(12));
        $this->pdo = $this->app()->getContainer()->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        self::assertGreaterThan(0, $source);
        $this->pdo->beginTransaction();
        $this->company = $this->createIsolatedSupplier($this->pdo, $source);
        $this->other = $this->createIsolatedSupplier($this->pdo, $source);
        $this->pdo->prepare('UPDATE supplier SET company_name = ? WHERE id = ?')
            ->execute(['MyEET expired synthetic company', $this->company]);
        $this->owner = $this->user('admin', [$this->company]);
        $this->member = $this->user('admin', [$this->company, $this->other]);
        $this->support = $this->user('superadmin', []);
        $this->pdo->prepare('UPDATE users SET default_supplier_id = ? WHERE id = ?')->execute([$this->company, $this->member]);
        $this->pdo->prepare(
            'INSERT INTO myeet_checkouts (order_id, payment_id, payload_hash, user_id, supplier_id, sale_managed, license_valid_until)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        )->execute([$this->order, (string) random_int(1000000000, 9999999999), str_repeat('6', 64),
            $this->owner, $this->company, time() + 600]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if ($this->committedFixtures) {
            foreach (['eet_settings_history', 'eet_settings', 'eet_devices', 'eet_units', 'myeet_checkouts'] as $table) {
                $this->pdo->prepare("DELETE FROM {$table} WHERE supplier_id = ?")->execute([$this->company]);
            }
            $this->pdo->prepare('DELETE FROM users WHERE id IN (?, ?, ?)')->execute([$this->owner, $this->member, $this->support]);
            $this->pdo->prepare('DELETE FROM supplier WHERE id IN (?, ?)')->execute([$this->company, $this->other]);
        }
    }

    public function testCheckoutHandoffUsesTheSignedChallengeAndBrowserAccount(): void
    {
        $session = $this->session($this->owner);
        $challenge = bin2hex(random_bytes(32));
        $expires = time() + 300;
        $signature = hash_hmac('sha256', "myeet:checkout:start:v1\naccount\n$challenge\n$expires", $this->syncToken);
        $path = '/api/auth/myeet/checkout?' . http_build_query(compact('challenge', 'expires', 'signature'));
        self::assertSame(401, $this->request('GET', $path)->getStatusCode());

        $response = $this->request('GET', $path, $session);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('https://myeet.cz/payment/authorized?code=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $raw = sodium_base642bin($params['code'], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = hash_hmac('sha256', 'myeet:checkout:identity:v1', $this->syncToken, true);
        $claims = json_decode(sodium_crypto_secretbox_open(substr($raw, strlen($nonce)), $nonce, $key), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->owner, $claims['user_id']);
        self::assertSame($challenge, $claims['challenge']);
        self::assertSame('account', $claims['provider']);

        $rejected = $this->request('GET', str_replace($signature, str_repeat('0', 64), $path), $session);
        self::assertSame('https://myeet.cz/payment/authorized', $rejected->getHeaderLine('Location'));
    }

    public function testRenewalRequiresTheSelectedCompanyWhenTwoSubscriptionsHaveExpired(): void
    {
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->owner, $this->other]);
        $this->pdo->prepare('UPDATE myeet_checkouts SET license_valid_until = ? WHERE order_id = ?')->execute([time() - 1, $this->order]);
        $otherOrder = 'ME' . bin2hex(random_bytes(12));
        $this->pdo->prepare('INSERT INTO myeet_checkouts (order_id, payment_id, payload_hash, user_id, supplier_id, sale_managed, license_valid_until) VALUES (?, ?, ?, ?, ?, 1, ?)')
            ->execute([$otherOrder, (string) random_int(1000000000, 9999999999), str_repeat('7', 64), $this->owner, $this->other, time() - 1]);
        $session = $this->session($this->owner);

        $me = $this->body($this->request('GET', '/api/auth/me', $session), 200);
        self::assertSame([$this->company, $this->other], array_column($me['myeet_renewal_companies'], 'id'));
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/auth/myeet/renew')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->owner]);
        $renewal = $this->app()->getContainer()->get(MyeetRenewal::class);
        self::assertNull($renewal->order($request));
        self::assertSame($this->order, $renewal->order($request, [$this->company])['order_id']);
        self::assertSame($otherOrder, $renewal->order($request, [$this->other])['order_id']);
        self::assertNull($renewal->order($request->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->member]), [$this->other]));
    }

    public function testExpiryBlocksAllMembersAndExistingTokensUntilVerifiedRenewal(): void
    {
        $ownerSession = $this->session($this->owner);
        $memberSession = $this->session($this->member);
        $supportSession = $this->session($this->support);
        $token = $this->app()->getContainer()->get(ApiTokenService::class)->generateInTransaction(
            $this->pdo, $this->member, $this->company, 'MyEET synthetic mobile', 'read_write', seatGate: false,
        )['plaintext'];
        $me = $this->body($this->request('GET', '/api/auth/me', $memberSession), 200);
        self::assertSame([$this->company, $this->other], array_column($me['suppliers'], 'id'));
        self::assertSame($this->company, $me['current_supplier_id']);
        self::assertFalse($me['myeet_company_blocked']);

        $this->pdo->prepare('UPDATE myeet_checkouts SET license_valid_until = ? WHERE order_id = ?')
            ->execute([time() - 1, $this->order]);

        $owner = $this->body($this->request('GET', '/api/auth/me', $ownerSession, $this->company), 200);
        self::assertSame([], $owner['suppliers']);
        self::assertSame(0, $owner['current_supplier_id']);
        self::assertTrue($owner['myeet_company_blocked']);
        self::assertTrue($owner['myeet_renewal_available']);

        $member = $this->body($this->request('GET', '/api/auth/me', $memberSession, $this->company), 200);
        self::assertSame([$this->other], array_column($member['suppliers'], 'id'));
        self::assertSame($this->other, $member['current_supplier_id']);
        self::assertTrue($member['myeet_company_blocked']);
        self::assertFalse($member['myeet_renewal_available']);
        $suppliers = $this->body($this->request('GET', '/api/v1/suppliers', $memberSession), 200);
        self::assertSame([$this->other], array_column($suppliers, 'id'));
        self::assertStringNotContainsString('MyEET expired synthetic company', json_encode($suppliers));
        $this->body($this->request('GET', '/api/v1/suppliers/' . $this->company, $memberSession, $this->other), 404);
        $blocked = $this->body($this->request('GET', '/api/v1/suppliers', $memberSession, $this->company), 402);
        self::assertSame('myeet_license_expired', $blocked['error']['code']);
        $this->body($this->request('POST', '/api/clients', $memberSession, $this->company, body: []), 402);

        $bound = $this->body($this->request('GET', '/api/v1/auth/api-me', supplier: $this->other, token: $token), 200);
        self::assertNull($bound['supplier']);
        self::assertSame('expired', $bound['myeet_license']['state']);
        self::assertSame($this->company, $bound['token']['supplier_id']);
        $this->body($this->request('GET', '/api/v1/suppliers', supplier: $this->other, token: $token), 402);
        $support = $this->body($this->request('GET', '/api/auth/me', $supportSession, $this->company), 200);
        self::assertContains($this->company, array_column($support['suppliers'], 'id'));

        $denied = $this->body($this->request('POST', '/api/auth/myeet/renew', $memberSession, $this->company, body: []), 404);
        self::assertSame('myeet_renewal_unavailable', $denied['error']['code']);
        $this->body($this->request('POST', '/api/auth/myeet/renew', $ownerSession, $this->company, body: [], csrf: false), 403);
        $boundRenewal = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/auth/myeet/renew')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->owner]);
        self::assertSame(['order_id' => $this->order, 'user_id' => $this->owner, 'supplier_id' => $this->company, 'sandbox' => false],
            $this->app()->getContainer()->get(MyeetRenewal::class)->order($boundRenewal));

        $this->body($this->request('POST', '/api/public/myeet/license', body: [
            'order_id' => $this->order, 'user_id' => $this->owner, 'supplier_id' => $this->company,
            'valid_until' => time() + 3600, 'version' => 1, 'sandbox' => false, 'readonly_until' => 0,
        ]), 200);
        $restored = $this->body($this->request('GET', '/api/auth/me', $ownerSession, $this->company), 200);
        self::assertSame([$this->company], array_column($restored['suppliers'], 'id'));
        self::assertFalse($restored['myeet_renewal_available']);
        $bound = $this->body($this->request('GET', '/api/v1/auth/api-me', supplier: $this->other, token: $token), 200);
        self::assertSame($this->company, $bound['supplier']['id']);
        self::assertSame('active', $bound['myeet_license']['state']);
    }

    public function testBlockedCompanyTokensAndMcpGrantsStayListedForRevocation(): void
    {
        $tokens = $this->app()->getContainer()->get(ApiTokenService::class);
        $ownerToken = $tokens->generateInTransaction($this->pdo, $this->owner, $this->company, 'MyEET synthetic owner', 'read', seatGate: false);
        $memberToken = $tokens->generateInTransaction($this->pdo, $this->member, $this->company, 'MyEET synthetic member', 'read', seatGate: false);
        $clientId = 'myeet-synthetic-' . bin2hex(random_bytes(4));
        $this->pdo->prepare("INSERT INTO mcp_oauth_clients (client_id, client_name, redirect_uris) VALUES (?, 'Synthetic MCP', '[]')")
            ->execute([$clientId]);
        $this->pdo->prepare(
            "INSERT INTO mcp_oauth_grants (client_id, user_id, supplier_id, scope, resource, refresh_hash, access_token_id, expires_at)
             VALUES (?, ?, ?, 'read', ?, ?, ?, FROM_UNIXTIME(?))"
        )->execute([$clientId, $this->owner, $this->company, self::ORIGIN . '/mcp', hash('sha256', random_bytes(16)),
            $ownerToken['id'], time() + 3600]);
        $ownerSession = $this->session($this->owner);
        $memberSession = $this->session($this->member);
        $this->pdo->prepare('UPDATE myeet_checkouts SET license_valid_until = ? WHERE order_id = ?')
            ->execute([time() - 1, $this->order]);
        // Odebrání připojení MCP otevírá vlastní transakci, fixture proto musí být potvrzené.
        $this->pdo->commit();
        $this->committedFixtures = true;
        try {
            $this->assertBlockedCompanyTokens($ownerSession, $memberSession, $ownerToken, $memberToken);
        } finally {
            $this->pdo->prepare('DELETE FROM mcp_oauth_grants WHERE client_id = ?')->execute([$clientId]);
            $this->pdo->prepare('DELETE FROM mcp_oauth_clients WHERE client_id = ?')->execute([$clientId]);
            $this->pdo->prepare('DELETE FROM api_tokens WHERE user_id IN (?, ?)')->execute([$this->owner, $this->member]);
        }
    }

    private function assertBlockedCompanyTokens(array $ownerSession, array $memberSession, array $ownerToken, array $memberToken): void
    {
        $this->body($this->request('GET', '/api/v1/suppliers', supplier: $this->company, token: $ownerToken['plaintext']), 402);
        $owner = $this->body($this->request('GET', '/api/auth/tokens', $ownerSession), 200);
        $listed = array_column($owner['tokens'], null, 'id');
        self::assertTrue($listed[$ownerToken['id']]['supplier_blocked']);
        $grants = $this->body($this->request('GET', '/api/mcp/grants', $ownerSession), 200)['grants'];
        self::assertSame([true], array_column($grants, 'supplier_blocked'));

        $member = $this->body($this->request('GET', '/api/auth/tokens', $memberSession), 200);
        self::assertTrue(array_column($member['tokens'], null, 'id')[$memberToken['id']]['supplier_blocked']);

        $this->body($this->request('DELETE', '/api/auth/tokens/' . $ownerToken['id'], $ownerSession), 200);
        $this->body($this->request('DELETE', '/api/mcp/grants/' . $grants[0]['id'], $ownerSession), 200);
        self::assertNotNull($this->pdo->query('SELECT revoked_at FROM api_tokens WHERE id = ' . (int) $ownerToken['id'])->fetchColumn());
        // Mimo vlastní tokeny zůstává zablokovaný uživatel bez přístupu.
        $this->body($this->request('POST', '/api/auth/tokens', $ownerSession, body: ['name' => 'x', 'scope' => 'read']), 402);
        $this->body($this->request('GET', '/api/auth/tokens', token: $memberToken['plaintext']), 402);
    }

    public function testReadonlyGracePeriodOffersRenewalToPayerAndKeepsWritesBlocked(): void
    {
        $ownerSession = $this->session($this->owner);
        $memberSession = $this->session($this->member);
        $readonlyUntil = time() + 86400 * 20;
        $this->pdo->prepare('UPDATE myeet_checkouts SET license_valid_until = ?, license_readonly_until = ? WHERE order_id = ?')
            ->execute([time() - 1, $readonlyUntil, $this->order]);

        $owner = $this->body($this->request('GET', '/api/auth/me', $ownerSession, $this->company), 200);
        self::assertSame([$this->company], array_column($owner['suppliers'], 'id'));
        self::assertSame($readonlyUntil, $owner['suppliers'][0]['myeet_readonly_until']);
        self::assertFalse($owner['myeet_company_blocked']);
        self::assertTrue($owner['myeet_renewal_available']);

        $member = $this->body($this->request('GET', '/api/auth/me', $memberSession, $this->company), 200);
        $bySupplier = array_column($member['suppliers'], null, 'id');
        self::assertSame($readonlyUntil, $bySupplier[$this->company]['myeet_readonly_until']);
        self::assertNull($bySupplier[$this->other]['myeet_readonly_until']);
        self::assertFalse($member['myeet_renewal_available']);

        $this->body($this->request('GET', '/api/v1/suppliers', $ownerSession, $this->company), 200);
        $write = $this->body($this->request('POST', '/api/clients', $ownerSession, $this->company, body: []), 402);
        self::assertSame('myeet_license_readonly', $write['error']['code']);
        self::assertSame($readonlyUntil, $write['error']['readonly_until']);

        $renewal = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . '/api/auth/myeet/renew')
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->owner]);
        self::assertSame(['order_id' => $this->order, 'user_id' => $this->owner, 'supplier_id' => $this->company, 'sandbox' => false],
            $this->app()->getContainer()->get(MyeetRenewal::class)->order($renewal));
        $denied = $this->body($this->request('POST', '/api/auth/myeet/renew', $memberSession, $this->company, body: []), 404);
        self::assertSame('myeet_renewal_unavailable', $denied['error']['code']);
    }

    public function testPayrollIsDisabledEvenWithLegacyCompanyFlagAndSuperadmin(): void
    {
        $this->pdo->prepare('UPDATE supplier SET payroll_enabled = 1 WHERE id = ?')->execute([$this->company]);
        $session = $this->session($this->support);
        $status = $this->body($this->request('GET', '/api/auth/setup-status'), 200);
        self::assertFalse($status['payroll_module_available']);
        $me = $this->body($this->request('GET', '/api/auth/me', $session, $this->company), 200);
        self::assertFalse($me['payroll_module_available']);
        $current = array_column($me['suppliers'], null, 'id');
        self::assertFalse($current[$this->company]['payroll_enabled']);
        $settings = $this->body($this->request('GET', '/api/settings/supplier', $session, $this->company), 200);
        self::assertFalse($settings['payroll_enabled']);

        foreach ([
            ['GET', '/api/payroll/capabilities'],
            ['GET', '/api/v1/%70ayroll/people'],
            ['GET', '/api/accounting/payroll/employees'],
            ['GET', '/api/accounting/reports/payroll-sheet'],
            ['GET', '/api/accounting/payroll-posting-imports/code-map'],
            ['GET', '/api/public/payroll-document/' . str_repeat('a', 64)],
            ['POST', '/api/admin/diagnostics/payroll-archive/measure'],
            ['POST', '/api/license/payroll/quote'],
        ] as [$method, $path]) {
            $this->body($this->request($method, $path, $session, $this->company, body: $method === 'POST' ? [] : null), 404);
        }
        $rejected = $this->body($this->request('PUT', '/api/settings/supplier', $session, $this->company,
            body: ['payroll_enabled' => true]), 403);
        self::assertSame('payroll_module_unavailable', $rejected['error']['code']);
        $this->body($this->request('GET', '/api/eet/settings', $session, $this->company), 200);
        self::assertSame(1, (int) $this->pdo->query('SELECT payroll_enabled FROM supplier WHERE id = ' . $this->company)->fetchColumn());
    }

    public function testPohodaMigrationCannotEnableStockOnMyeet(): void
    {
        $session = $this->session($this->support);
        $rejected = $this->body($this->request('POST', '/api/admin/imports/pohoda/uploads/' . str_repeat('a', 16) . '/start',
            $session, $this->company, body: ['mode' => 'dry_run', 'years' => [2026], 'kind' => 'accounting',
                'stock' => ['warehouses' => ['HL' => 'goods']]]), 403);
        self::assertSame('stock_module_unavailable', $rejected['error']['code']);
    }

    public function testMobileTokenCanConfigureEetWithoutFullWriteAndCannotUploadCertificates(): void
    {
        $tokens = $this->app()->getContainer()->get(ApiTokenService::class);
        $write = $tokens->generateInTransaction($this->pdo, $this->owner, $this->company, 'Synthetic mobile', 'read_write', seatGate: false)['plaintext'];
        $read = $tokens->generateInTransaction($this->pdo, $this->owner, $this->company, 'Synthetic read', 'read', seatGate: false)['plaintext'];
        $otherSession = $this->session($this->support);
        $this->pdo->commit();
        $this->committedFixtures = true;
        $settings = $this->body($this->request('GET', '/api/eet/settings', supplier: $this->other, token: $read), 200);
        $change = ['row_version' => $settings['settings']['row_version'], 'eic' => 'CZ12345678', 'environment' => 'playground',
            'regime' => 'standard', 'active_from' => '2026-12-01'];
        $denied = $this->body($this->request('PUT', '/api/eet/settings', token: $read, body: $change), 403);
        self::assertSame('insufficient_scope', $denied['error']['code']);
        $unversioned = $change;
        unset($unversioned['row_version']);
        $missing = $this->body($this->request('PUT', '/api/eet/settings', token: $write, body: $unversioned), 422);
        self::assertSame('eet_validation', $missing['error']['code']);
        self::assertSame('row_version', $missing['error']['field']);
        $saved =$this->body($this->request('PUT', '/api/eet/settings', supplier: $this->other, token: $write, body: $change), 200);
        self::assertSame($change['eic'], $saved['settings']['eic']);
        $this->body($this->request('PUT', '/api/eet/settings', token: $write, body: $change), 409);

        $unit = $this->body($this->request('POST', '/api/eet/units', token: $write, body: [
            'unit_number' => 999, 'name' => 'Testovací jednotka', 'kind' => 'premises', 'valid_from' => $change['active_from'],
        ]), 201);
        $device = $this->body($this->request('POST', '/api/eet/devices', token: $write, body: [
            'unit_id' => $unit['id'], 'code' => 'SYNTHETIC', 'name' => 'Testovací pokladna',
        ]), 201);
        $saved = $this->body($this->request('PUT', '/api/eet/settings', token: $write, body: [
            'row_version' => $saved['settings']['row_version'], 'default_device_id' => $device['id'],
        ]), 200);
        self::assertSame($device['id'], $saved['settings']['default_device_id']);
        $this->body($this->request('GET', '/api/eet/certificates', token: $read), 200);
        $denied = $this->body($this->request('POST', '/api/eet/certificates', token: $write, body: []), 403);
        self::assertSame('token_endpoint_forbidden', $denied['error']['code']);

        $otherUnits = $this->body($this->request('GET', '/api/eet/units', $otherSession, $this->other), 200);
        self::assertNotContains($unit['id'], array_column($otherUnits['items'], 'id'));
    }

    private function app(): App
    {
        $app = Bootstrap::buildApp();
        $container = $app->getContainer();
        $current = $container->get(Config::class);
        $container->set(Config::class, new Config(array_replace_recursive($current->all(), [
            'app' => ['url' => self::ORIGIN],
            'myeet' => ['sale_managed' => true, 'sandbox' => false, 'license_sync_token' => $this->syncToken,
                'checkout_origin' => 'https://myeet.cz', 'checkout_token' => $this->syncToken],
        ]), $current->dataDir()));
        return $app;
    }

    private function user(string $role, array $memberships): int
    {
        $this->pdo->prepare("INSERT INTO users (email, password_hash, name, role_id, is_active)
            SELECT ?, 'disabled', 'MyEET synthetic test', id, 1 FROM roles WHERE system_key = ?")
            ->execute([bin2hex(random_bytes(12)) . '@example.test', $role]);
        $id = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)');
        foreach ($memberships as $supplier) {
            $insert->execute([$id, $supplier]);
        }
        return $id;
    }

    private function session(int $id): array
    {
        $container = $this->app()->getContainer();
        return $container->get(SessionManager::class)->createInTransaction(
            $this->pdo, $container->get(SecurityClock::class)->capture($this->pdo),
            $id, '127.0.0.1', 'MyEET synthetic test', SessionAuthContext::legacy(),
        );
    }

    private function request(string $method, string $path, array $session = [], ?int $supplier = null,
        ?string $token = null, ?array $body = null, bool $csrf = true): ResponseInterface
    {
        $app = $this->app();
        $request = (new ServerRequestFactory())->createServerRequest($method, self::ORIGIN . $path, ['REMOTE_ADDR' => '127.0.0.1']);
        if ($session !== []) {
            $cookie = $app->getContainer()->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
            $request = $request->withCookieParams([$cookie => $session['token']])->withHeader('Origin', self::ORIGIN);
            if ($csrf) $request = $request->withHeader('X-CSRF-Token', $session['csrf_token']);
        }
        if ($supplier !== null) $request = $request->withHeader('X-Supplier-Id', (string) $supplier);
        if ($token !== null) $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        if ($body !== null) $request = $request->withHeader('Content-Type', 'application/json')->withBody(
            (new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)),
        );
        if ($path === '/api/public/myeet/license') $request = $request->withHeader('X-Myeet-License-Token', $this->syncToken);
        return $app->handle($request);
    }

    private function body(ResponseInterface $response, int $status): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
