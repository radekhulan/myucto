<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\MfaStepUpService;
use MyInvoice\Service\Auth\MobileOidcAuthorizationStore;
use MyInvoice\Tests\Support\OpensslConfigTrait;
use MyInvoice\Service\Auth\SessionAuthContext;
use MyInvoice\Service\Auth\SessionManager;
use MyInvoice\Service\Auth\TotpService;
use MyInvoice\Service\OAuth\Pkce;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

#[Group('integration')]
final class MobileOidcAuthorizationTest extends TestCase
{
    use OpensslConfigTrait;

    private const ORIGIN = 'https://eet.myucto.online';
    private const AUTHORIZE = '/api/auth/mobile/authorize';
    private const TOKEN = '/api/public/mobile-auth/token';
    private array $environment = [];
    private App $app;
    private \PDO $pdo;
    private int $user;
    private int $identity;
    private array $session;
    private array $suppliers = [];
    private string $verifier;
    private array $params;

    private function env(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->environment)) {
            $this->environment[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
    }

    protected function setUp(): void
    {
        $this->env('MYINVOICE_APP_URL', self::ORIGIN);
        $this->env('MYINVOICE_REDIS_ENABLED', '0');
        $this->env('MYINVOICE_AUTH_MOBILE_OIDC_ENABLED', '1');
        $this->env('MYINVOICE_AUTH_REQUIRE_MFA', '0');
        $this->env('MYINVOICE_AUTH_MFA_METHODS', 'passkey');
        $this->env('MYINVOICE_OIDC_ENABLED', '1');
        $this->env('MYINVOICE_OIDC_GOOGLE_ENABLED', '1');
        $this->env('MYINVOICE_OIDC_GOOGLE_CLIENT_ID', '123-synthetic.apps.googleusercontent.com');
        $this->env('MYINVOICE_OIDC_GOOGLE_CLIENT_SECRET', bin2hex(random_bytes(20)));
        $this->env('MYINVOICE_OIDC_APPLE_ENABLED', '1');
        $this->env('MYINVOICE_OIDC_APPLE_TEAM_ID', 'SYNTHETIC1');
        $this->env('MYINVOICE_OIDC_APPLE_KEY_ID', 'SYNTHETIC2');
        $this->env('MYINVOICE_OIDC_APPLE_SERVICES_ID', 'test.example.mobile');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + self::opensslConfigArgs());
        openssl_pkey_export($key, $pem, null, self::opensslConfigArgs());
        $this->env('MYINVOICE_OIDC_APPLE_PRIVATE_KEY', $pem);
        $this->app = Bootstrap::buildApp();
        $c = $this->app->getContainer();
        $this->pdo = $c->get(Connection::class)->pdo();
        $identifier = bin2hex(random_bytes(10));
        $this->pdo->prepare(
            "INSERT INTO users (email, password_hash, name, role_id, is_active)
             SELECT ?, '', 'Mobilní test', id, 1 FROM roles WHERE system_key = 'admin'"
        )->execute([$identifier . '@example.test']);
        $this->user = (int) $this->pdo->lastInsertId();
        $supplier = $this->pdo->prepare("INSERT INTO supplier
            (company_name, street, city, zip, email, country_id, default_currency_id, default_vat_rate_id)
            VALUES (?, 'Testovací', 'Praha', '11000', 'firma@example.test', 1, 0, 0)");
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (['Mobilní test A', 'Mobilní test B'] as $name) {
                $supplier->execute([$name]);
                $this->suppliers[] = (int) $this->pdo->lastInsertId();
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        $membership = $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)');
        foreach ($this->suppliers as $supplier) {
            $membership->execute([$this->user, $supplier]);
        }
        $this->pdo->prepare("INSERT INTO user_external_identities (user_id, provider, issuer, subject, linked_by)
            VALUES (?, 'google', 'https://accounts.google.com', ?, 'self')")->execute([$this->user, $identifier]);
        $this->identity = (int) $this->pdo->lastInsertId();
        $this->session = $c->get(SessionManager::class)->create($this->user, '127.0.0.1', 'synthetic-mobile',
            SessionAuthContext::basic('oidc:google')->withExternalIdentity('google', $this->identity));
        $this->verifier = Pkce::verifier();
        $this->params = [
            'provider' => 'google', 'state' => bin2hex(random_bytes(32)), 'code_challenge' => Pkce::challenge($this->verifier),
            'redirect_uri' => 'myucto://oauth/callback', 'supplier_id' => (string) $this->suppliers[1],
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if (isset($this->user)) {
            foreach (['mobile_oidc_authorizations', 'mobile_oidc_codes', 'api_request_log', 'api_tokens'] as $table) {
                $this->pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$this->user]);
            }
            $this->pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$this->user]);
            foreach ($this->suppliers as $supplier) {
                $this->pdo->prepare('DELETE FROM supplier WHERE id = ?')->execute([$supplier]);
            }
        }
    }

    public function testTotpVerificationReturnsToSelectedCompanyAndOriginalPkce(): void
    {
        $secret = $this->enableTotp();
        $id = $this->beginVerification();
        $this->assertNoGrants();
        $store = $this->app->getContainer()->get(MobileOidcAuthorizationStore::class);
        self::assertNull($store->take($id, bin2hex(random_bytes(32)), $this->user, $this->identity));
        $approved = $this->request('POST', self::AUTHORIZE, [
            'authorization' => $id, 'totp_code' => (new TotpService())->currentCode($secret),
            'supplier_id' => (string) $this->suppliers[0], 'state' => bin2hex(random_bytes(32)),
            'code_challenge' => Pkce::challenge(Pkce::verifier()), 'redirect_uri' => 'myucto-dev://oauth/callback',
        ]);
        $code = $this->callbackCode($approved);
        self::assertSame(400, $this->exchange($code, Pkce::verifier())->getStatusCode());
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $token = $this->app->getContainer()->get(ApiTokenService::class)->validate($this->json($res)['token']);
        self::assertSame((int) $this->suppliers[1], $token['supplier_id']);
        self::assertSame('oidc:google', $token['issued_auth_method']);
        self::assertSame($this->identity, (int) $token['issued_external_identity_id']);
        $source = $this->app->getContainer()->get(Connection::class)->pdo()->prepare('SELECT created_in_profile FROM api_tokens WHERE id = ?');
        $source->execute([$token['id']]);
        self::assertSame(0, (int) $source->fetchColumn());
        self::assertSame(400, $this->exchange($code, $this->verifier)->getStatusCode());
        self::assertSame(403, $this->request('POST', self::AUTHORIZE, ['authorization' => $id])->getStatusCode());
    }

    public function testPasskeyProofOnlyConfirmsItsOwnAuthorization(): void
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + self::opensslConfigArgs());
        $point = openssl_pkey_get_details($private)['ec'];
        $public = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($point['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        $credential = random_bytes(32);
        $this->pdo->prepare('UPDATE users SET webauthn_user_handle = ? WHERE id = ?')->execute([random_bytes(32), $this->user]);
        $this->pdo->prepare("INSERT INTO webauthn_credentials
            (user_id, credential_id, credential_id_hash, public_key, aaguid, sign_count, transports_json, label, created_at)
            VALUES (?, ?, ?, ?, ?, 0, '[]', 'synthetic', UTC_TIMESTAMP(6))")
            ->execute([$this->user, $credential, hash('sha256', $credential, true), $public, str_repeat("\0", 16)]);
        $first = $this->beginVerification();
        $this->params['supplier_id'] = (string) $this->suppliers[0];
        $second = $this->beginVerification();
        $operation = MfaStepUpService::mobileAuthorizationOperation($first);
        $issue = fn (int $counter): string => $this->passkeyProof($operation, $credential, $private, $counter);
        self::assertSame(403, $this->request('POST', self::AUTHORIZE, ['authorization' => $second, 'step_up_token' => $issue(1)])->getStatusCode());
        $this->assertNoGrants();
        $code = $this->callbackCode($this->request('POST', self::AUTHORIZE, ['authorization' => $first, 'step_up_token' => $issue(2)]));
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $token = $this->app->getContainer()->get(ApiTokenService::class)->validate($this->json($res)['token']);
        self::assertSame((int) $this->suppliers[1], $token['supplier_id']);
    }

    private function passkeyProof(string $operation, string $credential, \OpenSSLAsymmetricKey $private, int $counter): string
    {
        $options = $this->request('POST', '/api/auth/webauthn/step-up/options', ['operation' => $operation]);
        self::assertSame(200, $options->getStatusCode(), (string) $options->getBody());
        $flow = $this->json($options);
        $client = json_encode(['type' => 'webauthn.get', 'challenge' => $flow['public_key']['challenge'], 'origin' => self::ORIGIN], JSON_THROW_ON_ERROR);
        $authenticator = hash('sha256', $flow['public_key']['rpId'], true) . chr(5) . pack('N', $counter);
        self::assertTrue(openssl_sign($authenticator . hash('sha256', $client, true), $signature, $private, OPENSSL_ALGO_SHA256));
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $verified = $this->request('POST', '/api/auth/webauthn/step-up/verify', [
            'operation' => $operation, 'flow_token' => $flow['flow_token'],
            'credential' => ['type' => 'public-key', 'id' => $encode($credential), 'rawId' => $encode($credential),
                'clientExtensionResults' => [], 'response' => ['clientDataJSON' => $encode($client),
                    'authenticatorData' => $encode($authenticator), 'signature' => $encode($signature), 'userHandle' => null]],
        ]);
        self::assertSame(200, $verified->getStatusCode(), (string) $verified->getBody());
        return $this->json($verified)['step_up_token'];
    }

    public static function incomplete(): array
    {
        return [['chybí', 303], ['chybný', 401], ['zrušený', 303], ['vypršel', 403]];
    }

    #[DataProvider('incomplete')]
    public function testIncompleteVerificationCannotIssueCodeOrToken(string $case, int $status): void
    {
        $secret = $this->enableTotp();
        $id = $this->beginVerification();
        $body = ['authorization' => $id];
        if ($case === 'chybný') $body['totp_code'] = 'invalid';
        if ($case === 'zrušený') $body['decision'] = 'deny';
        if ($case === 'vypršel') {
            $this->pdo->prepare('UPDATE mobile_oidc_authorizations SET expires_at = UTC_TIMESTAMP(6) WHERE id_hash = ?')->execute([hash('sha256', $id)]);
            $body['totp_code'] = (new TotpService())->currentCode($secret);
        }
        $res = $this->request('POST', self::AUTHORIZE, $body);
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($status === 303
            ? 'myucto://oauth/callback?state=' . $this->params['state'] . '&error=step_up_required'
            : '', $res->getHeaderLine('Location'));
        self::assertSame(403, $this->request('POST', self::AUTHORIZE, [
            'authorization' => $id, 'totp_code' => (new TotpService())->currentCode($secret),
        ])->getStatusCode());
        $this->assertNoGrants();
    }

    public function testAppleIssuesTokenAfterBrowserLoginAndCompanySelection(): void
    {
        $this->pdo->prepare("UPDATE user_external_identities SET provider = 'apple', issuer = 'https://appleid.apple.com' WHERE id = ?")
            ->execute([$this->identity]);
        $this->session = $this->app->getContainer()->get(SessionManager::class)->create(
            $this->user, '127.0.0.1', 'synthetic-mobile',
            SessionAuthContext::basic('oidc:apple')->withExternalIdentity('apple', $this->identity),
        );
        $this->params['provider'] = 'apple';
        $code = $this->callbackCode($this->request('POST', self::AUTHORIZE, $this->params));
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $token = $this->app->getContainer()->get(ApiTokenService::class)->validate($this->json($res)['token']);
        self::assertSame('oidc:apple', $token['issued_auth_method']);
        self::assertSame((int) $this->suppliers[1], $token['supplier_id']);
    }

    public function testNoFactorAndFactorEnrollmentBeforeExchange(): void
    {
        $code = $this->callbackCode($this->request('POST', self::AUTHORIZE, $this->params));
        self::assertSame(201, $this->exchange($code, $this->verifier)->getStatusCode());
        $this->verifier = Pkce::verifier();
        $this->params['code_challenge'] = Pkce::challenge($this->verifier);
        $code = $this->callbackCode($this->request('POST', self::AUTHORIZE, $this->params));
        $this->enableTotp();
        self::assertSame(400, $this->exchange($code, $this->verifier)->getStatusCode());
    }

    public function testHostAndFlagGateBothProviders(): void
    {
        $path = '/api/public/mobile-auth/providers';
        self::assertSame(['google', 'apple'], $this->json($this->request('GET', $path))['providers']);
        $other = 'https://other.example.test';
        self::assertSame([], $this->json($this->request('GET', $path, origin: $other))['providers']);
        $this->env('MYINVOICE_APP_URL', $other);
        $this->app = Bootstrap::buildApp();
        self::assertSame([], $this->json($this->request('GET', $path))['providers']);
        $this->env('MYINVOICE_APP_URL', self::ORIGIN);
        $this->env('MYINVOICE_AUTH_MOBILE_OIDC_ENABLED', '0');
        $this->app = Bootstrap::buildApp();
        self::assertSame([], $this->json($this->request('GET', $path))['providers']);
        self::assertSame(404, $this->exchange(bin2hex(random_bytes(32)), $this->verifier)->getStatusCode());
        self::assertSame(400, $this->request('POST', self::AUTHORIZE, $this->params)->getStatusCode());
        $this->assertNoGrants();
        $tokens = $this->app->getContainer()->get(ApiTokenService::class);
        $ordinary = $tokens->generate($this->user, (int) $this->suppliers[0], 'synthetic', 'read');
        $me = (new ServerRequestFactory())->createServerRequest('GET', self::ORIGIN . '/api/v1/auth/api-me', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Authorization', 'Bearer ' . $ordinary['plaintext']);
        $res = $this->app->handle($me);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($this->user, (int) $this->json($res)['user']['id']);
    }

    public function testBrowserNavigationAndJsonApprovalUseTheSameSessionAndCsrf(): void
    {
        $secret = $this->enableTotp();
        $cookieName = $this->app->getContainer()->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
        $factory = new ServerRequestFactory();
        $browser = $factory->createServerRequest('GET', self::ORIGIN . self::AUTHORIZE, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withCookieParams([$cookieName => $this->session['token']])->withQueryParams($this->params);
        $landing = $this->app->handle($browser->withHeader('Accept', 'text/html'));
        self::assertSame(303, $landing->getStatusCode());
        self::assertStringStartsWith('/oauth/continue?target=', $landing->getHeaderLine('Location'));
        self::assertSame('no-referrer', $landing->getHeaderLine('Referrer-Policy'));
        $companies = $this->app->handle($browser->withHeader('Accept', 'application/json'));
        self::assertSame($this->suppliers, array_column($this->json($companies)['companies'], 'id'));

        $select = $factory->createServerRequest('POST', self::ORIGIN . self::AUTHORIZE, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withCookieParams([$cookieName => $this->session['token']])->withHeader('Origin', self::ORIGIN)
            ->withHeader('Accept', 'application/json')->withHeader('Content-Type', 'application/json');
        $pass = fn (array $body) => $select->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        self::assertSame(403, $this->app->handle($pass($this->params))->getStatusCode());
        $select = $select->withHeader('X-CSRF-Token', $this->session['csrf_token']);
        $pass = fn (array $body) => $select->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        $verification = $this->json($this->app->handle($pass($this->params)));
        self::assertSame(['totp'], $verification['methods']);
        $proof = ['authorization' => $verification['authorization'], 'totp_code' => (new TotpService())->currentCode($secret)];
        $completed = $this->app->handle($pass($proof));
        self::assertSame(200, $completed->getStatusCode(), (string) $completed->getBody());
        parse_str(parse_url($this->json($completed)['redirect_url'], PHP_URL_QUERY), $returned);
        self::assertSame($this->params['state'], $returned['state']);
        self::assertSame(201, $this->exchange($returned['code'], $this->verifier)->getStatusCode());
        self::assertSame(403, $this->app->handle($pass($proof))->getStatusCode());
    }

    private function enableTotp(): string
    {
        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        return $secret;
    }

    private function beginVerification(): string
    {
        $res = $this->request('POST', self::AUTHORIZE, $this->params);
        $html = (string) $res->getBody();
        self::assertSame(200, $res->getStatusCode(), $html);
        self::assertSame('', $res->getHeaderLine('Location'));
        self::assertSame(1, preg_match('/name="authorization" value="([a-f0-9]{64})"/', $html, $matches), $html);
        return $matches[1];
    }

    private function callbackCode(ResponseInterface $res): string
    {
        self::assertSame(303, $res->getStatusCode(), (string) $res->getBody());
        $target = $res->getHeaderLine('Location');
        self::assertStringStartsWith($this->params['redirect_uri'] . '?', $target);
        parse_str(parse_url($target, PHP_URL_QUERY), $query);
        self::assertSame($this->params['state'], $query['state']);
        return $query['code'];
    }

    private function assertNoGrants(): void
    {
        foreach (['mobile_oidc_codes', 'api_tokens'] as $table) {
            $q = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = ?");
            $q->execute([$this->user]);
            self::assertSame(0, (int) $q->fetchColumn());
        }
    }

    private function exchange(string $code, string $verifier): ResponseInterface
    {
        return $this->request('POST', self::TOKEN, ['code' => $code, 'code_verifier' => $verifier, 'device_name' => 'synthetic']);
    }

    private function json(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function request(string $method, string $path, array $body = [], string $origin = self::ORIGIN): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $origin . $path, ['REMOTE_ADDR' => '127.0.0.1']);
        $request = $request->withHeader('User-Agent', 'synthetic-mobile')->withHeader('Origin', $origin);
        if ($path === self::AUTHORIZE || str_starts_with($path, '/api/auth/webauthn/')) {
            $cookie = $this->app->getContainer()->get(Config::class)->get('session.cookie_name', '__Host-myinvoice_session');
            $request = $request->withCookieParams([$cookie => $this->session['token']]);
            if ($path !== self::AUTHORIZE) {
                return $this->app->handle($request->withParsedBody($body)->withHeader('Content-Type', 'application/json')
                    ->withHeader('X-CSRF-Token', $this->session['csrf_token'])
                    ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR))));
            }
            $body['csrf_token'] = $this->session['csrf_token'];
        }
        $request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody((new StreamFactory())->createStream(http_build_query($body)));
        return $this->app->handle($request);
    }
}
