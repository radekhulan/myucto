<?php

declare(strict_types=1);

namespace MyInvoice\Middleware;

use MyInvoice\Http\Json;
use MyInvoice\Http\RequestPath;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Stock\StockInstanceAvailability;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Factory\ResponseFactory;

final class StockInstanceMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Config $config, private readonly ResponseFactory $responses) {}

    public function process(Request $request, Handler $handler): Response
    {
        if ($request->getMethod() !== 'OPTIONS' && !StockInstanceAvailability::allows($this->config)) {
            $path = RequestPath::normalize($request->getUri()->getPath());
            if (StockInstanceAvailability::isModulePath($path)) {
                return Json::error($this->responses->createResponse(404), 'not_found', 'Endpoint nenalezen.', 404);
            }
        }
        return $handler->handle($request);
    }
}
