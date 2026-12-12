<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Middleware;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Middleware\StockInstanceMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class StockInstanceMiddlewareTest extends TestCase
{
    public function testMyeetHidesStockRoutesAndKeepsEetReceiptsAvailable(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::exactly(2))->method('handle')->willReturn((new ResponseFactory())->createResponse(204));
        $responses = new ResponseFactory();
        $requests = new ServerRequestFactory();
        $middleware = new StockInstanceMiddleware(new Config([
            'app' => ['url' => 'https://eet.myucto.online/'],
            'myeet' => ['stock_disabled' => false],
        ]), $responses);

        foreach ([
            '/api/stock/items',
            '/api/catalog/changes',
            '/api/eshop/price-levels',
            '/api/public/shoptet/feed/example',
            '/api/invoices/31/source-receipts',
            '/api/purchase-invoices/7/stock-receipt',
        ] as $path) {
            self::assertSame(404, $middleware->process($requests->createServerRequest('GET', $path), $handler)->getStatusCode());
        }
        self::assertSame(204, $middleware->process($requests->createServerRequest('POST', '/api/mobile/receipts'), $handler)->getStatusCode());
        self::assertSame(204, $middleware->process($requests->createServerRequest('OPTIONS', '/api/stock/items'), $handler)->getStatusCode());
    }

    public function testStandardInstanceKeepsStockRoutes(): void
    {
        $responses = new ResponseFactory();
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->willReturn($responses->createResponse(204));
        $middleware = new StockInstanceMiddleware(new Config(['app' => ['url' => 'https://ucto.local/']]), $responses);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/stock/items');

        self::assertSame(204, $middleware->process($request, $handler)->getStatusCode());
    }
}
