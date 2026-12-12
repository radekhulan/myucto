<?php

declare(strict_types=1);

namespace MyInvoice\Middleware;

use MyInvoice\Http\Json;
use MyInvoice\Http\RequestPath;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\Payroll\PayrollInstanceAvailability;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Factory\ResponseFactory;

final class PayrollInstanceMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Config $config, private readonly ResponseFactory $responses) {}

    public function process(Request $request, Handler $handler): Response
    {
        if (PayrollInstanceAvailability::allows($this->config)) {
            return $handler->handle($request);
        }
        $path = RequestPath::normalize($request->getUri()->getPath());
        if ($request->getMethod() !== 'OPTIONS' && (CommercialFeatureAccess::restrictsPayrollPath($path)
            || preg_match('#^/api/(?:accounting/(?:reports/payroll-sheet|payroll-posting-imports)|public/payroll-document|admin/diagnostics/payroll-archive|license/payroll)(?:/|$)#D', $path) === 1)) {
            return Json::error($this->responses->createResponse(404), 'not_found', 'Endpoint nenalezen.', 404);
        }
        return $handler->handle($request->withAttribute(PayrollInstanceAvailability::REQUEST_ATTRIBUTE, false));
    }
}
