<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Middleware\LicenseMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockAccountingMethodSettings;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockAccountingMethodAction
{
    public function __construct(private readonly StockAccountingMethodSettings $settings) {}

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
            return Json::error($response, 'forbidden', 'K nastavení způsobu zásob potřebujete oprávnění ke skladu, účetnictví a nastavení firmy.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::error($response, 'supplier_required', 'Vyberte firmu.', 400);
        }
        if (!in_array($input['supplier_id'] ?? null, [$supplierId, (string) $supplierId], true)) {
            return Json::error($response, 'supplier_context_changed', 'Při nastavování zásob se změnila firma.', 409);
        }
        try {
            if ($access === AccessLevel::READ) {
                if (isset($input['starts_on']) || isset($input['method'])) {
                    if (!RequestAuthorization::canAccessStockAccountingMethod($request, AccessLevel::WRITE)) {
                        return Json::error($response, 'forbidden', 'Kontrola vyžaduje oprávnění ke změně způsobu.', 403);
                    }
                    return Json::ok($response, $this->settings->preview($supplierId,
                        is_string($input['starts_on'] ?? null) ? $input['starts_on'] : '',
                        is_string($input['method'] ?? null) ? $input['method'] : ''));
                }
                return Json::ok($response, $this->settings->state($supplierId));
            }
            if (LicenseMiddleware::state($request)?->hasCommercialFeatures() === false) {
                return Json::error($response, 'license_commercial_feature_unavailable', 'Nastavení způsobu zásob vyžaduje licenci účetnictví.', 403);
            }
            $method = $input['method'] ?? null;
            $date = $input['starts_on'] ?? null;
            $revision = $input['revision'] ?? null;
            if ((array_key_exists('features', $input) && !is_array($input['features']))
                || (isset($input['decision_note']) && !is_string($input['decision_note']))
                || (isset($input['preview_hash']) && !is_string($input['preview_hash']))
                || !is_string($method) || !is_string($date) || !is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1) {
                return Json::error($response, 'stock_method_invalid_input', 'Zvolte způsob účtování zásob a platné datum účinnosti.', 422);
            }
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            return Json::ok($response, $this->settings->configure($supplierId, $date, $method, $revision, (int) $user['id'],
                $input['features'] ?? null, $input['decision_note'] ?? null, $input['preview_hash'] ?? null));
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus, $error->details);
        } catch (\PDOException $error) {
            if (!TransactionFailure::lockConflict($error)) throw $error;
            return Json::error($response, 'stock_method_busy', 'Právě probíhá jiný zápis. Zkuste změnu po jeho dokončení.', 409);
        }
    }
}
