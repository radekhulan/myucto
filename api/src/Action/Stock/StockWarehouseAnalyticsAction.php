<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockWarehouseAnalytics;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockWarehouseAnalyticsAction
{
    public function __construct(private readonly StockWarehouseAnalytics $analytics) {}

    public function show(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, $request->getQueryParams(), AccessLevel::READ);
    }

    public function update(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, (array) $request->getParsedBody(), AccessLevel::WRITE);
    }

    private function handle(Request $request, Response $response, array $input, AccessLevel $access): Response
    {
        if (!RequestAuthorization::canAccessStockAccountingMethod($request, $access)) {
            return Json::error($response, 'forbidden', 'Nastavení vyžaduje oprávnění ke skladu a účetnictví.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0 || !in_array($input['supplier_id'] ?? null, [$supplierId, (string) $supplierId], true)) {
            return Json::error($response, 'supplier_context_changed', 'Při práci s analytikou se změnila firma.', 409);
        }
        $date = $input['date'] ?? date('Y-m-d');
        if (!is_string($date)) {
            return Json::error($response, 'stock_analytics_invalid', 'Zadejte datum účinnosti.', 422);
        }
        try {
            if ($access === AccessLevel::READ) {
                return Json::ok($response, $this->analytics->state($supplierId, $date));
            }
            if (LicenseMiddleware::state($request)?->hasCommercialFeatures() === false) {
                return Json::error($response, 'license_commercial_feature_unavailable', 'Nastavení vyžaduje licenci účetnictví.', 403);
            }
            $rows = $input['assignments'] ?? null;
            $revision = $input['revision'] ?? null;
            $previewTransfer = $input['preview_transfer'] ?? false;
            $transferOpening = $input['transfer_opening'] ?? false;
            $transferHash = $input['preview_hash'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > 3000 || !is_string($revision)) {
                return Json::error($response, 'stock_analytics_invalid', 'Neplatný seznam skladových analytik.', 422);
            }
            if (!is_bool($previewTransfer) || !is_bool($transferOpening) || ($previewTransfer && $transferOpening)
                || ($transferOpening && (!is_string($transferHash) || preg_match('/^[0-9a-f]{64}$/D', $transferHash) !== 1))
                || (!$transferOpening && $transferHash !== null)) {
                return Json::error($response, 'stock_analytics_invalid', 'Potvrďte platný náhled převodu.', 422);
            }
            if (($previewTransfer || $transferOpening) && !RequestAuthorization::allows($request, 'accounting.journal.post', AccessLevel::WRITE)) {
                return Json::error($response, 'stock_analytics_transfer_forbidden', 'Převod vyžaduje oprávnění zaúčtovat doklad.', 403);
            }
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            return Json::ok($response, $this->analytics->configure($supplierId, $date, $rows, (int) $user['id'], $revision, $transferHash, $previewTransfer));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->details);
        }
    }
}
