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
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Volba „Datum zápisu přijatého dokladu" (migrace 2459) v Nastavení firmy: výchozí DUZP,
 * uloží se a vrátí, neznámou hodnotu API odmítne.
 */
#[Group('integration')]
final class PurchaseEntryDateBasisSettingsTest extends TestCase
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
            'entry-basis-' . bin2hex(random_bytes(6)) . '@example.test',
            password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT), 'Entry basis test', 'admin',
        ]);
        $userId = (int) $this->pdo->lastInsertId();
        $supplierId = $container->get(SupplierCreator::class)->create([
            'company_name' => 'Syntetická firma zápisu', 'street' => 'Testovací 1',
            'city' => 'Testov', 'zip' => '10000', 'email' => 'zapis@example.test',
        ], $userId, false);
        $this->request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/settings/supplier')
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $userId, 'role' => 'admin'])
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

    public function testDefaultIsTaxDateAndSettingRoundTrips(): void
    {
        self::assertSame('tax_date', $this->supplier()['purchase_entry_date_basis'] ?? null);

        $response = $this->action->updateSupplier($this->request->withParsedBody(['purchase_entry_date_basis' => 'received']), new Response());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('received', $this->supplier()['purchase_entry_date_basis'] ?? null);
    }

    public function testUnknownValueIsRejected(): void
    {
        $response = $this->action->updateSupplier($this->request->withParsedBody(['purchase_entry_date_basis' => 'payment']), new Response());

        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('tax_date', $this->supplier()['purchase_entry_date_basis'] ?? null);
    }
}
