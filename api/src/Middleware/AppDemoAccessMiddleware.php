<?php

declare(strict_types=1);

namespace MyInvoice\Middleware;

use MyInvoice\Http\Json;
use MyInvoice\Http\RequestPath;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Demo\AppDemoAccess;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Factory\ResponseFactory;

final class AppDemoAccessMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AppDemoAccess $demo,
        private readonly ResponseFactory $responses,
    ) {}

    public function process(Request $request, Handler $handler): Response
    {
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        $method = $request->getMethod();
        if ($userId <= 0 || $userId !== $this->demo->accountId() || $method === 'OPTIONS') {
            return $handler->handle($request);
        }

        $path = RequestPath::normalize($request->getUri()->getPath());
        if ($method === 'POST' && $path === '/api/auth/logout') {
            return $handler->handle($request);
        }
        $host = $request->getUri()->getHost();
        $token = (array) $request->getAttribute(AuthMiddleware::ATTR_API_TOKEN, []);
        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        if (RequestAuthorization::isBearerAuth($request) && (int) ($token['supplier_id'] ?? 0) === $supplierId
            && $this->demo->matchesCompany($host, $supplierId)) {
            if (in_array($method, ['GET', 'HEAD'], true)
                || ($method === 'POST' && $path === '/api/mobile/receipts' && $this->demo->permitsReceipt($host, $supplierId))) {
                return $handler->handle($request);
            }
        }
        return Json::error($this->responses->createResponse(), 'app_demo_read_only', 'Ukázkový účet může vystavit pouze testovací rychlou účtenku.', 403);
    }
}
