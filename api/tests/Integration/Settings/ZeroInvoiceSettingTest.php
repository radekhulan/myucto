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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/** Volba firmy „Povolit nulovou fakturu" (migrace 2541). Bez zapnutí se nic nemění. */
#[Group('integration')]
final class ZeroInvoiceSettingTest extends TestCase
{
    private \PDO $pdo;
    private SettingsAction $action;
    private ServerRequestInterface $request;

    protected function setUp(): void
    {
        if (!is_file(dirname(__DIR__, 4) . '/cfg.php')) {
            $this->markTestSkipped('cfg.php neexistuje: test vyžaduje DB.');
        }
        $container = Bootstrap::buildContainer();
        $this->pdo = $container->get(Connection::class)->pdo();
        $this->action = $container->get(SettingsAction::class);
        $this->pdo->beginTransaction();

        $this->pdo->prepare('INSERT INTO users (email, password_hash, name, role) VALUES (?, ?, ?, ?)')->execute([
            'zero-setting-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'Zero invoice setting test', 'admin',
        ]);
        $userId = (int) $this->pdo->lastInsertId();
        $supplierId = $container->get(SupplierCreator::class)->create([
            'company_name' => 'Syntetická firma', 'street' => 'Testovací 1',
            'city' => 'Testov', 'zip' => '10000', 'email' => 'firma@example.test',
        ], $userId, false);
        $this->request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId, 'role' => 'admin']);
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
    private function save(array $body): ResponseInterface
    {
        return $this->action->updateSupplier($this->request->withParsedBody($body), new Response());
    }

    public function testSwitchIsOffByDefaultAndRoundTrips(): void
    {
        self::assertFalse($this->supplier()['allow_zero_invoices']);

        self::assertSame(200, $this->save(['allow_zero_invoices' => true])->getStatusCode());
        self::assertTrue($this->supplier()['allow_zero_invoices']);

        self::assertSame(400, $this->save(['allow_zero_invoices' => 'false'])->getStatusCode());
        self::assertTrue($this->supplier()['allow_zero_invoices']);

        self::assertSame(200, $this->save(['allow_zero_invoices' => false])->getStatusCode());
        self::assertFalse($this->supplier()['allow_zero_invoices']);
    }
}
