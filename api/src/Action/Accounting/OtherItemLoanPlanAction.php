<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use MyInvoice\Http\Json;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Accounting\OtherItemException;
use MyInvoice\Service\Accounting\OtherItemLoanPlanService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class OtherItemLoanPlanAction
{
    use AccountingActionSupport;

    public function __construct(private readonly OtherItemLoanPlanService $service) {}

    public function import(Request $request, Response $response): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::WRITE, $err)) return $err;
        if (!$this->requirePermission($request, $response, 'documents', AccessLevel::READ, $err)) return $err;
        try {
            return Json::ok($response, $this->service->import($this->currentSupplierId($request),
                (array) ($request->getParsedBody() ?? []), $this->userId($request)));
        } catch (OtherItemException $error) {
            return $this->planError($response, $error);
        }
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'other_items', AccessLevel::READ, $err)) return $err;
        if (!$this->requirePermission($request, $response, 'documents', AccessLevel::READ, $err)) return $err;
        try {
            return Json::ok($response, $this->service->get($this->currentSupplierId($request), (int) $args['id']));
        } catch (OtherItemException $error) {
            return $this->planError($response, $error);
        }
    }

    private function planError(Response $response, OtherItemException $error): Response
    {
        $details = $error->field !== null ? ['field' => $error->field] + $error->details : $error->details;
        return Json::error($response, 'other_items.error.' . $error->errorCode,
            $error->getMessage(), $error->httpStatus, $details);
    }
}
