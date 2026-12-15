<?php

declare(strict_types=1);

namespace MyInvoice\Action\Mobile;

use MyInvoice\Action\Stock\GuardsStockEnabled;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\PosWeightedBarcodes;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PosWeightedBarcodesAction
{
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly PosWeightedBarcodes $barcodes,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        return $this->run($request, $response, fn (int $supplierId): array =>
            $this->barcodes->list($supplierId, (int) ($request->getQueryParams()['page'] ?? 1)));
    }

    public function add(Request $request, Response $response): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($request): array {
            $body = (array) $request->getParsedBody();
            $this->barcodes->add($supplierId, $body['prefix'] ?? null, $body['plu'] ?? null,
                $body['sku'] ?? null, $body['verify_weight_digit'] ?? true);
            return ['ok' => true];
        }, 201);
    }

    public function remove(Request $request, Response $response, array $args): Response
    {
        return $this->run($request, $response, function (int $supplierId) use ($args): array {
            $this->barcodes->remove($supplierId, $args['prefix'], $args['plu']);
            return ['ok' => true];
        });
    }

    private function run(Request $request, Response $response, callable $operation, int $status = 200): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId <= 0 || !RequestAuthorization::canUsePosSession($request)
            || !RequestAuthorization::allows($request, 'stock', AccessLevel::READ)
            || !RequestAuthorization::allows($request, 'stock.items.write', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'K nastavení vážených kódů nemáte oprávnění.', 403);
        }
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $error)) {
            return $error;
        }
        try {
            return Json::ok($response, $operation($supplierId), $status);
        } catch (StockException $error) {
            return Json::error($response, $error->errorCode, $error->getMessage(), $error->httpStatus);
        }
    }
}
