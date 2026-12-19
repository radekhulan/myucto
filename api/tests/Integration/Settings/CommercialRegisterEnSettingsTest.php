<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Settings;

use MyInvoice\Action\Settings\SettingsAction;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Service\Supplier\SupplierCreator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Anglické znění zápisu v obchodním rejstříku (#486) je nepovinné: bez něj firma
 * vypadá jako dosud, prázdný text se uloží jako null a delší než sloupec se odmítne.
 */
#[Group('integration')]
final class CommercialRegisterEnSettingsTest extends TestCase
{
    private ContainerInterface $container;
    private \PDO $pdo;
    private SettingsAction $action;
    private ServerRequestInterface $request;
    private int $supplierId;
    private int $userId;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje: test vyžaduje DB.');
        }
        $this->container = Bootstrap::buildContainer();
        $this->pdo = $this->container->get(Connection::class)->pdo();
        $this->action = $this->container->get(SettingsAction::class);
        $this->pdo->beginTransaction();

        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role) VALUES (?, ?, ?, ?)')->execute([
            'cr-en-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'Commercial register test', 'admin',
        ]);
        $this->userId = (int) $this->pdo->lastInsertId();
        $this->supplierId = $this->container->get(SupplierCreator::class)->create([
            'company_name' => 'Syntetická firma s rejstříkem', 'street' => 'Testovací 1',
            'city' => 'Testov', 'zip' => '10000', 'email' => 'rejstrik@example.test',
        ], $this->userId, false);
        $this->request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $this->supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId, 'role' => 'admin'])
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** @return array<string,mixed> */
    private function supplier(): array
    {
        $response = $this->action->getSupplier($this->request, new Response());
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $body */
    private function save(array $body): Response
    {
        /** @var Response $response */
        $response = $this->action->updateSupplier($this->request->withParsedBody($body), new Response());
        return $response;
    }

    public function testEnglishRegisterIsEmptyByDefault(): void
    {
        $supplier = $this->supplier();
        self::assertArrayHasKey('commercial_register_en', $supplier);
        self::assertNull($supplier['commercial_register_en']);
    }

    public function testEnglishRegisterRoundTripsAndBlankIsStoredAsNull(): void
    {
        $saved = $this->save(['commercial_register' => 'Spisová značka C 1', 'commercial_register_en' => '  File No. C 1  ']);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame('File No. C 1', $this->supplier()['commercial_register_en']);
        self::assertSame('Spisová značka C 1', $this->supplier()['commercial_register']);

        $cleared = $this->save(['commercial_register_en' => '   ']);
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getBody());
        self::assertNull($this->supplier()['commercial_register_en']);
    }

    public function testTooLongEnglishRegisterIsValidationError(): void
    {
        $response = $this->save(['commercial_register_en' => str_repeat('x', 256)]);
        self::assertSame(400, $response->getStatusCode());
    }
}
