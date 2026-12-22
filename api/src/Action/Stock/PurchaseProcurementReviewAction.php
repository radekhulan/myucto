<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Stock\PurchaseProcurementReview;
use MyInvoice\Service\Stock\PurchaseProcurementTasks;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PurchaseProcurementReviewAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseProcurementReview $review,
        private readonly PurchaseProcurementTasks $tasks,
    ) {}

    public function get(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, AccessLevel::READ)) return $denied;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $order = $request->getQueryParams()['order_id'] ?? null;
        if ($order !== null && (!is_scalar($order) || !ctype_digit((string) $order) || (int) $order <= 0)) {
            return Json::error($response, 'invalid_procurement_order', 'Vyberte platnou objednávku.', 422);
        }
        try {
            $id = (int) $args['id'];
            $preview = $this->review->preview($supplierId, $id, $order === null ? null : (int) $order);
            if ($preview['enabled']) {
                $preview['tasks'] = $this->tasks->forInvoice($supplierId, $id);
                $preview['buyers'] = RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::WRITE) ? $this->tasks->buyers($supplierId) : [];
            }
            return Json::ok($response, $preview);
        } catch (StockException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }
    }

    public function assign(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, AccessLevel::WRITE)) return $denied;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        if ($userId === null) return Json::sessionRequired($response);
        $body = (array) ($request->getParsedBody() ?? []);
        $item = $body['invoice_item_id'] ?? null;
        $issue = $body['issue_code'] ?? null;
        $buyer = $body['user_id'] ?? null;
        $note = $body['note'] ?? null;
        if (!is_int($item) || $item < 1 || !is_string($issue) || preg_match('/^[a-z_]{1,40}$/D', $issue) !== 1
            || ($buyer !== null && (!is_int($buyer) || $buyer < 1))
            || ($note !== null && (!is_string($note) || mb_strlen($note) > 500))) {
            return Json::error($response, 'invalid_procurement_task', 'Vyberte platnou odchylku a použijte poznámku do 500 znaků.', 422);
        }
        try {
            $id = $this->tasks->assign($supplierId, (int) $args['id'], $item, $issue, $buyer, $note, $userId);
            return Json::ok($response, ['id' => $id]);
        } catch (StockException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }
    }

    public function put(Request $request, Response $response, array $args): Response
    {
        if ($denied = $this->deny($request, $response, AccessLevel::WRITE)) return $denied;
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)) return $err;
        $userId = $this->userId($request);
        if ($userId === null) return Json::sessionRequired($response);
        $body = (array) ($request->getParsedBody() ?? []);
        $item = $body['invoice_item_id'] ?? null;
        $line = $body['order_line_id'] ?? null;
        $service = $body['service_confirmed'] ?? false;
        if (!is_int($item) || $item < 1 || !array_key_exists('order_line_id', $body)
            || ($line !== null && (!is_int($line) || $line < 1)) || !is_bool($service)) {
            return Json::error($response, 'invalid_procurement_line', 'Vyberte platný řádek faktury a objednávky.', 422);
        }
        try {
            $this->review->link($supplierId, (int) $args['id'], $item, $line, $service, $userId);
            return Json::ok($response, ['saved' => true]);
        } catch (StockException $exception) {
            return Json::error($response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus);
        }
    }

    private function deny(Request $request, Response $response, AccessLevel $invoiceLevel): ?Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response);
        if (!$this->requirePermission($request, $response, 'purchase_invoices', $invoiceLevel, $err)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)) return $err;
        return null;
    }
}
