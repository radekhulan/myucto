<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockFifoSettingsAction
{
    public function __construct(private readonly StockFifoService $fifo) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)
            || !RequestAuthorization::allows($request, 'stock', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Pro nastavení FIFO je potřeba plný zápis a oprávnění měnit nastavení firmy i skladu.', 403);
        }

        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::error($response, 'supplier_required', 'Vyberte firmu.', 400);
        }
        $body = (array) $request->getParsedBody();
        if (array_key_exists('supplier_id', $body) && $body['supplier_id'] !== $supplierId) {
            return Json::error($response, 'supplier_context_changed', 'Při nastavování FIFO se změnila firma.', 409);
        }
        $effectiveFrom = $body['effective_from'] ?? null;
        if (!is_string($effectiveFrom)) {
            return Json::error($response, 'fifo_invalid_date', 'Zadejte datum spuštění FIFO.', 422);
        }
        $openingBasis = array_key_exists('opening_basis', $body) ? $body['opening_basis'] : 'book';
        if (!in_array($openingBasis, ['book', 'history'], true)) {
            return Json::error($response, 'fifo_invalid_opening_basis', 'Zvolte způsob převzetí počátečních zásob.', 422);
        }
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        try {
            $this->fifo->configure($supplierId, $effectiveFrom, (int) ($user['id'] ?? 0) ?: null, $openingBasis);
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
        return Json::ok($response, ['stock_fifo_from' => $effectiveFrom, 'stock_fifo_opening_basis' => $openingBasis]);
    }
}
