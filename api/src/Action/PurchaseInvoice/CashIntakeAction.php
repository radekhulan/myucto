<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalException;
use MyInvoice\Service\PurchaseInvoice\CashIntakeService;
use MyInvoice\Service\PurchaseInvoice\CashIntakeSettings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CashIntakeAction
{
    use AccountingActionSupport;

    public function __construct(
        private readonly CashIntakeSettings $settings,
        private readonly CashIntakeService $service,
        private readonly CommercialFeatureAccess $features,
    ) {}

    public function settings(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request) || RequestAuthorization::isClientType($request) || !$this->userId($request)) {
            return Json::sessionRequired($response);
        }
        $sid = $this->currentSupplierId($request);
        if ($request->getMethod() === 'GET') return Json::ok($response, $this->settings->get($sid));
        if (!$this->requirePermission($request, $response, 'settings.company.write', AccessLevel::WRITE, $err)) return $err;
        try {
            return Json::ok($response, $this->settings->save($sid, (int) $this->userId($request), (array) $request->getParsedBody()));
        } catch (\Throwable $e) {
            return $this->mapCashError($response, $e);
        }
    }

    public function preview(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, false);
    }

    public function process(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, true);
    }

    private function handle(Request $request, Response $response, bool $write): Response
    {
        $uid = $this->userId($request);
        if (!$uid || !RequestAuthorization::actsAsSession($request) || RequestAuthorization::isClientType($request)) {
            return Json::sessionRequired($response);
        }
        if (!$this->requireCashDocumentWrite($request, $response, $err)
            || !$this->requirePermission($request, $response, 'cash', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::WRITE, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices.transition', AccessLevel::WRITE, $err)) {
            return $err;
        }
        $sid = $this->currentSupplierId($request);
        $input = (array) $request->getParsedBody();
        if (!empty($input['automatic']) && !$this->features->isAvailable()) {
            return Json::error($response, 'forbidden', 'Automatické vystavení vyžaduje aktivní licenci.', 403);
        }
        $attach = RequestAuthorization::allows($request, 'documents')
            && RequestAuthorization::allows($request, 'documents.upload', AccessLevel::WRITE)
            && RequestAuthorization::allows($request, 'documents.move', AccessLevel::WRITE);
        try {
            $result = $write ? $this->service->process($sid, $uid, $input, $attach)
                : $this->service->preview($sid, $input, $attach);
            return Json::ok($response, $result);
        } catch (PurchaseApprovalException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        } catch (\Throwable $e) {
            return $this->mapCashError($response, $e);
        }
    }
}
