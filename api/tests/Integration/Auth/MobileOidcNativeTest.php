<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Action\Auth\MobileOidcNativeAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Cache\RedisFactory;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\PermissionResolver;
use MyInvoice\Service\Tenant\MyeetCompanyAccess;
use MyInvoice\Service\Tenant\SupplierAccessResolver;
use Symfony\Component\Clock\NativeClock;
use MyInvoice\Middleware\RateLimitMiddleware;
use MyInvoice\Repository\RoleRepository;
use MyInvoice\Service\Auth\ApiTokenService;
use MyInvoice\Service\Auth\ApiTokenStepUpPolicy;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MfaPolicyService;
use MyInvoice\Service\Auth\MobileOidcAccess;
use MyInvoice\Service\Auth\Oidc\IdTokenVerifier;
use MyInvoice\Service\Auth\Oidc\JwksCache;
use MyInvoice\Service\Auth\Oidc\OidcLoginService;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\Auth\PasswordHasher;
use MyInvoice\Service\Auth\TotpService;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Tests\Support\FakeOidcIdp;
use MyInvoice\Tests\Support\IsolatedSupplierTrait;
use MyInvoice\Tests\Support\OpensslConfigTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Nativní přihlášení mobilní aplikace: nonce, ověření id_tokenu Googlu a Applu
 * a vydání tokenu po výběru firmy a dodatečném ověření.
 */
#[Group('integration')]
final class MobileOidcNativeTest extends TestCase
{
    use IsolatedSupplierTrait;
    use OpensslConfigTrait;

    private const ORIGIN = 'https://eet.myucto.online';
    private const ANDROID = '111-android.apps.googleusercontent.com';
    private const WEB = FakeOidcIdp::GOOGLE_CLIENT;
    private const BUNDLE = 'cz.example.app';
    private const PERMISSIONS = ['profile.tokens' => 2, 'invoices.create' => 2];

    private \DI\Container $container;
    private \PDO $pdo;
    private FakeOidcIdp $idp;
    private string $cacheDir;
    private string $applePem;
    private int $role = 0;
    private int $user = 0;
    private string $email;
    private string $googleSub;
    private string $appleSub;
    private int $googleIdentity;
    /** @var list<int> */
    private array $suppliers = [];
    /** @var array<string,mixed> */
    private array $overrides = [];
    /** @var list<string> */
    private array $retrySubs = [];

    protected function setUp(): void
    {
        if (!is_file(Bootstrap::rootDir() . '/cfg.php')) {
            self::markTestSkipped('Test vyžaduje cfg.php a izolovanou testovací databázi.');
        }
        $container = Bootstrap::buildContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $this->container = $container;
        $this->pdo = $container->get(Connection::class)->pdo();
        self::assertStringEndsWith('_test', (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->idp = new FakeOidcIdp();
        $this->cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oidc-native-' . bin2hex(random_bytes(4));
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + self::opensslConfigArgs());
        openssl_pkey_export($key, $pem, null, self::opensslConfigArgs());
        $this->applePem = $pem;

        $source = (int) $this->pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn();
        $this->suppliers = [$this->createIsolatedSupplier($this->pdo, $source), $this->createIsolatedSupplier($this->pdo, $source)];
        $unique = bin2hex(random_bytes(6));
        $this->email = 'native-' . $unique . '@example.test';
        $this->role = $container->get(RoleRepository::class)->create('Native ' . $unique, 'staff', self::PERMISSIONS)['id'];
        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$this->email, 'disabled', 'Native', $this->role]);
        $this->user = (int) $this->pdo->lastInsertId();
        foreach ($this->suppliers as $supplier) {
            $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$this->user, $supplier]);
        }
        $this->googleSub = (string) random_int(100000000, 999999999) . random_int(100000000, 999999999);
        $this->appleSub = '000123.' . $unique . '.0001';
        $link = $this->pdo->prepare('INSERT INTO user_external_identities (user_id, provider, issuer, subject, linked_by) VALUES (?, ?, ?, ?, \'self\')');
        $link->execute([$this->user, 'google', 'https://accounts.google.com', $this->googleSub]);
        $this->googleIdentity = (int) $this->pdo->lastInsertId();
        $link->execute([$this->user, 'apple', 'https://appleid.apple.com', $this->appleSub]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
        if (!isset($this->pdo) || $this->user === 0) {
            return;
        }
        foreach (['mobile_oidc_native_authorizations', 'api_request_log', 'api_tokens', 'myeet_checkouts'] as $table) {
            $this->pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$this->user]);
        }
        $this->pdo->prepare('DELETE FROM mobile_oidc_unlinked_identities WHERE subject IN (' . implode(',', array_fill(0, count($this->retrySubs) + 1, '?')) . ')')
            ->execute(['42', ...$this->retrySubs]);
        $this->pdo->exec("DELETE FROM rate_limit_counters WHERE bucket_key LIKE 'rl:mobile-retry:%'");
        $this->pdo->prepare('DELETE FROM rate_limit_counters WHERE bucket_key IN (?, ?, ?)')->execute([
            'rl:password-token:fail:email:' . sha1(mb_strtolower($this->email)), 'rl:password-token:fail:all', 'rl:pat:user:' . $this->user,
        ]);
        $this->pdo->prepare('DELETE FROM users WHERE id = ? OR email LIKE ?')->execute([$this->user, 'autolink-%@example.test']);
        $this->pdo->prepare('DELETE FROM roles WHERE id = ?')->execute([$this->role]);
        $this->pdo->prepare('DELETE FROM supplier WHERE id IN (?, ?)')->execute($this->suppliers);
    }

    public function testGoogleTokenForAppClientIssuesTokenForChosenCompanyOnce(): void
    {
        $nonce = $this->nonce('google');
        self::assertSame(1, preg_match('/^[A-Za-z0-9_-]{43}$/D', $nonce));
        $stored = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_nonces WHERE nonce_hash = ?');
        $stored->execute([$nonce]);
        self::assertSame(0, (int) $stored->fetchColumn(), 'V databázi je jen hash nonce.');

        $started = $this->native('google', $this->googleToken($nonce), $nonce);
        self::assertSame(200, $started->getStatusCode(), (string) $started->getBody());
        $body = $this->json($started);
        self::assertSame($this->email, $body['email']);
        self::assertSame($this->suppliers, array_column($body['companies'], 'id'));
        self::assertSame([], $body['methods']);
        self::assertSame(300, $body['expires_in']);
        $hash = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_native_authorizations WHERE id_hash = ?');
        $hash->execute([hash('sha256', $body['authorization'])]);
        self::assertSame(1, (int) $hash->fetchColumn());

        $issued = $this->token(['authorization' => $body['authorization'], 'supplier_id' => $this->suppliers[1]]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
        $token = $this->tokens()->validate($this->json($issued)['token']);
        self::assertSame($this->suppliers[1], (int) $token['supplier_id']);
        self::assertSame('oidc:google', $token['issued_auth_method']);
        self::assertSame($this->googleIdentity, (int) $token['issued_external_identity_id']);
        self::assertSame('read_write', $token['scope']);

        $again = $this->token(['authorization' => $body['authorization'], 'supplier_id' => $this->suppliers[1]]);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('mobile_authorization_used', $this->code($again));
        $reused = $this->native('google', $this->googleToken($nonce), $nonce);
        self::assertSame(400, $reused->getStatusCode());
        self::assertSame('nonce_invalid', $this->code($reused));
    }

    public function testGoogleTokenIssuedDirectlyToAndroidClientIsAccepted(): void
    {
        $nonce = $this->nonce('google');
        $res = $this->native('google', $this->googleToken($nonce, ['aud' => self::ANDROID, 'azp' => self::ANDROID]), $nonce);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testAppleTokenCarriesHashOfNonceAndBundleAudience(): void
    {
        $nonce = $this->nonce('apple');
        $res = $this->native('apple', $this->appleToken(hash('sha256', $nonce)), $nonce, ['app_id' => self::BUNDLE, 'full_name' => 'Jan Tester']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $name = $this->pdo->prepare("SELECT display_name FROM user_external_identities WHERE user_id = ? AND provider = 'apple'");
        $name->execute([$this->user]);
        self::assertSame('Jan Tester', $name->fetchColumn());
        $issued = $this->token(['authorization' => $this->json($res)['authorization'], 'supplier_id' => (string) $this->suppliers[0]]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
        $token = $this->tokens()->validate($this->json($issued)['token']);
        self::assertSame('oidc:apple', $token['issued_auth_method']);

        $plain = $this->nonce('apple');
        $unhashed = $this->native('apple', $this->appleToken($plain), $plain);
        self::assertSame('nonce_invalid', $this->code($unhashed), 'Apple dostává od aplikace jen hash nonce.');
        $other = $this->nonce('apple');
        $foreignApp = $this->native('apple', $this->appleToken(hash('sha256', $other)), $other, ['app_id' => 'cz.other.app']);
        self::assertSame(400, $foreignApp->getStatusCode());
        self::assertSame('id_token_invalid', $this->code($foreignApp));
    }

    /** @return iterable<string,array{0:string,1:array<string,mixed>}> */
    public static function invalidTokens(): iterable
    {
        yield 'cizí aplikace' => ['claims', ['aud' => '999-other.apps.googleusercontent.com']];
        yield 'cizí azp' => ['claims', ['azp' => '999-other.apps.googleusercontent.com']];
        yield 'webový klient jako azp' => ['claims', ['azp' => self::WEB]];
        yield 'bez azp' => ['claims', ['azp' => null]];
        yield 'webový klient Applu' => ['claims', ['aud' => 'cz.example.ucto.web']];
        yield 'prošlý' => ['claims', ['exp' => time() - 600, 'iat' => time() - 700]];
        yield 'cizí vydavatel' => ['claims', ['iss' => 'https://evil.example']];
        yield 'špatný podpis' => ['signature', []];
    }

    /** @param array<string,mixed> $override */
    #[DataProvider('invalidTokens')]
    public function testInvalidGoogleTokenIsRejectedAndBurnsNonce(string $kind, array $override): void
    {
        $nonce = $this->nonce('google');
        $token = $this->googleToken($nonce, $override);
        if ($kind === 'signature') {
            [$head, $payload] = explode('.', $token);
            $token = $head . '.' . $payload . '.' . rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '=');
        }
        $res = $this->native('google', $token, $nonce);
        self::assertSame(400, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('id_token_invalid', $this->code($res));
        self::assertSame('nonce_invalid', $this->code($this->native('google', $this->googleToken($nonce), $nonce)));
        $this->assertNoAuthorization();
    }

    public function testNonceMustExistMatchProviderAndBeFresh(): void
    {
        $missing = $this->native('google', $this->googleToken(''), '');
        self::assertSame('nonce_invalid', $this->code($missing));

        $apple = $this->nonce('apple');
        self::assertSame('nonce_invalid', $this->code($this->native('google', $this->googleToken($apple), $apple)));

        $expired = $this->nonce('google');
        $this->pdo->prepare('UPDATE mobile_oidc_nonces SET expires_at = UTC_TIMESTAMP(6) WHERE nonce_hash = ?')
            ->execute([hash('sha256', $expired)]);
        self::assertSame('nonce_invalid', $this->code($this->native('google', $this->googleToken($expired), $expired)));

        $issued = $this->nonce('google');
        $mismatch = $this->native('google', $this->googleToken('jiny-nonce'), $issued);
        self::assertSame(400, $mismatch->getStatusCode());
        self::assertSame('nonce_invalid', $this->code($mismatch));
        $this->assertNoAuthorization();
    }

    public function testUnknownIdentityIsAccountNotFoundUnlessVerifiedEmailAutolinks(): void
    {
        $nonce = $this->nonce('google');
        $unknown = $this->native('google', $this->googleToken($nonce, ['sub' => '42', 'email' => 'nobody@example.test']), $nonce);
        self::assertSame(404, $unknown->getStatusCode());
        self::assertSame('account_not_found', $this->code($unknown));

        $email = 'autolink-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role_id, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$email, 'disabled', 'Autolink', $this->role]);
        $other = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$other, $this->suppliers[0]]);
        $this->overrides = ['auth' => ['oidc' => ['autolink_verified_email' => true]]];
        $nonce = $this->nonce('google');
        $linked = $this->native('google', $this->googleToken($nonce, ['sub' => '4242', 'email' => $email]), $nonce);
        self::assertSame(200, $linked->getStatusCode(), (string) $linked->getBody());
        self::assertSame([$this->suppliers[0]], array_column($this->json($linked)['companies'], 'id'));
        $identity = $this->pdo->prepare("SELECT user_id FROM user_external_identities WHERE provider = 'google' AND subject = '4242'");
        $identity->execute();
        self::assertSame($other, (int) $identity->fetchColumn());
        $this->pdo->prepare('DELETE FROM mobile_oidc_native_authorizations WHERE user_id = ?')->execute([$other]);
    }

    public function testRequiredProviderBlocksNativeSignIn(): void
    {
        $nonce = $this->nonce('google');
        $authorization = $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'];
        $this->overrides = ['auth' => ['oidc' => [
            'required_provider' => 'entra',
            'providers' => ['entra' => ['enabled' => true, 'tenant_id' => FakeOidcIdp::TENANT, 'client_id' => FakeOidcIdp::CLIENT, 'client_secret' => 's']],
        ]]];
        $nonce = $this->request('nonce', ['provider' => 'google']);
        self::assertSame(403, $nonce->getStatusCode());
        self::assertSame('sign_in_method_not_allowed', $this->code($nonce));
        $token = $this->token(['authorization' => $authorization, 'supplier_id' => $this->suppliers[0]]);
        self::assertSame(403, $token->getStatusCode());
        self::assertSame('sign_in_method_not_allowed', $this->code($token));
        $this->assertNoToken();
    }

    public function testExpiredMyeetLicenceIsReportedAndForeignCompanyRejected(): void
    {
        $license = $this->pdo->prepare(
            'INSERT INTO myeet_checkouts (order_id, payment_id, payload_hash, user_id, supplier_id, sale_managed, license_valid_until, license_readonly_until)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?)'
        );
        $license->execute(['ME' . bin2hex(random_bytes(12)), (string) random_int(1000000000, 9999999999), str_repeat('a', 64),
            $this->user, $this->suppliers[0], time() - 120, time() - 60]);
        $nonce = $this->nonce('google');
        $one = $this->json($this->native('google', $this->googleToken($nonce), $nonce));
        self::assertSame([$this->suppliers[1]], array_column($one['companies'], 'id'));
        $foreign = $this->token(['authorization' => $one['authorization'], 'supplier_id' => $this->suppliers[0]]);
        self::assertSame(400, $foreign->getStatusCode());
        self::assertSame('mobile_company_invalid', $this->code($foreign));

        $license->execute(['ME' . bin2hex(random_bytes(12)), (string) random_int(1000000000, 9999999999), str_repeat('b', 64),
            $this->user, $this->suppliers[1], time() - 120, time() - 60]);
        $nonce = $this->nonce('google');
        $ended = $this->native('google', $this->googleToken($nonce), $nonce);
        self::assertSame(402, $ended->getStatusCode());
        self::assertSame('myeet_license_expired', $this->code($ended));
        $this->assertNoToken();
    }

    public function testTotpIsRequiredOnceAndAuthorizationSurvivesMissingProof(): void
    {
        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        $nonce = $this->nonce('google');
        $started = $this->json($this->native('google', $this->googleToken($nonce), $nonce));
        self::assertSame(['totp'], $started['methods']);
        $request = ['authorization' => $started['authorization'], 'supplier_id' => $this->suppliers[0]];

        $missing = $this->token($request);
        self::assertSame(403, $missing->getStatusCode());
        self::assertSame('step_up_required', $this->code($missing));
        self::assertSame(['totp'], $this->json($missing)['error']['methods']);
        $wrong = $this->token($request + ['totp_code' => '000000' === (new TotpService())->currentCode($secret) ? '111111' : '000000']);
        self::assertSame(400, $wrong->getStatusCode());
        self::assertSame('step_up_proof_invalid', $this->code($wrong));
        $this->assertNoToken();

        $issued = $this->token($request + ['totp_code' => (new TotpService())->currentCode($secret)]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
        $method = $this->pdo->prepare('SELECT step_up_method FROM mobile_oidc_native_authorizations WHERE id_hash = ?');
        $method->execute([hash('sha256', $started['authorization'])]);
        self::assertSame('totp', $method->fetchColumn());
        self::assertSame(409, $this->token($request + ['totp_code' => (new TotpService())->currentCode($secret)])->getStatusCode());
    }

    public function testRepeatedWrongProofExpiresAuthorization(): void
    {
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')
            ->execute([TotpService::generateSecret(), $this->user]);
        $nonce = $this->nonce('google');
        $request = ['authorization' => $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'],
            'supplier_id' => $this->suppliers[0], 'totp_code' => 'abcdef'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            self::assertSame('step_up_proof_invalid', $this->code($this->token($request)));
        }
        self::assertSame('mobile_authorization_expired', $this->code($this->token($request)));
    }

    public function testPasswordIsAskedOnlyWhenConfiguredForAccountWithoutMfa(): void
    {
        $password = 'Synthetic native password';
        $this->pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([$this->container->get(PasswordHasher::class)->hash($password), $this->user]);
        $this->overrides = ['auth' => ['mobile_oidc' => ['require_password_without_mfa' => true]]];
        $nonce = $this->nonce('google');
        $started = $this->json($this->native('google', $this->googleToken($nonce), $nonce));
        self::assertSame(['password'], $started['methods']);
        $request = ['authorization' => $started['authorization'], 'supplier_id' => $this->suppliers[0]];
        self::assertSame('step_up_required', $this->code($this->token($request)));
        self::assertSame('step_up_proof_invalid', $this->code($this->token($request + ['password' => 'wrong'])));
        $issued = $this->token($request + ['password' => $password]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
    }

    public function testMandatoryMfaWithoutAllowedStrongFactorSendsAppToWebFlow(): void
    {
        $nonce = $this->nonce('google');
        $authorization = $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'];
        $this->overrides = ['auth' => ['require_mfa' => true, 'allowed_mfa_methods' => ['passkey', 'totp']]];

        $nonce = $this->nonce('google');
        $refused = $this->native('google', $this->googleToken($nonce), $nonce);
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame('mfa_setup_required', $this->code($refused));
        $token = $this->token(['authorization' => $authorization, 'supplier_id' => $this->suppliers[0]]);
        self::assertSame(403, $token->getStatusCode());
        self::assertSame('mfa_setup_required', $this->code($token));
        $this->assertNoToken();

        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        $this->overrides = ['auth' => ['require_mfa' => true, 'allowed_mfa_methods' => ['passkey']]];
        $nonce = $this->nonce('google');
        self::assertSame('mfa_setup_required', $this->code($this->native('google', $this->googleToken($nonce), $nonce)),
            'TOTP mimo povolené metody vynucené MFA nesplní.');

        $this->overrides = ['auth' => ['require_mfa' => true, 'allowed_mfa_methods' => ['passkey', 'totp']]];
        $nonce = $this->nonce('google');
        $started = $this->json($this->native('google', $this->googleToken($nonce), $nonce));
        self::assertSame(['totp'], $started['methods']);
        $issued = $this->token(['authorization' => $started['authorization'], 'supplier_id' => $this->suppliers[0],
            'totp_code' => (new TotpService())->currentCode($secret)]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
    }

    public function testEmailOtpInstallationSendsAccountWithoutFactorToWebFlow(): void
    {
        $nonce = $this->nonce('google');
        $authorization = $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'];
        $this->overrides = ['auth' => ['email_otp' => ['enabled' => true], 'mobile_oidc' => ['require_password_without_mfa' => true]]];

        $nonce = $this->nonce('google');
        $refused = $this->native('google', $this->googleToken($nonce), $nonce);
        self::assertSame(403, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame('second_factor_unsupported', $this->code($refused));
        self::assertSame(['email_otp'], $this->json($refused)['error']['methods']);
        $token = $this->token(['authorization' => $authorization, 'supplier_id' => $this->suppliers[0]]);
        self::assertSame('second_factor_unsupported', $this->code($token));
        $this->assertNoToken();

        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')
            ->execute([TotpService::generateSecret(), $this->user]);
        $nonce = $this->nonce('google');
        self::assertSame(['totp'], $this->json($this->native('google', $this->googleToken($nonce), $nonce))['methods']);
    }

    public function testTotpDoesNotReplacePasskeyOutsideAllowedMethods(): void
    {
        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        $credential = random_bytes(32);
        $this->pdo->prepare('INSERT INTO webauthn_credentials (user_id, credential_id, credential_id_hash, public_key, label, created_at)
            VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6))')->execute([$this->user, $credential, hash('sha256', $credential, true), 'synthetic', 'Synthetic']);
        $this->overrides = ['auth' => ['allowed_mfa_methods' => ['passkey']]];

        $nonce = $this->nonce('google');
        $started = $this->json($this->native('google', $this->googleToken($nonce), $nonce));
        self::assertSame(['passkey'], $started['methods']);
        $res = $this->token(['authorization' => $started['authorization'], 'supplier_id' => $this->suppliers[0],
            'totp_code' => (new TotpService())->currentCode($secret)]);
        self::assertSame(403, $res->getStatusCode());
        self::assertSame('step_up_required', $this->code($res));
        $this->assertNoToken();

        $this->overrides = ['auth' => ['allowed_mfa_methods' => ['passkey', 'totp']]];
        $nonce = $this->nonce('google');
        self::assertSame(['passkey', 'totp'], $this->json($this->native('google', $this->googleToken($nonce), $nonce))['methods']);
    }

    public function testAccountFailureCapAndTokenIssuanceLimitAreShared(): void
    {
        $secret = TotpService::generateSecret();
        $this->pdo->prepare('UPDATE users SET totp_enabled = 1, totp_secret = ? WHERE id = ?')->execute([$secret, $this->user]);
        $this->overrides = ['rate_limits' => ['password_token_failures_per_hour_per_account' => 2, 'token_create_per_hour' => 1]];
        $nonce = $this->nonce('google');
        $request = ['authorization' => $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'],
            'supplier_id' => $this->suppliers[0]];
        $wrong = '000000' === (new TotpService())->currentCode($secret) ? '111111' : '000000';
        self::assertSame('step_up_proof_invalid', $this->code($this->token($request + ['totp_code' => $wrong])));
        self::assertSame('step_up_proof_invalid', $this->code($this->token($request + ['totp_code' => $wrong])));
        $capped = $this->token($request + ['totp_code' => (new TotpService())->currentCode($secret)]);
        self::assertSame(429, $capped->getStatusCode(), (string) $capped->getBody());
        self::assertSame('rate_limited', $this->code($capped));
        $this->assertNoToken();

        $this->pdo->prepare('DELETE FROM rate_limit_counters WHERE bucket_key = ?')
            ->execute(['rl:password-token:fail:email:' . sha1(mb_strtolower($this->email))]);
        $this->pdo->prepare('UPDATE users SET totp_enabled = 0, totp_secret = NULL WHERE id = ?')->execute([$this->user]);
        $issued = [];
        for ($i = 0; $i < 2; $i++) {
            $nonce = $this->nonce('google');
            $issued[] = $this->token(['authorization' => $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'],
                'supplier_id' => $this->suppliers[0]])->getStatusCode();
        }
        self::assertSame([201, 429], $issued, 'Limit nových tokenů účtu sdílí výměna hesla za token.');
    }

    public function testExpiredAndUnknownAuthorizationIsGone(): void
    {
        $nonce = $this->nonce('google');
        $authorization = $this->json($this->native('google', $this->googleToken($nonce), $nonce))['authorization'];
        $this->pdo->prepare('UPDATE mobile_oidc_native_authorizations SET expires_at = UTC_TIMESTAMP(6) WHERE id_hash = ?')
            ->execute([hash('sha256', $authorization)]);
        foreach ([$authorization, bin2hex(random_bytes(32)), 'garbage'] as $candidate) {
            $res = $this->token(['authorization' => $candidate, 'supplier_id' => $this->suppliers[0]]);
            self::assertSame(410, $res->getStatusCode());
            self::assertSame('mobile_authorization_expired', $this->code($res));
        }
        $this->assertNoToken();
    }

    public function testDisabledOrOtherInstanceIsUnavailableAndProvidersReportNative(): void
    {
        self::assertSame(['google' => true, 'apple' => true], $this->json($this->request('providers', []))['native']);
        $this->overrides = ['auth' => ['mobile_oidc' => ['native' => ['google_android_client_ids' => []]]]];
        self::assertSame(['google' => false, 'apple' => true], $this->json($this->request('providers', []))['native']);
        self::assertSame('mobile_sign_in_unavailable', $this->code($this->request('nonce', ['provider' => 'google'])));
        $this->overrides = ['auth' => ['mobile_oidc' => ['native' => ['apple_bundle_ids' => []]]]];
        self::assertSame(['google' => true, 'apple' => false], $this->json($this->request('providers', []))['native']);
        self::assertSame('mobile_sign_in_unavailable', $this->code($this->request('nonce', ['provider' => 'apple'])));
        self::assertSame(404, $this->request('nonce', ['provider' => 'entra'])->getStatusCode());
        $this->overrides = ['app' => ['url' => 'https://other.example.test']];
        foreach (['nonce', 'native', 'token', 'retry'] as $endpoint) {
            $res = $this->request($endpoint, ['provider' => 'google', 'device_name' => 'x']);
            self::assertSame(404, $res->getStatusCode(), $endpoint);
            self::assertSame('mobile_sign_in_unavailable', $this->code($res));
        }
        self::assertSame(['google' => false, 'apple' => false], $this->json($this->request('providers', []))['native']);
    }

    public function testRetryTokenSignsInOnceTheIdentityIsLinkedAndIsSingleUse(): void
    {
        $sub = $this->retrySub();
        $nonce = $this->nonce('google');
        $missing = $this->native('google', $this->googleToken($nonce, ['sub' => $sub, 'email' => 'nobody-' . $sub . '@example.test']), $nonce);
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('account_not_found', $this->code($missing));
        $first = $this->retryToken($missing);
        $stored = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_unlinked_identities WHERE secret_hash = ? OR secret_hash = ?');
        $stored->execute([$first, hash('sha256', $first)]);
        self::assertSame(1, (int) $stored->fetchColumn(), 'V databázi je jen hash údaje.');

        $still = $this->request('retry', ['retry_token' => $first]);
        self::assertSame(404, $still->getStatusCode(), (string) $still->getBody());
        self::assertSame('account_not_found', $this->code($still));
        $second = $this->retryToken($still);
        self::assertNotSame($first, $second);
        self::assertSame('mobile_retry_expired', $this->code($this->request('retry', ['retry_token' => $first])), 'Použitý údaj neplatí.');

        $this->pdo->prepare("INSERT INTO user_external_identities (user_id, provider, issuer, subject, linked_by) VALUES (?, 'google', 'https://accounts.google.com', ?, 'admin')")
            ->execute([$this->user, $sub]);
        $signedIn = $this->request('retry', ['retry_token' => $second]);
        self::assertSame(200, $signedIn->getStatusCode(), (string) $signedIn->getBody());
        $body = $this->json($signedIn);
        self::assertSame($this->email, $body['email']);
        self::assertSame($this->suppliers, array_column($body['companies'], 'id'));
        self::assertSame([], $body['methods']);
        $gone = $this->request('retry', ['retry_token' => $second]);
        self::assertSame(410, $gone->getStatusCode());
        self::assertSame('mobile_retry_expired', $this->code($gone));
        self::assertSame(0, $this->unlinkedRows($sub));

        $issued = $this->token(['authorization' => $body['authorization'], 'supplier_id' => $this->suppliers[0]]);
        self::assertSame(201, $issued->getStatusCode(), (string) $issued->getBody());
        self::assertSame('oidc:google', $this->tokens()->validate($this->json($issued)['token'])['issued_auth_method']);
    }

    public function testRetryAutolinksAccountCreatedMeanwhileAndStillAsksForSecondFactor(): void
    {
        $this->overrides = ['auth' => ['oidc' => ['autolink_verified_email' => true]]];
        $email = 'autolink-' . bin2hex(random_bytes(4)) . '@example.test';
        $sub = $this->retrySub();
        $nonce = $this->nonce('google');
        $missing = $this->native('google', $this->googleToken($nonce, ['sub' => $sub, 'email' => $email]), $nonce);
        self::assertSame('account_not_found', $this->code($missing));

        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role_id, is_active, totp_enabled, totp_secret) VALUES (?, ?, ?, ?, 1, 1, ?)')
            ->execute([$email, 'disabled', 'Autolink', $this->role, TotpService::generateSecret()]);
        $other = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO user_suppliers (user_id, supplier_id) VALUES (?, ?)')->execute([$other, $this->suppliers[1]]);
        $linked = $this->request('retry', ['retry_token' => $this->retryToken($missing)]);
        self::assertSame(200, $linked->getStatusCode(), (string) $linked->getBody());
        self::assertSame(['totp'], $this->json($linked)['methods']);
        $identity = $this->pdo->prepare("SELECT user_id FROM user_external_identities WHERE provider = 'google' AND subject = ?");
        $identity->execute([$sub]);
        self::assertSame($other, (int) $identity->fetchColumn());
        $step = $this->token(['authorization' => $this->json($linked)['authorization'], 'supplier_id' => $this->suppliers[1]]);
        self::assertSame('step_up_required', $this->code($step));
        $this->pdo->prepare('DELETE FROM mobile_oidc_native_authorizations WHERE user_id = ?')->execute([$other]);
    }

    public function testRetryTokenIsBoundToAppAndKeepsOriginalDeadline(): void
    {
        $sub = $this->retrySub('apple');
        $nonce = $this->nonce('apple');
        $missing = $this->native('apple', $this->appleToken(hash('sha256', $nonce), $sub), $nonce, ['app_id' => self::BUNDLE]);
        self::assertSame('account_not_found', $this->code($missing));
        $token = $this->retryToken($missing);
        $deadline = $this->pdo->prepare('SELECT expires_at, expires_at > UTC_TIMESTAMP(6) + INTERVAL 23 HOUR FROM mobile_oidc_unlinked_identities WHERE subject = ?');
        $deadline->execute([$sub]);
        [$expires, $dayAhead] = $deadline->fetch(\PDO::FETCH_NUM);
        self::assertSame(1, (int) $dayAhead);

        foreach (['cz.other.app', ''] as $foreign) {
            $res = $this->request('retry', ['retry_token' => $token, 'app_id' => $foreign]);
            self::assertSame(410, $res->getStatusCode(), $foreign);
            self::assertSame('mobile_retry_expired', $this->code($res));
        }
        $again = $this->request('retry', ['retry_token' => $token, 'app_id' => self::BUNDLE, 'device_name' => 'Synthetic phone']);
        self::assertSame('account_not_found', $this->code($again));
        $deadline->execute([$sub]);
        self::assertSame($expires, $deadline->fetch(\PDO::FETCH_NUM)[0], 'Opakování platnost neprodlužuje.');

        $this->pdo->prepare('UPDATE mobile_oidc_unlinked_identities SET expires_at = UTC_TIMESTAMP(6) WHERE subject = ?')->execute([$sub]);
        $expired = $this->request('retry', ['retry_token' => $this->retryToken($again), 'app_id' => self::BUNDLE]);
        self::assertSame(410, $expired->getStatusCode());
        self::assertSame('mobile_retry_expired', $this->code($expired));
        foreach ([bin2hex(random_bytes(32)), 'garbage', ''] as $unknown) {
            self::assertSame('mobile_retry_expired', $this->code($this->request('retry', ['retry_token' => $unknown])));
        }
    }

    public function testRetryHonoursRequiredProviderAndAttemptCap(): void
    {
        $sub = $this->retrySub();
        $nonce = $this->nonce('google');
        $token = $this->retryToken($this->native('google', $this->googleToken($nonce, ['sub' => $sub]), $nonce));
        for ($i = 0; $i < \MyInvoice\Service\Auth\MobileOidcIdentityStore::RETRY_ATTEMPTS_PER_HOUR; $i++) {
            $token = $this->retryToken($this->request('retry', ['retry_token' => $token]));
        }
        $limited = $this->request('retry', ['retry_token' => $token]);
        self::assertSame(429, $limited->getStatusCode(), (string) $limited->getBody());
        $this->pdo->exec("DELETE FROM rate_limit_counters WHERE bucket_key LIKE 'rl:mobile-retry:%'");

        $this->overrides = ['auth' => ['oidc' => [
            'required_provider' => 'entra',
            'providers' => ['entra' => ['enabled' => true, 'tenant_id' => FakeOidcIdp::TENANT, 'client_id' => FakeOidcIdp::CLIENT, 'client_secret' => 's']],
        ]]];
        $blocked = $this->request('retry', ['retry_token' => $token]);
        self::assertSame(403, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('sign_in_method_not_allowed', $this->code($blocked));
        self::assertSame(0, $this->unlinkedRows($sub), 'Odmítnutý údaj se spotřebuje.');
    }

    private function retrySub(string $provider = 'google'): string
    {
        return $this->retrySubs[] = $provider === 'apple'
            ? '000123.' . bin2hex(random_bytes(8)) . '.0002'
            : '7' . random_int(100000000, 999999999) . random_int(100000000, 999999999);
    }

    private function retryToken(ResponseInterface $res): string
    {
        self::assertSame(404, $res->getStatusCode(), (string) $res->getBody());
        $token = $this->json($res)['error']['retry_token'] ?? null;
        self::assertIsString($token);
        self::assertSame(1, preg_match('/^[a-f0-9]{64}$/D', $token));
        return $token;
    }

    private function unlinkedRows(string $sub): int
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_unlinked_identities WHERE subject = ?');
        $q->execute([$sub]);
        return (int) $q->fetchColumn();
    }

    private function nonce(string $provider): string
    {
        $res = $this->request('nonce', ['provider' => $provider]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(300, $this->json($res)['expires_in']);
        return $this->json($res)['nonce'];
    }

    /** @param array<string,mixed> $extra */
    private function native(string $provider, string $idToken, string $nonce, array $extra = []): ResponseInterface
    {
        return $this->request('native', ['provider' => $provider, 'id_token' => $idToken, 'nonce' => $nonce,
            'device_name' => 'Synthetic phone'] + $extra);
    }

    /** @param array<string,mixed> $body */
    private function token(array $body): ResponseInterface
    {
        return $this->request('token', $body + ['device_name' => 'Synthetic phone']);
    }

    /** @param array<string,mixed> $override */
    private function googleToken(string $nonce, array $override = []): string
    {
        return $this->idp->sign($this->idp->googleClaims($this->googleSub, $nonce, array_merge(['aud' => self::WEB, 'azp' => self::ANDROID], $override)));
    }

    private function appleToken(string $nonce, ?string $sub = null): string
    {
        $now = time();
        return $this->idp->sign([
            'iss' => 'https://appleid.apple.com', 'aud' => self::BUNDLE, 'exp' => $now + 600, 'iat' => $now,
            'sub' => $sub ?? $this->appleSub, 'nonce' => $nonce, 'nonce_supported' => true,
            'email' => 'x1y2@privaterelay.appleid.com', 'email_verified' => 'true',
        ]);
    }

    /** @param array<string,mixed> $body */
    private function request(string $endpoint, array $body): ResponseInterface
    {
        $path = match ($endpoint) {
            'providers' => '/api/public/mobile-auth/providers',
            'nonce' => '/api/public/mobile-auth/nonce',
            'native' => '/api/public/mobile-auth/native',
            'token' => '/api/public/mobile-auth/native/token',
            'retry' => '/api/public/mobile-auth/native/retry',
        };
        $request = (new ServerRequestFactory())
            ->createServerRequest($endpoint === 'providers' ? 'GET' : 'POST', self::ORIGIN . $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('User-Agent', 'synthetic-native')->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)))
            ->withParsedBody($body);
        $response = new \Slim\Psr7\Response();
        if ($endpoint === 'providers') {
            return $this->container->make(\MyInvoice\Action\Auth\MobileOidcAction::class, ['access' => $this->access()])
                ->providers($request, $response);
        }
        return $this->action()->{$endpoint}($request, $response);
    }

    private function config(): Config
    {
        $base = $this->container->get(Config::class);
        $data = array_replace_recursive($base->all(), [
            'app' => ['url' => self::ORIGIN],
            'myeet' => ['sale_managed' => true],
            'auth' => [
                'require_mfa' => false,
                'mobile_oidc' => ['enabled' => true, 'require_password_without_mfa' => false, 'native' => [
                    'google_client_ids' => [self::ANDROID, self::WEB, 'not-a-client-id'],
                    'google_android_client_ids' => [self::ANDROID],
                    'apple_bundle_ids' => [self::BUNDLE],
                ]],
                'oidc' => ['enabled' => true, 'autolink_verified_email' => false, 'required_provider' => '', 'providers' => [
                    'google' => ['enabled' => true, 'client_id' => self::WEB, 'client_secret' => 'synthetic'],
                    'apple' => ['enabled' => true, 'team_id' => 'SYNTHETIC1', 'key_id' => 'SYNTHETIC2',
                        'services_id' => 'cz.example.ucto.web', 'private_key' => $this->applePem],
                ]],
            ],
        ], $this->overrides);
        foreach (['google_client_ids', 'google_android_client_ids', 'apple_bundle_ids'] as $list) {
            $override = $this->overrides['auth']['mobile_oidc']['native'][$list] ?? null;
            if (is_array($override)) {
                $data['auth']['mobile_oidc']['native'][$list] = $override;
            }
        }
        if (is_array($this->overrides['auth']['allowed_mfa_methods'] ?? null)) {
            $data['auth']['allowed_mfa_methods'] = $this->overrides['auth']['allowed_mfa_methods'];
        }
        return new Config($data, $base->dataDir());
    }

    private function access(?Config $config = null): MobileOidcAccess
    {
        $config ??= $this->config();
        $registry = new OidcProviderRegistry($config);
        $mfa = new MfaPolicyService($config);
        $db = $this->container->get(Connection::class);
        $myeet = new MyeetCompanyAccess($db, $config, new NativeClock());
        $suppliers = new SupplierAccessResolver($db, $this->container->get(\MyInvoice\Repository\UserSupplierRepository::class), myeet: $myeet);
        return $this->container->make(MobileOidcAccess::class, [
            'myeet' => $myeet, 'supplierAccess' => $suppliers,
            'roles' => $this->container->make(PermissionResolver::class, ['supplierAccess' => $suppliers]),
            'config' => $config, 'providers' => $registry, 'loginPolicy' => new LoginPolicyService($config, $registry),
            'mfaPolicy' => $mfa, 'verification' => $this->container->make(ApiTokenStepUpPolicy::class, ['policy' => $mfa]),
        ]);
    }

    private function action(): MobileOidcNativeAction
    {
        $config = $this->config();
        $registry = new OidcProviderRegistry($config);
        $policy = new LoginPolicyService($config, $registry);
        $verifier = new IdTokenVerifier(new JwksCache($this->idp, $this->cacheDir));
        $oidc = $this->container->make(OidcLoginService::class, [
            'config' => $config, 'providers' => $registry, 'loginPolicy' => $policy, 'verifier' => $verifier, 'http' => $this->idp,
        ]);
        $limits = $config->all();
        $limits['redis']['enabled'] = false;
        $limits['rate_limits']['enabled'] = true;
        $limits = new Config($limits, $config->dataDir());
        $rateLimit = new RateLimitMiddleware($limits, new RedisFactory($limits), new ResponseFactory(), new IpMatcher(),
            $this->container->get(Connection::class));
        return $this->container->make(MobileOidcNativeAction::class, [
            'access' => $this->access($config), 'providers' => $registry, 'verifier' => $verifier, 'oidc' => $oidc, 'loginPolicy' => $policy,
            'config' => $config, 'rateLimit' => $rateLimit,
        ]);
    }

    private function tokens(): ApiTokenService
    {
        return new ApiTokenService($this->container->get(Connection::class), $this->container->get(\MyInvoice\Infrastructure\Cache\RedisFactory::class), null, $this->config());
    }

    private function assertNoAuthorization(): void
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_native_authorizations WHERE user_id = ?');
        $q->execute([$this->user]);
        self::assertSame(0, (int) $q->fetchColumn());
    }

    private function assertNoToken(): void
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM api_tokens WHERE user_id = ?');
        $q->execute([$this->user]);
        self::assertSame(0, (int) $q->fetchColumn());
    }

    private function code(ResponseInterface $res): ?string
    {
        return $this->json($res)['error']['code'] ?? null;
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
