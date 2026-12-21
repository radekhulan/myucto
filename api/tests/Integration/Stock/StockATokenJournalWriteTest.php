<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Integration\Stock;

use MyInvoice\Action\Stock\StockDocumentAction;
use MyInvoice\Action\Stock\StockTaxAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Accounting\ChartOfAccountsSeeder;
use PHPUnit\Framework\Attributes\Group;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

#[Group('integration')]
final class StockATokenJournalWriteTest extends StockTestCase
{
    private const START = '2099-01-01';

    public function testTokenPostsAndReversesADocumentOnlyWithIntegrationsOptIn(): void
    {
        $supplier = $this->company(true);
        $warehouse = $this->warehouse($supplier);
        $item = $this->item($supplier, 'TOKEN-A');
        $draft = $this->draft($supplier, $warehouse, $item);

        [$status, $body] = $this->call($supplier, (int) $draft['id'], 'post', 'token');
        self::assertSame(403, $status);
        self::assertSame('token_write_forbidden', $body['error']['code']);
        self::assertSame('draft', $this->docsRepo->find($supplier, (int) $draft['id'])['status']);

        [$status, $posted] = $this->call($supplier, (int) $draft['id'], 'post', 'session');
        self::assertSame(200, $status);
        self::assertNotNull($posted['journal_entry_id']);

        [$status, $body] = $this->call($supplier, (int) $draft['id'], 'reverse', 'token');
        self::assertSame(403, $status);
        self::assertSame('token_write_forbidden', $body['error']['code']);
        self::assertSame('posted', $this->docsRepo->find($supplier, (int) $draft['id'])['status']);

        $this->db->pdo()->prepare('UPDATE supplier SET stock_a_integrations = 1 WHERE id = ?')->execute([$supplier]);
        $second = $this->draft($supplier, $warehouse, $item);
        [$status, $viaToken] = $this->call($supplier, (int) $second['id'], 'post', 'token');
        self::assertSame(200, $status);
        self::assertNotNull($viaToken['journal_entry_id']);
    }

    public function testTokenStillPostsMethodBDocuments(): void
    {
        $supplier = $this->company(false);
        $warehouse = $this->warehouse($supplier);
        $draft = $this->draft($supplier, $warehouse, $this->item($supplier, 'TOKEN-B'));

        [$status, $posted] = $this->call($supplier, (int) $draft['id'], 'post', 'token');
        self::assertSame(200, $status);
        self::assertSame('posted', $posted['status']);
        self::assertNull($posted['journal_entry_id']);
    }

    public function testAllowancePostingRequiresJournalPostPermission(): void
    {
        $supplier = $this->company(true);
        $role = new EffectiveRole(1, 'Skladník s účetnictvím', 'staff', true, [
            'stock' => AccessLevel::WRITE->value,
            'accounting' => AccessLevel::WRITE->value,
        ]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stock/tax/allowances')
            ->withParsedBody(['supplier_id' => $supplier, 'kind' => 'create'])
            ->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier);
        $response = $this->container->get(StockTaxAction::class)->approveAllowance($request, new Response());
        self::assertSame(403, $response->getStatusCode());
        $before = (int) $this->db->pdo()->query("SELECT COUNT(*) FROM journal_entries WHERE source_type = 'stock_tax' AND supplier_id = " . $supplier)->fetchColumn();
        self::assertSame(0, $before);
    }

    public function testSection77ApprovalRequiresJournalPostPermission(): void
    {
        $supplier = $this->company(true);
        $role = new EffectiveRole(1, 'Skladník s účetnictvím', 'staff', true, [
            'stock' => AccessLevel::WRITE->value,
            'accounting' => AccessLevel::WRITE->value,
        ]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stock/tax/documents/1/approve')
            ->withParsedBody(['supplier_id' => $supplier, 'vat_treatment' => 'section77'])
            ->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, 'session')
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier);
        $response = $this->container->get(StockTaxAction::class)->approve($request, new Response(), ['id' => '1']);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('forbidden', json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    private function company(bool $a): int
    {
        $supplier = $this->createSupplier('double_entry');
        $pdo = $this->db->pdo();
        $pdo->prepare("UPDATE supplier SET accounting_enabled = 1, stock_method = ? WHERE id = ?")
            ->execute([$a ? 'A' : 'B', $supplier]);
        $this->container->get(AccountingPeriodRepository::class)->create($supplier, 2099, self::START, '2099-12-31');
        $this->container->get(ChartOfAccountsSeeder::class)->seedForSupplier($supplier, self::START);
        if ($a) {
            $pdo->prepare("INSERT INTO stock_accounting_methods(supplier_id, starts_on, method) VALUES (?, ?, 'A')")
                ->execute([$supplier, self::START]);
        }
        return $supplier;
    }

    private function draft(int $supplier, int $warehouse, int $item): array
    {
        return $this->documents->create($supplier, [
            'doc_type' => 'receipt', 'warehouse_id' => $warehouse, 'doc_date' => '2099-01-10',
            'description' => 'Příjem přes API', 'lines' => [['stock_item_id' => $item, 'qty' => '2', 'unit_cost' => '150']],
        ], $this->userId);
    }

    private function call(int $supplier, int $id, string $operation, string $auth): array
    {
        $role = new EffectiveRole(1, 'Správce skladu', 'staff', true, [
            'stock' => AccessLevel::WRITE->value,
            'stock.documents.write' => AccessLevel::WRITE->value,
            'stock.items.write' => AccessLevel::WRITE->value,
            'accounting' => AccessLevel::WRITE->value,
        ]);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/stock/documents/' . $id . '/' . $operation)
            ->withParsedBody($operation === 'reverse' ? ['reason' => 'Chybný příjem'] : [])
            ->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $auth)
            ->withAttribute(AuthMiddleware::ATTR_USER, ['id' => $this->userId])
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $supplier);
        $action = $this->container->get(StockDocumentAction::class);
        $response = $action->{$operation}($request, new Response(), ['id' => (string) $id]);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    }
}
