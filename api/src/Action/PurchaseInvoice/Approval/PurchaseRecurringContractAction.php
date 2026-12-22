<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseRecurringContract;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseRecurringContractAction
{
    public const MANAGE_PERMISSION = 'purchase_invoices.recurring_contracts';

    public function __construct(private readonly PurchaseRecurringContract $contracts) {}

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response)) return $denied;
        try {
            $data = $this->contracts->read(SupplierGuard::currentId($request), (int) $args['id']);
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        return Json::ok($response, $data + ['can_manage' => $this->canManage($request)]);
    }

    public function savePolicy(Request $request, Response $response, array $args): Response
    {
        return $this->mutate($request, $response, $args, 'savePolicy');
    }

    public function state(Request $request, Response $response, array $args): Response
    {
        return $this->mutate($request, $response, $args, 'state');
    }

    public function assignment(Request $request, Response $response, array $args): Response
    {
        return $this->mutate($request, $response, $args, 'assignment');
    }

    public function exception(Request $request, Response $response, array $args): Response
    {
        return $this->mutate($request, $response, $args, 'exception');
    }

    private function mutate(Request $request, Response $response, array $args, string $operation): Response
    {
        if ($denied = $this->deny($request, $response, true)) return $denied;
        $supplierId = SupplierGuard::currentId($request);
        $invoiceId = (int) $args['id'];
        $user = $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $actorId = (int) ($user['id'] ?? 0);
        if ($actorId < 1) return Json::sessionRequired($response);
        $body = (array) ($request->getParsedBody() ?? []);
        try {
            $data = match ($operation) {
                'savePolicy' => $this->contracts->savePolicy($supplierId, $invoiceId, $actorId, $body),
                'state' => $this->contracts->state($supplierId, $invoiceId, (int) $args['policyId'], $actorId, $body),
                'assignment' => $this->contracts->assign($supplierId, $invoiceId, $actorId, $body),
                'exception' => $this->contracts->exception($supplierId, $invoiceId, $actorId, $body),
            };
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        return Json::ok($response, $data + ['can_manage' => true]);
    }

    private function canManage(Request $request): bool
    {
        return RequestAuthorization::allows($request, self::MANAGE_PERMISSION, AccessLevel::WRITE);
    }

    private function deny(Request $request, Response $response, bool $write = false): ?Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response);
        if (SupplierGuard::currentId($request) <= 0 || RequestAuthorization::isClientType($request) || !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)
            || ($write && !$this->canManage($request))) {
            return Json::error($response, 'forbidden_permission', 'Ke smluvní kontrole nemáte potřebné oprávnění.', 403);
        }
        return null;
    }
}
