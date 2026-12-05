<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Bank\Connector;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\CsasOAuthRepository;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Bank\Connector\BankConnectorException;
use MyInvoice\Service\Bank\Connector\CsasApiClient;
use MyInvoice\Service\Bank\Connector\BankBroker;
use MyInvoice\Service\Bank\Connector\KbPlusApiClient;
use MyInvoice\Service\Bank\Connector\KbPlusCredentialVault;
use MyInvoice\Service\Bank\Connector\KbPlusRegistrationClient;
use MyInvoice\Repository\KbPlusOAuthRepository;
use MyInvoice\Service\Bank\Connector\CsasCredentialVault;
use MyInvoice\Service\Bank\Connector\CsasSharedConsent;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use PHPUnit\Framework\TestCase;

/**
 * Banky přes aplikaci MyÚčta u spravované instalace: tajné klíče aplikace (client_secret ČS,
 * certifikát a klíč Client Registration KB) instance nikdy nemá; ostatní klíče si stáhne
 * z licenčního serveru a banku volá sama.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class BankBrokerTest extends TestCase
{
    private const IDENTITY = ['license_key' => 'MYU-SYNTH-KEY', 'instance_id' => 'inst-synthetic'];
    private const CREDENTIALS = ['ok' => true, 'environment' => 'production', 'api_key' => 'synthetic-api-key',
        'client_id' => 'synthetic-client', 'redirect_uri' => 'https://myucto.cz/oauth/csas/callback'];

    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/bank-broker-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cache . '/*') ?: [] as $file) @unlink($file);
        @rmdir($this->cache);
    }

    private function config(array $data = []): Config
    {
        return new Config(array_replace_recursive(['app' => ['managed' => true, 'secret_encryption_key' => base64_encode(str_repeat('k', 32))],
            'license' => ['server_url' => 'https://licence.invalid']], $data));
    }

    private function broker(array $responses, array &$history, ?Config $config = null): BankBroker
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $config ??= $this->config();
        return new BankBroker($config, new Client(['handler' => $stack]), new SecretEncryption($config),
            static fn (): ?array => self::IDENTITY, $this->cache);
    }

    public function testBrokerIsEnabledForManagedOrExplicitlyConfiguredInstallations(): void
    {
        $history = [];
        $enabled = fn (array $config, string $provider = BankBroker::CSAS): bool => $this->broker([], $history, $this->config($config))->enabled($provider);
        self::assertTrue($enabled([]), 'Hostovaná instance');
        self::assertTrue($enabled([], BankBroker::KB_PLUS));
        self::assertFalse($enabled(['app' => ['managed' => false]]), 'Self-hosted instalace');
        self::assertFalse($enabled(['app' => ['managed' => false]], BankBroker::KB_PLUS));
        self::assertTrue($enabled(['app' => ['managed' => false], 'bank_connectors' => ['broker' => true]], BankBroker::KB_PLUS),
            'Velká spravovaná instalace zapnutá v cfg');
        self::assertFalse($enabled(['bank_connectors' => ['csas' => ['broker' => false]]]));
        self::assertFalse($enabled(['bank_connectors' => ['csas' => ['platform' => ['api_key' => 'x']]]]), 'Klíče dodané do cfg mají přednost.');
        self::assertFalse($enabled(['bank_connectors' => ['broker' => true, 'csas' => ['platform' => ['api_key' => 'x']]]]),
            'Obecné zapnutí nepřebije klíče provozovatele ČS');
        self::assertTrue($enabled(['bank_connectors' => ['csas' => ['broker' => true, 'platform' => ['api_key' => 'x']]]]),
            'Výslovné zapnutí u banky ano');
        self::assertTrue($enabled(['bank_connectors' => ['broker' => true, 'csas' => ['platform' => ['api_key' => 'x']]]], BankBroker::KB_PLUS));
    }

    public function testKbPlusKeysComeFromBrokerAndSoftwareStatementIsMadeThere(): void
    {
        $brokerHistory = [];
        $broker = $this->broker([
            new Response(200, [], json_encode(['ok' => true, 'environment' => 'production',
                'oauth_api_key' => 'synthetic-oauth', 'adaa_api_key' => 'synthetic-adaa', 'batchda_api_key' => ''])),
            new Response(201, [], 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln'),
        ], $brokerHistory);

        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => str_repeat('a', 24), 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => 'adaa'])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new KbPlusApiClient(new Client(['handler' => $stack]), broker: $broker);
        $client->refreshAccessToken(['broker' => true, 'client_id' => 'c', 'client_secret' => 's', 'refresh_token' => 'r', 'scope' => 'adaa',
            'redirect_uri' => 'https://example.invalid/cb']);
        self::assertSame('synthetic-oauth', $history[0]['request']->getHeaderLine('apiKey'));

        // Klient registrace KB je v aplikaci vázaný na certifikát (BankCertificateCurlFactory) a bez
        // certifikátu požadavek odmítne; přes aplikaci MyÚčta se proto nesmí použít vůbec.
        $certificateBound = new Client(['handler' => HandlerStack::create(static function (): never {
            throw new \LogicException('Klient s certifikátem KB se přes aplikaci MyÚčta nepoužívá.');
        })]);
        $registration = new KbPlusRegistrationClient($certificateBound, $broker);
        self::assertSame('eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln', $registration->createSoftwareStatement(['broker' => true], [
            'softwareName' => 'MyÚčto.cz', 'softwareNameEn' => 'MyUcto.cz',
            'softwareId' => 'abc', 'softwareVersion' => '1.0', 'softwareUri' => 'https://example.invalid',
            'redirectUris' => ['https://example.invalid/cb'], 'registrationBackUri' => 'https://example.invalid/reg',
            'contacts' => ['email: synthetic@example.invalid']]));
        $request = $brokerHistory[1]['request'];
        self::assertSame('https://licence.invalid/api/kb-plus/software-statement', (string) $request->getUri());
        self::assertSame('', $request->getHeaderLine('apiKey'), 'Klíč Client Registration instance nemá.');
        $sent = json_decode((string) $request->getBody(), true);
        self::assertSame(self::IDENTITY['instance_id'], $sent['instance_id']);
        self::assertSame(['https://example.invalid/cb'], $sent['metadata']['redirectUris']);
        self::assertArrayNotHasKey(CURLOPT_SSLCERT_BLOB, $brokerHistory[1]['options']['curl'] ?? [], 'Bez certifikátu poskytovatele.');
    }

    public function testKbPlusVaultAcceptsBrokerAccessOnlyWithoutAppKeys(): void
    {
        $vault = new KbPlusCredentialVault(new KbPlusApiClient(new Client()), $this->createMock(KbPlusOAuthRepository::class),
            $this->createMock(SecretEncryption::class), $this->createMock(OAuthClientFlow::class));
        $access = ['version' => 1, 'supplier_id' => 7, 'connection_id' => 3, 'broker' => true, 'client_id' => 'c',
            'client_secret' => 's', 'redirect_uri' => 'https://example.invalid/cb', 'scope' => 'adaa', 'refresh_token' => 'r',
            'access_token' => 'a', 'access_expires_at' => time() + 300, 'account_id' => 'acc', 'account_iban' => 'CZ0401000000191000000005',
            'account_currency' => 'CZK', 'call_guard_key' => str_repeat('g', 43)];
        self::assertTrue($vault->decode(json_encode($access))['broker']);
        $this->expectException(BankConnectorException::class);
        $vault->decode(json_encode($access + ['adaa_api_key' => 'leaked']));
    }

    public function testCredentialsAreFetchedOnceAndSurviveServerOutage(): void
    {
        $history = [];
        $broker = $this->broker([new Response(200, [], json_encode(self::CREDENTIALS))], $history);
        self::assertSame('synthetic-api-key', $broker->credentials(BankBroker::CSAS)['api_key']);
        self::assertSame('https://licence.invalid/api/csas/credentials', (string) $history[0]['request']->getUri());
        self::assertSame(self::IDENTITY + ['environment' => 'production'], json_decode((string) $history[0]['request']->getBody(), true));
        self::assertStringNotContainsString('synthetic-api-key', (string) file_get_contents($this->cache . '/broker-csas.enc'), 'Uložená kopie je šifrovaná.');

        // Nový proces: čerstvá kopie z disku, server se nevolá.
        $second = [];
        self::assertSame('synthetic-client', $this->broker([], $second)->credentials(BankBroker::CSAS)['client_id']);
        self::assertSame([], $second);
    }

    public function testRefusedInstallationGetsNoCredentials(): void
    {
        $history = [];
        $broker = $this->broker([new Response(403, [], '{"ok":false,"broker_error":"instance_not_managed"}')], $history);
        $this->expectException(BankConnectorException::class);
        $broker->credentials(BankBroker::CSAS);
    }

    public function testTokenGoesThroughBrokerWithoutClientSecretAndApiKeyComesFromBroker(): void
    {
        $brokerHistory = [];
        $broker = $this->broker([new Response(200, [], json_encode(self::CREDENTIALS))], $brokerHistory);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'new-access', 'token_type' => 'Bearer', 'expires_in' => 300])),
            new Response(200, [], json_encode(['pageCount' => 1, 'pageNumber' => 0, 'pageSize' => 200, 'accounts' => []])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new CsasApiClient(new Client(['handler' => $stack]), false, new \Psr\Log\NullLogger(), $broker);
        $credentials = ['broker' => true, 'client_id' => 'synthetic-client', 'redirect_uri' => 'https://myucto.cz/oauth/csas/callback',
            'refresh_token' => 'synthetic-refresh', 'access_token' => 'synthetic-access', 'environment' => 'production'];

        self::assertSame('new-access', $client->refresh($credentials)['access_token']);
        self::assertSame('https://licence.invalid/api/csas/token', (string) $history[0]['request']->getUri());
        $sent = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'synthetic-refresh'] + self::IDENTITY + ['environment' => 'production'], $sent);

        $client->accounts($credentials);
        self::assertStringStartsWith('https://www.csas.cz/', (string) $history[1]['request']->getUri(), 'Účty volá instance přímo.');
        self::assertSame('synthetic-api-key', $history[1]['request']->getHeaderLine('WEB-API-key'));
    }

    public function testVaultAcceptsBrokerAccessOnlyWithoutAppKeys(): void
    {
        $vault = new CsasCredentialVault(new CsasApiClient(new Client()), $this->createMock(CsasOAuthRepository::class),
            $this->createMock(SecretEncryption::class), $this->createMock(OAuthClientFlow::class), new CsasSharedConsent(new Config([])));
        $access = ['version' => 1, 'supplier_id' => 7, 'connection_id' => 3, 'broker' => true, 'client_id' => 'synthetic-client',
            'redirect_uri' => 'https://myucto.cz/oauth/csas/callback', 'access_token' => 'a', 'refresh_token' => 'r',
            'access_expires_at' => time() + 300, 'account_id' => 'acc', 'account_iban' => 'CZ6508000000001000000005',
            'account_currency' => 'CZK', 'call_guard_key' => str_repeat('a', 64), 'environment' => 'production'];
        self::assertTrue($vault->decode(json_encode($access))['broker']);

        $this->expectException(BankConnectorException::class);
        $vault->decode(json_encode($access + ['client_secret' => 'leaked']));
    }
}
