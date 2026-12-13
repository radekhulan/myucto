<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockFifoAccountingService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockFifoAccountingAction
{
    public function __construct(private readonly StockFifoAccountingService $fifo) {}

    public function preview(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, $request->getQueryParams(), false);
    }

    public function activate(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, (array) $request->getParsedBody(), true);
    }

    /** @param array<string,mixed> $input */
    private function handle(Request $request, Response $response, array $input, bool $activate): Response
    {
        if (!RequestAuthorization::actsAsSession($request)
            || !RequestAuthorization::allows($request, 'stock', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE)
            || !RequestAuthorization::allows($request, 'settings.company.write', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'K nastavení účetního FIFO je potřeba plný zápis a oprávnění ke skladu, účetnictví i nastavení firmy.', 403);
        }

        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0) {
            return Json::error($response, 'supplier_required', 'Vyberte firmu.', 400);
        }
        if (array_key_exists('supplier_id', $input)) {
            $requestedSupplier = $input['supplier_id'];
            if ($requestedSupplier !== $supplierId && $requestedSupplier !== (string) $supplierId) {
                return Json::error($response, 'supplier_context_changed', 'Při nastavování účetního FIFO se změnila firma.', 409);
            }
        }

        $effectiveFrom = $input['effective_from'] ?? null;
        if (!is_string($effectiveFrom) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $effectiveFrom) !== 1) {
            return Json::error($response, 'fifo_invalid_date', 'Zadejte datum přechodu na účetní FIFO.', 422);
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveFrom);
        if ($date === false || $date->format('Y-m-d') !== $effectiveFrom) {
            return Json::error($response, 'fifo_invalid_date', 'Zadejte datum přechodu na účetní FIFO.', 422);
        }
        try {
            if (!$activate) {
                return Json::ok($response, $this->fifo->preview($supplierId, $effectiveFrom));
            }
            $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
            return Json::ok($response, $this->fifo->configure($supplierId, $effectiveFrom, (int) ($user['id'] ?? 0) ?: null));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
    }
}
