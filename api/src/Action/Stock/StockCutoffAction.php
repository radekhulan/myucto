<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockAccountingFeatures;
use MyInvoice\Service\Stock\StockCutoffReport;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockCutoffAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(private readonly Connection $db, private readonly StockCutoffReport $report) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $error)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $error)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)
            || !$this->requirePermission($request, $response, 'invoices', AccessLevel::READ, $error)) {
            return $error;
        }
        $date = $request->getQueryParams()['date'] ?? null;
        if (!is_string($date) || !IsoDate::isValid($date)) {
            return Json::error($response, 'validation_failed', 'Zadejte platné rozhodné datum.', 422);
        }
        if (($request->getAttribute('api.versioned') || RequestAuthorization::isBearerAuth($request))
            && !StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'integrations')) {
            return Json::error($response, 'stock_integrations_disabled', 'Povolte účetní údaje skladu v integracích.', 403);
        }
        if (!StockAccountingFeatures::enabled($this->db->pdo(), $supplierId, 'settlements')) {
            return Json::error($response, 'stock_cutoff_unavailable', 'Sestava vyžaduje zapnuté uzávěrkové případy skladu.', 409);
        }
        try {
            return Json::ok($response, $this->report->report($supplierId, $date));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
        }
    }
}
