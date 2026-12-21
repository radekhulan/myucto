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
use MyInvoice\Service\Stock\StockCutoffExport;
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
        $query = $request->getQueryParams();
        $date = $query['date'] ?? null;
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
        $format = $query['format'] ?? 'json';
        $lang = $query['lang'] ?? 'cs';
        $fingerprint = $query['fingerprint'] ?? null;
        $exceptionsPage = filter_var($query['exceptions_page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
        $costsPage = filter_var($query['costs_page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000000]]);
        if (!in_array($format, ['json', 'csv'], true) || !in_array($lang, ['cs', 'en'], true) || $exceptionsPage === false || $costsPage === false
            || ($fingerprint !== null && (!is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1))) {
            return Json::error($response, 'validation_failed', 'Parametry výběru sestavy nejsou platné.', 422);
        }
        try {
            if ($format === 'csv') {
                $csv = (new StockCutoffExport($this->report))->csv($supplierId, $date, $fingerprint, $lang === 'en');
                return $response->withBody($csv)->withHeader('Content-Type', 'text/csv; charset=utf-8')
                    ->withHeader('Content-Disposition', 'attachment; filename="stock-cutoff-' . $date . '.csv"');
            }
            return Json::ok($response, $this->report->report($supplierId, $date, $exceptionsPage, $costsPage, $fingerprint));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
        }
    }
}
