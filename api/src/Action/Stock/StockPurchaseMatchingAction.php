<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockPurchaseMatchingService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockPurchaseMatchingAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly StockPurchaseMatchingService $matches,
    ) {}

    public function detail(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
            return $err;
        }
        $number = $request->getQueryParams()['receipt_number'] ?? '';
        if (!is_string($number) || mb_strlen($number) > 30) {
            return Json::error($response, 'stock.error.invalid_document', 'Neplatné číslo příjemky.', 422);
        }
        try {
            return Json::ok($response, $this->matches->detail($supplierId, (int) $args['id'], trim($number)));
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        if (!$this->allowMutation($request, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (!\MyInvoice\Http\IsoDate::isValidOptional($body['correction_date'] ?? null)) {
            return Json::error($response, 'stock.error.invalid_document', 'Zkontrolujte datum vypořádání.', 422);
        }
        $quantity = $body['quantity'] ?? '';
        $item = $body['purchase_invoice_item_id'] ?? null;
        $line = $body['stock_document_line_id'] ?? null;
        $requestId = $body['request_id'] ?? null;
        if ((!is_string($quantity) && !is_int($quantity)) || !is_int($item) || !is_int($line)
            || $item <= 0 || $line <= 0 || !is_string($requestId)) {
            return Json::error($response, 'stock.error.invalid_document', 'Vyberte položky faktury a příjemky a zadejte množství.', 422);
        }
        try {
            return Json::ok($response, $this->matches->create(
                $this->currentSupplierId($request), (int) $args['id'], $item, $line, (string) $quantity,
                ($body['correct_price'] ?? false) === true, $requestId, $this->userId($request),
                is_string($body['expected_difference'] ?? null) ? $body['expected_difference'] : null,
                is_string($body['expected_impact'] ?? null) ? $body['expected_impact'] : null,
                ($body['correction_date'] ?? '') === '' ? null : $body['correction_date'],
                is_string($body['partner_evidence'] ?? null) ? $body['partner_evidence'] : null,
            ), 201);
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->allowMutation($request, $response, $err)) {
            return $err;
        }
        $date = ((array) $request->getParsedBody())['correction_date'] ?? null;
        if (!\MyInvoice\Http\IsoDate::isValidOptional($date)) {
            return Json::error($response, 'stock.error.invalid_document', 'Zkontrolujte datum zrušení.', 422);
        }
        try {
            $this->matches->unlink($this->currentSupplierId($request), (int) $args['id'], (int) $args['matchId'], $this->userId($request), $date === '' ? null : $date);
            return Json::ok($response, ['ok' => true]);
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    private function allowMutation(Request $request, Response $response, ?Response &$err): bool
    {
        return $this->guardStockEnabled($this->db, $this->currentSupplierId($request), $response, $err)
            && $this->requirePermission($request, $response, 'stock', AccessLevel::WRITE, $err)
            && $this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)
            && $this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err);
    }

    private function error(Response $response, StockException $e): Response
    {
        return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
    }
}
