<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Procurement\ProcurementException;
use MyInvoice\Service\Procurement\ProcurementMatching;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProcurementMatchingAction
{
    use AccountingActionSupport;

    public function __construct(private readonly ProcurementMatching $matching) {}

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, AccessLevel::READ)) return $denied;
        $search = $request->getQueryParams()['q'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 120) {
            return Json::error($response, 'invalid_procurement_search', 'Použijte hledaný výraz do 120 znaků.', 422);
        }
        try {
            return Json::ok($response, $this->matching->preview($this->currentSupplierId($request), (int) $args['id'], trim($search), $this->userId($request)));
        } catch (ProcurementException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
    }

    public function put(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, AccessLevel::WRITE)) return $denied;
        $actor = $this->userId($request);
        if ($actor === null) return Json::sessionRequired($response);
        $body = (array) ($request->getParsedBody() ?? []);
        $allocations = $body['allocations'] ?? null;
        $version = $body['version'] ?? null;
        $references = $body['references'] ?? null;
        if (!is_array($allocations) || !is_string($version) || preg_match('/^[0-9a-f]{64}$/D', $version) !== 1
            || ($references !== null && !is_array($references))) {
            return Json::error($response, 'invalid_allocations', 'Ověřte aktuální verzi faktury a přiřazení.', 422);
        }
        try {
            $supplierId = $this->currentSupplierId($request);
            $invoiceId = (int) $args['id'];
            $this->matching->assign($supplierId, $invoiceId, $actor, $allocations, $version, $references);
            return Json::ok($response, $this->matching->preview($supplierId, $invoiceId, submitter: $actor));
        } catch (ProcurementException|DimensionException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
    }

    private function deny(Request $request, Response $response, AccessLevel $access): ?Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response);
        if (RequestAuthorization::isClientType($request)) return Json::error($response, 'forbidden_permission', 'Párování nákupů není dostupné.', 403);
        return $this->requirePermission($request, $response, 'purchase_invoices', $access, $error) ? null : $error;
    }
}
