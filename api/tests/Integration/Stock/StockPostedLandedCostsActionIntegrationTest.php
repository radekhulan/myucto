<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockDocumentAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockPostedLandedCostsActionIntegrationTest extends StockTestCase
{
    public function testOnlyAuthorizedCurrentRevisionCanEditPostedReceipt(): void
    {
        $company = $this->createSupplier('double_entry');
        $other = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(StockFifoAccountingService::class)->configure($company, '2099-01-01', $this->userId);
        $receipt = $this->receiveStock($company, $this->warehouse($company), $this->item($company, 'FIFO-LANDED-API'), '10', 100);
        $id = (int) $receipt['id'];
        $costs = [['description' => 'Doprava', 'amount' => 80.4, 'allocation' => 'by_qty']];

        [$status, $initial] = $this->call($company, $id, 'GET');
        self::assertSame(200, $status);
        self::assertTrue($initial['can_update_landed_costs']);
        self::assertSame(0, $initial['landed_costs_revision']);
        self::assertSame([], $initial['landed_costs']);

        $update = ['expected_revision' => 0, 'landed_costs' => $costs];
        [$status, $forbidden] = $this->call($company, $id, 'PUT', $update, AccessLevel::READ);
        self::assertSame(403, $status);
        self::assertSame('fifo_landed_costs_forbidden', $forbidden['error']['code']);
        [$status, $withoutPermission] = $this->call($company, $id, 'GET', accounting: AccessLevel::READ);
        self::assertSame(200, $status);
        self::assertFalse($withoutPermission['can_update_landed_costs']);
        [$status, $invalid] = $this->call($company, $id, 'PUT', ['expected_revision' => '0', 'landed_costs' => $costs]);
        self::assertSame(422, $status);
        self::assertSame('fifo_landed_costs_version_required', $invalid['error']['code']);
        [$status, $outsideCompany] = $this->call($other, $id, 'PUT', $update);
        self::assertSame(404, $status);
        self::assertSame('stock.error.not_found', $outsideCompany['error']['code']);

        [$status, $saved] = $this->call($company, $id, 'PUT', $update);
        self::assertSame(200, $status);
        self::assertSame(1, $saved['landed_costs_revision']);
        self::assertSame('80.40', $saved['landed_costs'][0]['amount']);
        self::assertSame('1080.40', $saved['lines'][0]['value_total']);
        [$status, $stale] = $this->call($company, $id, 'PUT', ['expected_revision' => 0, 'landed_costs' => []]);
        self::assertSame(409, $status);
        self::assertSame('stock.error.stock_document_changed', $stale['error']['code']);
        [, $current] = $this->call($company, $id, 'GET');
        self::assertSame(1, $current['landed_costs_revision']);
        self::assertSame('80.40', $current['landed_costs'][0]['amount']);
    }

    public function testClosedPeriodReportsWhyPostedCostsAreLocked(): void
    {
        $company = $this->createSupplier('double_entry');
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, '2099-01-01', '2099-12-31');
        $this->container->get(StockFifoAccountingService::class)->configure($company, '2099-01-01', $this->userId);
        $receipt = $this->receiveStock($company, $this->warehouse($company), $this->item($company, 'FIFO-LANDED-LOCK'), '10', 100);
        $id = (int) $receipt['id'];

        [, $open] = $this->call($company, $id, 'GET');
        self::assertTrue($open['can_update_landed_costs']);
        self::assertNull($open['landed_costs_locked_reason']);

        $this->db->pdo()->prepare("UPDATE accounting_periods SET status = 'closed' WHERE supplier_id = ?")->execute([$company]);
        [$status, $closed] = $this->call($company, $id, 'GET');
        self::assertSame(200, $status);
        self::assertFalse($closed['can_update_landed_costs']);
        self::assertSame('period_closed', $closed['landed_costs_locked_reason']);
    }

    private function call(int $company, int $id, string $method, array $fields = [], AccessLevel $accounting = AccessLevel::WRITE): array
    {
        $role = new EffectiveRole(1, 'Správce skladu', 'staff', true, [
            'stock' => AccessLevel::WRITE->value,
            'stock.documents.write' => AccessLevel::WRITE->value,
            'accounting' => $accounting->value,
        ]);
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/stock/documents/' . $id)
            ->withParsedBody($fields)->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company);
        $action = $this->container->get(StockDocumentAction::class);
        $args = ['id' => (string) $id];
        $response = $method === 'GET'
            ? $action->get($request, new Response(), $args)
            : $action->updateLandedCosts($request, new Response(), $args);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
