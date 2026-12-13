<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Stock;

use MyInvoice\Action\Stock\StockFifoAccountingAction;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\EffectiveRole;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class StockFifoAccountingActionTest extends TestCase
{
    private const PERMISSIONS = [
        'stock' => AccessLevel::WRITE->value,
        'accounting' => AccessLevel::WRITE->value,
        'settings.company.write' => AccessLevel::WRITE->value,
    ];

    public function testBothOperationsRequireFullWriteAndAllThreePermissions(): void
    {
        foreach (['preview', 'activate'] as $operation) {
            $input = ['effective_from' => '2027-07-01', 'supplier_id' => 42];
            foreach (array_keys(self::PERMISSIONS) as $permission) {
                $permissions = self::PERMISSIONS;
                unset($permissions[$permission]);
                self::assertSame(403, $this->request($operation, $input, $permissions)->getStatusCode(), $permission);
            }
            self::assertSame(403, $this->request($operation, $input, self::PERMISSIONS, 'bearer')->getStatusCode());
        }
    }

    public function testBothOperationsRejectAnUnexpectedOrMissingCompany(): void
    {
        foreach (['preview', 'activate'] as $operation) {
            $input = ['effective_from' => '2027-07-01', 'supplier_id' => '43'];
            $mismatch = $this->request($operation, $input);
            self::assertSame(409, $mismatch->getStatusCode());
            self::assertSame('supplier_context_changed', $this->code($mismatch));
            self::assertSame(400, $this->request($operation, $input, company: 0)->getStatusCode());
        }
    }

    public function testInvalidCalendarDatesNeverReachTheAccountingService(): void
    {
        foreach (['preview', 'activate'] as $operation) {
            foreach (['2027-02-29', '2027-07-01' . chr(0), ['2027-07-01'], null] as $input) {
                $result = $this->request($operation, ['supplier_id' => '42', 'effective_from' => $input]);
                self::assertSame(422, $result->getStatusCode());
                self::assertSame('fifo_invalid_date', $this->code($result));
            }
        }
    }

    /** @param array<string,mixed> $input @param array<string,int> $permissions */
    private function request(string $operation, array $input, array $permissions = self::PERMISSIONS, string $method = 'session', int $company = 42): ResponseInterface
    {
        $role = new EffectiveRole(1, 'Sklad, účetnictví a nastavení', 'staff', true, $permissions);
        $request = (new ServerRequestFactory())->createServerRequest($operation === 'preview' ? 'GET' : 'PUT', '/api/stock/fifo-accounting')
            ->withQueryParams($input)
            ->withParsedBody($input)
            ->withAttribute('auth.effective_role', $role)
            ->withAttribute(AuthMiddleware::ATTR_METHOD, $method)
            ->withAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, $company);
        $service = (new \ReflectionClass(StockFifoAccountingService::class))->newInstanceWithoutConstructor();
        return (new StockFifoAccountingAction($service))->{$operation}($request, new Response());
    }

    private function code(ResponseInterface $response): string
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['error']['code'];
    }
}
