<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use MyInvoice\Action\Admin\Import\AiProviderCredentialsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Import\AzureOpenAiClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as Psr7Response;

/**
 * Uložený Azure OpenAI klíč patří k endpointu, pro který byl zadán. Změna endpointu
 * bez nového klíče se odmítne a uložený klíč dál míří jen na původní adresu; s novým
 * klíčem změna projde. Síť nahrazuje Guzzle MockHandler, který zaznamenává požadavky.
 *
 * Vše běží v transakci, která se na konci vrací; klíče jsou syntetické.
 */
#[Group('integration')]
final class AiProviderAzureEndpointKeyTest extends TestCase
{
    private const ORIGINAL = 'https://synthetic-tenant.openai.azure.com';
    private const OTHER = 'https://synthetic-gateway.azure-api.net';

    private ContainerInterface $container;
    private Connection $db;
    private AiProviderCredentialsAction $action;
    private AzureOpenAiClient $azure;
    private int $supplierId = 0;
    private int $userId = 0;
    private string $key;
    /** @var array<int,array{request:RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 3) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje, test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->db = $this->container->get(Connection::class);
        if ($this->container->get(SecretEncryption::class)->validateKey() !== null) {
            $this->markTestSkipped('Šifrovací klíč není nastaven.');
        }
        $pdo = $this->db->pdo();
        $this->supplierId = (int) ($pdo->query('SELECT MIN(id) FROM supplier')->fetchColumn() ?: 0);
        $this->userId = (int) ($pdo->query('SELECT MIN(id) FROM users')->fetchColumn() ?: 0);
        if ($this->supplierId === 0 || $this->userId === 0) {
            $this->markTestSkipped('Chybí supplier/user.');
        }

        $queue = [];
        for ($i = 0; $i < 4; $i++) {
            $queue[] = new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{"model":"gpt-5","choices":[{"message":{"content":"OK"}}]}');
        }
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));
        $this->azure = new AzureOpenAiClient(
            $this->db,
            $this->container->get(SecretEncryption::class),
            $this->container->get(LoggerInterface::class),
            new Client(['handler' => $stack, 'http_errors' => false]),
        );
        $this->container->set(AzureOpenAiClient::class, $this->azure);
        $this->action = $this->container->get(AiProviderCredentialsAction::class);

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE supplier SET ai_provider = 'azure_openai', ai_data_region = 'eu', ai_eu_residency_required = 0 WHERE id = ?")
            ->execute([$this->supplierId]);
        $this->key = 'synthetic-azure-key-' . bin2hex(random_bytes(8));
        $this->azure->setCredentials($this->supplierId, $this->key, self::ORIGINAL, 'gpt-5', '2024-10-21');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    public function testEndpointChangeWithoutKeyIsRefusedAndKeyStaysWithOriginalEndpoint(): void
    {
        $res = $this->call('update', ['provider' => 'azure_openai', 'endpoint' => self::OTHER, 'deployment' => 'gpt-5', 'api_version' => '2024-10-21']);

        self::assertSame(400, $res['status']);
        self::assertSame('azure_endpoint_key_required', $res['body']['error']['code'] ?? null);
        $creds = $this->azure->getCredentials($this->supplierId);
        self::assertSame(self::ORIGINAL, $creds['endpoint'] ?? null);
        self::assertSame($this->key, $creds['api_key'] ?? null);
        self::assertSame([], $this->history, 'uložení nesmí nic odeslat');

        $test = $this->call('test', ['provider' => 'azure_openai']);
        self::assertSame(200, $test['status']);
        self::assertSame(['synthetic-tenant.openai.azure.com'], $this->sentHosts(), 'test míří jen na původní endpoint');
    }

    public function testClearingEndpointWithoutKeyIsRefusedToo(): void
    {
        $res = $this->call('update', ['provider' => 'azure_openai', 'endpoint' => '', 'deployment' => 'gpt-5']);

        self::assertSame(400, $res['status']);
        self::assertSame('azure_endpoint_key_required', $res['body']['error']['code'] ?? null);
        self::assertSame(self::ORIGINAL, $this->azure->getCredentials($this->supplierId)['endpoint'] ?? null);
    }

    public function testSameEndpointWithoutKeyKeepsConfigOnlySave(): void
    {
        $res = $this->call('update', [
            'provider' => 'azure_openai',
            'endpoint' => 'https://SYNTHETIC-TENANT.openai.azure.com/',
            'deployment' => 'gpt-5-mini',
            'api_version' => '2024-10-21',
        ]);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        $creds = $this->azure->getCredentials($this->supplierId);
        self::assertSame('gpt-5-mini', $creds['deployment'] ?? null);
        self::assertSame($this->key, $creds['api_key'] ?? null);
        self::assertSame([], $this->history);
    }

    public function testEndpointChangeWithNewKeyIsSaved(): void
    {
        $newKey = 'synthetic-azure-key-new-' . bin2hex(random_bytes(8));

        $res = $this->call('update', [
            'provider' => 'azure_openai',
            'api_key' => $newKey,
            'endpoint' => self::OTHER,
            'deployment' => 'gpt-5',
            'api_version' => '2024-10-21',
        ]);

        self::assertSame(200, $res['status'], json_encode($res['body']));
        $creds = $this->azure->getCredentials($this->supplierId);
        self::assertSame(self::OTHER, $creds['endpoint'] ?? null);
        self::assertSame($newKey, $creds['api_key'] ?? null);
        self::assertSame(['synthetic-gateway.azure-api.net'], $this->sentHosts());
        self::assertSame($newKey, $this->history[0]['request']->getHeaderLine('api-key'));
    }

    /** @return list<string> */
    private function sentHosts(): array
    {
        return array_map(static fn (array $entry): string => $entry['request']->getUri()->getHost(), $this->history);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int, body:array<string,mixed>}
     */
    private function call(string $method, array $body): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method === 'test' ? 'POST' : 'PUT', '/api/admin/imports/ai/credentials')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withParsedBody($body);
        $response = $this->action->{$method}($request, new Psr7Response());
        $response->getBody()->rewind();
        $decoded = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
