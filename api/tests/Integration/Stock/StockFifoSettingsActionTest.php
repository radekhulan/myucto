<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockFifoSettingsAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockFifoSettingsActionTest extends StockTestCase
{
    public function testActivationUsesCurrentSupplierAndKeepsOpeningBasis(): void
    {
        $supplierId = $this->createSupplier();
        $otherId = $this->createSupplier();
        $date = date('Y-m-d');
        $permissions = ['stock' => AccessLevel::WRITE->value, 'settings.company.write' => AccessLevel::WRITE->value];

        $changedScope = $this->put($supplierId, ['supplier_id' => $otherId, 'effective_from' => $date], $permissions);
        self::assertSame(409, $changedScope->getStatusCode());
        self::assertSame('supplier_context_changed', $this->body($changedScope)['error']['code']);

        $invalid = $this->put($supplierId, ['effective_from' => $date, 'opening_basis' => 'average'], $permissions);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame('fifo_invalid_opening_basis', $this->body($invalid)['error']['code']);

        $payload = ['supplier_id' => $supplierId, 'effective_from' => $date, 'opening_basis' => 'history'];
        $activated = $this->put($supplierId, $payload, $permissions);
        self::assertSame(200, $activated->getStatusCode());
        self::assertSame(['stock_fifo_from' => $date, 'stock_fifo_opening_basis' => 'history'], $this->body($activated));
        self::assertSame(200, $this->put($supplierId, $payload, $permissions)->getStatusCode());

        $different = $this->put($supplierId, ['effective_from' => $date], $permissions);
        self::assertSame(409, $different->getStatusCode());
        self::assertSame('fifo_already_configured', $this->body($different)['error']['code']);

        $stmt = $this->db->pdo()->prepare('SELECT stock_fifo_from FROM supplier WHERE id = ?');
        $stmt->execute([$otherId]);
        self::assertNull($stmt->fetchColumn());
    }

    public function testActivationRequiresBothWritePermissionsAndFullWrite(): void
    {
        $supplierId = $this->createSupplier();
        $payload = ['effective_from' => date('Y-m-d')];
        $stockWrite = ['stock' => AccessLevel::WRITE->value];
        $settingsWrite = ['settings.company.write' => AccessLevel::WRITE->value];

        self::assertSame(403, $this->put($supplierId, $payload, $stockWrite)->getStatusCode());
        self::assertSame(403, $this->put($supplierId, $payload, $settingsWrite)->getStatusCode());
        self::assertSame(403, $this->put($supplierId, $payload, $stockWrite + $settingsWrite, 'bearer')->getStatusCode());
        $activated = $this->put($supplierId, $payload, $stockWrite + $settingsWrite);
        self::assertSame(200, $activated->getStatusCode());
        self::assertSame('book', $this->body($activated)['stock_fifo_opening_basis']);
    }

    private function put(int $supplierId, array $body, array $permissions, string $method = 'session'): ResponseInterface
    {
        $role = new EffectiveRole(1, 'Sklad a nastavení', 'staff', true, $permissions);
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/api/stock/fifo-settings')
            ->withParsedBody($body)
            ->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $method)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplierId);
        return ($this->container->get(StockFifoSettingsAction::class))($request, new Response());
    }

    private function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
