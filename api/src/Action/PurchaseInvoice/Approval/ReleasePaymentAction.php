<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ReleasePaymentAction
{
    public function __construct(private readonly PurchaseInvoiceApprovalService $service) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response);
        if (RequestAuthorization::isClientType($request)
            || !RequestAuthorization::allows($request, 'purchase_invoices.payment_orders', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) {
            return Json::error($response, 'forbidden_permission', 'Nemáte oprávnění uvolnit úhradu.', 403);
        }
        try {
            return Json::ok($response, $this->service->changePaymentRelease(
                SupplierGuard::currentId($request), (int) $args['id'],
                (int) ($request->getAttribute(AuthMiddleware::ATTR_USER)['id'] ?? 0),
                (array) $request->getParsedBody(),
            ));
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
    }
}
