<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Auth;

use MyInvoice\Action\Auth\MobileOidcAction;
use MyInvoice\Action\Auth\OidcAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\LoginPolicyService;
use MyInvoice\Service\Auth\MobileOidcAccess;
use MyInvoice\Service\Auth\Oidc\IdTokenVerifier;
use MyInvoice\Service\Auth\Oidc\JwksCache;
use MyInvoice\Service\Auth\Oidc\OidcException;
use MyInvoice\Service\Auth\Oidc\OidcFlowStore;
use MyInvoice\Service\Auth\Oidc\OidcLoginService;
use MyInvoice\Service\Auth\Oidc\OidcProviderRegistry;
use MyInvoice\Service\OAuth\Pkce;
use MyInvoice\Tests\Support\FakeOidcIdp;
use MyInvoice\Tests\Support\OpensslConfigTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Webový tok mobilní aplikace: identita Googlu bez účtu se vrací do aplikace jen jako
 * kód identity, který vymění aplikace s PKCE verifierem.
 */
#[Group('integration')]
final class MobileOidcIdentityTest extends TestCase
{
    use OpensslConfigTrait;

    private const ORIGIN = 'https://eet.myucto.online';
    private const IDENTITY = '/api/public/mobile-auth/identity';

    private \DI\Container $container;
    private \PDO $pdo;
    private FakeOidcIdp $idp;
    private string $cacheDir;
    private string $applePem;
    private string $state;
    private string $verifier;
    /** @var list<string> */
    private array $subjects = [];
    /** @var array<string,mixed> */
    private array $overrides = [];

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
        $this->cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oidc-identity-' . bin2hex(random_bytes(4));
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + self::opensslConfigArgs());
        openssl_pkey_export($key, $pem, null, self::opensslConfigArgs());
        $this->applePem = $pem;
        $this->state = bin2hex(random_bytes(32));
        $this->verifier = Pkce::verifier();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->cacheDir);
        if (isset($this->pdo) && $this->subjects !== []) {
            $this->pdo->prepare('DELETE FROM mobile_oidc_unlinked_identities WHERE subject IN ('
                . implode(',', array_fill(0, count($this->subjects), '?')) . ')')->execute($this->subjects);
        }
    }

    public function testUnknownIdentityReturnsCodeExchangeableOnlyWithVerifierAndOnce(): void
    {
        $location = $this->unlinkedLogin($this->mobileReturnTo(Pkce::challenge($this->verifier)), ['name' => 'Jana Testová']);
        self::assertStringStartsWith('myucto://oauth/callback?state=' . $this->state . '&error=account_not_found&identity_code=', $location);
        self::assertStringNotContainsString('example.test', $location, 'V návratové adrese není e-mail.');
        $code = self::query($location)['identity_code'];
        self::assertSame(1, preg_match('/^[a-f0-9]{64}$/D', $code));
        $stored = $this->pdo->prepare("SELECT COUNT(*) FROM mobile_oidc_unlinked_identities WHERE kind = 'identity' AND secret_hash = ?");
        $stored->execute([hash('sha256', $code)]);
        self::assertSame(1, (int) $stored->fetchColumn(), 'V databázi je jen hash kódu.');

        foreach ([Pkce::verifier(), '', 'short'] as $wrong) {
            $res = $this->exchange($code, $wrong);
            self::assertSame(400, $res->getStatusCode());
            self::assertSame('identity_code_invalid', $this->code($res));
        }
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame([
            'provider' => 'google',
            'email' => 'unlinked-' . end($this->subjects) . '@example.test',
            'name' => 'Jana Testová',
            'is_private_email' => false,
        ], $this->json($res));
        self::assertSame('identity_code_invalid', $this->code($this->exchange($code, $this->verifier)), 'Kód platí jen jednou.');
    }

    public function testCodeExpiresAndUnverifiedEmailIsNotReturned(): void
    {
        $code = self::query($this->unlinkedLogin($this->mobileReturnTo(Pkce::challenge($this->verifier)), ['email_verified' => false]))['identity_code'];
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertNull($this->json($res)['email']);

        $code = self::query($this->unlinkedLogin($this->mobileReturnTo(Pkce::challenge($this->verifier))))['identity_code'];
        $this->pdo->prepare('UPDATE mobile_oidc_unlinked_identities SET expires_at = UTC_TIMESTAMP(6) WHERE secret_hash = ?')
            ->execute([hash('sha256', $code)]);
        self::assertSame('identity_code_invalid', $this->code($this->exchange($code, $this->verifier)));
    }

    public function testNoCodeWithoutValidChallengeOrOutsideMobileReturn(): void
    {
        foreach ([null, 'too-short'] as $challenge) {
            self::assertSame('myucto://oauth/callback?state=' . $this->state . '&error=account_not_found',
                $this->unlinkedLogin($this->mobileReturnTo($challenge)));
        }
        self::assertSame('/login?sso_error=' . OidcException::NOT_LINKED, $this->unlinkedLogin('/invoices'));
        $this->overrides = ['auth' => ['mobile_oidc' => ['enabled' => false]]];
        self::assertSame('/login?sso_error=' . OidcException::NOT_LINKED,
            $this->unlinkedLogin($this->mobileReturnTo(Pkce::challenge($this->verifier))));
        $rows = $this->pdo->prepare('SELECT COUNT(*) FROM mobile_oidc_unlinked_identities WHERE subject IN ('
            . implode(',', array_fill(0, count($this->subjects), '?')) . ')');
        $rows->execute($this->subjects);
        self::assertSame(0, (int) $rows->fetchColumn());
    }

    public function testExchangeIsUnavailableOutsideMobileInstance(): void
    {
        $code = self::query($this->unlinkedLogin($this->mobileReturnTo(Pkce::challenge($this->verifier))))['identity_code'];
        $this->overrides = ['app' => ['url' => 'https://other.example.test']];
        $res = $this->exchange($code, $this->verifier);
        self::assertSame(404, $res->getStatusCode());
        self::assertSame('mobile_sign_in_unavailable', $this->code($res));
        $this->overrides = [];
        self::assertSame(200, $this->exchange($code, $this->verifier)->getStatusCode(), 'Nedostupná výměna kód nespotřebuje.');
    }

    /**
     * Přihlášení Googlem s identitou bez účtu přes OidcAction, vrací adresu návratu.
     *
     * @param array<string,mixed> $claims
     */
    private function unlinkedLogin(string $returnTo, array $claims = []): string
    {
        $sub = $this->subjects[] = '8' . random_int(100000000, 999999999) . random_int(100000000, 999999999);
        $action = $this->oidcAction();
        $factory = new ServerRequestFactory();
        $start = $action->login(
            $factory->createServerRequest('GET', self::ORIGIN . '/api/auth/oidc/google/login')->withQueryParams(['return_to' => $returnTo]),
            (new ResponseFactory())->createResponse(),
            ['provider' => 'google'],
        );
        self::assertSame(302, $start->getStatusCode());
        self::assertSame(1, preg_match('/=([a-f0-9]{64});/', $start->getHeaderLine('Set-Cookie'), $binding));
        $this->idp->nextClaims = $this->idp->googleClaims($sub, (string) $this->idp->lastNonce,
            $claims + ['email' => 'unlinked-' . $sub . '@example.test']);
        $callback = $action->callback(
            $factory->createServerRequest('GET', self::ORIGIN . '/api/auth/oidc/google/callback', ['REMOTE_ADDR' => '127.0.0.1'])
                ->withQueryParams(['state' => self::query($start->getHeaderLine('Location'))['state'], 'code' => 'c'])
                ->withCookieParams([OidcFlowStore::bindingCookieName((string) $this->config()->get('session.cookie_name', '__Host-myinvoice_session')) => $binding[1]]),
            (new ResponseFactory())->createResponse(),
            ['provider' => 'google'],
        );
        self::assertSame(302, $callback->getStatusCode());
        return $callback->getHeaderLine('Location');
    }

    private function mobileReturnTo(?string $challenge): string
    {
        $params = ['provider' => 'google', 'state' => $this->state, 'redirect_uri' => 'myucto://oauth/callback'];
        if ($challenge !== null) {
            $params['code_challenge'] = $challenge;
        }
        return '/oauth/continue?' . http_build_query(['target' => '/api/auth/mobile/authorize?' . http_build_query($params)]);
    }

    private function exchange(string $code, string $verifier): ResponseInterface
    {
        $body = ['identity_code' => $code, 'code_verifier' => $verifier];
        $request = (new ServerRequestFactory())->createServerRequest('POST', self::ORIGIN . self::IDENTITY, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('User-Agent', 'synthetic-mobile')->withParsedBody($body);
        $config = $this->config();
        $registry = new OidcProviderRegistry($config);
        $access = $this->container->make(MobileOidcAccess::class, [
            'config' => $config, 'providers' => $registry, 'loginPolicy' => new LoginPolicyService($config, $registry),
        ]);
        return $this->container->make(MobileOidcAction::class, ['access' => $access])->identity($request, new \Slim\Psr7\Response());
    }

    private function oidcAction(): OidcAction
    {
        $config = $this->config();
        $registry = new OidcProviderRegistry($config);
        $policy = new LoginPolicyService($config, $registry);
        $oidc = $this->container->make(OidcLoginService::class, [
            'config' => $config, 'providers' => $registry, 'loginPolicy' => $policy, 'http' => $this->idp,
            'verifier' => new IdTokenVerifier(new JwksCache($this->idp, $this->cacheDir)),
        ]);
        return $this->container->make(OidcAction::class, ['oidc' => $oidc, 'loginPolicy' => $policy, 'config' => $config]);
    }

    private function config(): Config
    {
        $base = $this->container->get(Config::class);
        return new Config(array_replace_recursive($base->all(), [
            'app' => ['url' => self::ORIGIN],
            'auth' => [
                'mobile_oidc' => ['enabled' => true],
                'oidc' => ['enabled' => true, 'autolink_verified_email' => false, 'required_provider' => '', 'providers' => [
                    'google' => ['enabled' => true, 'client_id' => FakeOidcIdp::GOOGLE_CLIENT, 'client_secret' => 'synthetic'],
                    'apple' => ['enabled' => true, 'team_id' => 'SYNTHETIC1', 'key_id' => 'SYNTHETIC2',
                        'services_id' => 'cz.example.ucto.web', 'private_key' => $this->applePem],
                ]],
            ],
        ], $this->overrides), $base->dataDir());
    }

    /** @return array<string,string> */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return $query;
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
