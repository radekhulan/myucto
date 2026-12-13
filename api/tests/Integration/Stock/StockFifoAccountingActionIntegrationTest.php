<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockFifoAccountingAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockFifoAccountingActionIntegrationTest extends StockTestCase
{
    public function testPreviewAndActivationAreTenantScopedAndAgreeOnImpact(): void
    {
        $company = $this->createSupplier('double_entry');
        $other = $this->createSupplier('double_entry');
        $period = '2099-07-01';
        $warehouse = $this->warehouse($company);
        $item = $this->item($company, 'ACCOUNTING-FIFO-API');
        $this->container->get(AccountingPeriodRepository::class)->create($company, 2099, $period, '2100-06-30');
        $this->receiveStock($company, $warehouse, $item, '10', 100, '2099-07-10');
        $this->receiveStock($company, $warehouse, $item, '10', 140, '2099-07-11');
        $draft = $this->documents->create($company, [
            'doc_type' => 'issue', 'origin' => 'manual', 'warehouse_id' => $warehouse, 'doc_date' => '2099-07-12',
            'description' => 'Test náhledu FIFO', 'lines' => [['stock_item_id' => $item, 'qty' => '12', 'unit_cost' => '200']],
        ], $this->userId);
        $issue = $this->documents->post($company, (int) $draft['id'], $this->userId);
        self::assertSame('1440.00', $issue['lines'][0]['value_total']);
        $input = ['supplier_id' => $company, 'effective_from' => $period];
        [$status, $preview] = $this->call($company, 'GET', $input);
        self::assertSame(200, $status);
        self::assertSame(null, $preview['stock_fifo_accounting_from']);
        self::assertTrue($preview['can_activate']);
        self::assertSame('960.00', $preview['valuation_before_czk']);
        self::assertSame('1120.00', $preview['valuation_after_czk']);
        self::assertSame('160.00', $preview['valuation_difference_czk']);
        self::assertSame(1, $preview['affected_lines']);
        self::assertSame('1440.00', $this->docsRepo->lines($company, (int) $issue['id'])[0]['value_total']);
        [$status, $mismatch] = $this->call($other, 'PUT', $input);
        self::assertSame(409, $status);
        self::assertSame('supplier_context_changed', $mismatch['error']['code']);
        [$status, $setting] = $this->call($company, 'PUT', $input);
        self::assertSame(200, $status);
        self::assertSame($period, $setting['stock_fifo_accounting_from']);
        self::assertFalse($setting['can_activate']);
        self::assertSame('1280.00', $this->docsRepo->lines($company, (int) $issue['id'])[0]['value_total']);
        [$status, $otherPreview] = $this->call($other, 'GET', ['supplier_id' => $other, 'effective_from' => $period]);
        self::assertSame(200, $status);
        self::assertNull($otherPreview['stock_fifo_accounting_from']);
        self::assertFalse($otherPreview['can_activate']);
        self::assertArrayNotHasKey('valuation_after_czk', $otherPreview);
        self::assertContains('period_start_required', array_column($otherPreview['blockers'], 'code'));
    }

    /** @param array<string,mixed> $fields @return array{int,array} */
    private function call(int $company, string $method, array $fields): array
    {
        $write = AccessLevel::WRITE->value;
        $role = new EffectiveRole(1, 'Komplexní správce', 'staff', true, ['stock' => $write, 'accounting' => $write, 'settings.company.write' => $write]);
        $request = (new ServerRequestFactory())->createServerRequest($method, '/api/stock/fifo-accounting')
            ->withQueryParams($fields)->withParsedBody($fields)->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company);
        $action = $this->container->get(StockFifoAccountingAction::class);
        $response = $method === 'GET' ? $action->preview($request, new Response()) : $action->activate($request, new Response());
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
