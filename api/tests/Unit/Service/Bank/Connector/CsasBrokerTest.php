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
use MyInvoice\Service\Bank\Connector\CsasBroker;
use MyInvoice\Service\Bank\Connector\CsasCredentialVault;
use MyInvoice\Service\Bank\Connector\CsasSharedConsent;
use MyInvoice\Service\OAuth\OAuthClientFlow;
use PHPUnit\Framework\TestCase;

/**
 * Česká spořitelna přes aplikaci MyÚčta u spravované instance: client_secret instance
 * nikdy nemá, api_key si stáhne z licenčního serveru a účty volá sama.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class CsasBrokerTest extends TestCase
{
    private const IDENTITY = ['license_key' => 'MYU-SYNTH-KEY', 'instance_id' => 'inst-synthetic'];
    private const CREDENTIALS = ['ok' => true, 'environment' => 'production', 'api_key' => 'synthetic-api-key',
        'client_id' => 'synthetic-client', 'redirect_uri' => 'https://myucto.cz/oauth/csas/callback'];

    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir() . '/csas-broker-' . bin2hex(random_bytes(6)) . '.enc';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
    }

    private function config(array $data = []): Config
    {
        return new Config(array_replace_recursive(['app' => ['managed' => true, 'secret_encryption_key' => base64_encode(str_repeat('k', 32))],
            'license' => ['server_url' => 'https://licence.invalid']], $data));
    }

    private function broker(array $responses, array &$history, ?Config $config = null): CsasBroker
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $config ??= $this->config();
        return new CsasBroker($config, new Client(['handler' => $stack]), new SecretEncryption($config),
            static fn (): ?array => self::IDENTITY, $this->cache);
    }

    public function testOnlyManagedInstallationWithoutOwnKeysUsesBroker(): void
    {
        $history = [];
        self::assertTrue($this->broker([], $history)->enabled());
        self::assertFalse($this->broker([], $history, $this->config(['app' => ['managed' => false]]))->enabled(), 'Self-hosted instalace');
        self::assertFalse($this->broker([], $history, $this->config(['bank_connectors' => ['csas' => ['broker' => false]]]))->enabled());
        self::assertFalse($this->broker([], $history, $this->config(['bank_connectors' => ['csas' => ['platform' => ['api_key' => 'x']]]]))->enabled(),
            'Klíče dodané do cfg mají přednost.');
    }

    public function testCredentialsAreFetchedOnceAndSurviveServerOutage(): void
    {
        $history = [];
        $broker = $this->broker([new Response(200, [], json_encode(self::CREDENTIALS))], $history);
        self::assertSame('synthetic-api-key', $broker->credentials('production')['api_key']);
        self::assertSame('https://licence.invalid/api/csas/credentials', (string) $history[0]['request']->getUri());
        self::assertSame(self::IDENTITY + ['environment' => 'production'], json_decode((string) $history[0]['request']->getBody(), true));
        self::assertStringNotContainsString('synthetic-api-key', (string) file_get_contents($this->cache), 'Uložená kopie je šifrovaná.');

        // Nový proces: čerstvá kopie z disku, server se nevolá.
        $second = [];
        self::assertSame('synthetic-client', $this->broker([], $second)->credentials('production')['client_id']);
        self::assertSame([], $second);
    }

    public function testRefusedInstallationGetsNoCredentials(): void
    {
        $history = [];
        $broker = $this->broker([new Response(403, [], '{"ok":false,"broker_error":"instance_not_managed"}')], $history);
        $this->expectException(BankConnectorException::class);
        $broker->credentials('production');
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
