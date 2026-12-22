<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice\Approval;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalDiscussion;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseApprovalDiscussionAction
{
    public function __construct(private readonly PurchaseApprovalDiscussion $discussion) {}

    public function list(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, $args, function (int $supplier, int $invoice, int $actor, bool $writes) use ($request): array {
            $before = filter_var(
                $request->getQueryParams()['before'] ?? PHP_INT_MAX, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]],
            );
            if ($before === false) throw new PurchaseApprovalException('validation_failed', 'Neplatný kurzor interních dotazů.', 422);
            return $this->discussion->list($supplier, $invoice, $actor, $writes, $before,
                RequestAuthorization::allows($request, 'documents.requests', AccessLevel::READ),
                RequestAuthorization::allows($request, 'documents.requests', AccessLevel::WRITE));
        });
    }

    public function change(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, $args, fn (int $supplier, int $invoice, int $actor, bool $writes): array =>
            $this->discussion->change($supplier, $invoice, $actor, $writes, (array) ($request->getParsedBody() ?? []),
                RequestAuthorization::allows($request, 'documents.requests', AccessLevel::READ),
                RequestAuthorization::allows($request, 'documents.requests', AccessLevel::WRITE)));
    }

    private function run(Request $request, Response $response, array $args, callable $operation): Response
    {
        $writes = RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $actor = (int) ($user['id'] ?? 0);
        if (!RequestAuthorization::actsAsSession($request) || RequestAuthorization::isClientType($request) || $actor <= 0
            || (!$writes && !RequestAuthorization::allows($request, 'purchase_invoices.approve', AccessLevel::READ))) {
            return Json::error($response, 'forbidden_permission', 'Interní dotazy nejsou pro tuto roli dostupné.', 403);
        }
        try {
            return Json::ok($response, $operation(SupplierGuard::currentId($request), (int) ($args['id'] ?? 0), $actor, $writes));
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
    }
}
