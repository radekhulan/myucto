<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Http\SessionOnlyAccountingAct;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Stock\StockException;
use MyInvoice\Service\Stock\StockReturnMatchingService;
use MyInvoice\Service\Stock\StockPriceCreditService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockReturnMatchingAction
{
    use AccountingActionSupport;
    use GuardsStockEnabled;

    public function __construct(private readonly Connection $db, private readonly StockReturnMatchingService $matches,
        private readonly StockPriceCreditService $prices) {}

    public function detail(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
            return $err;
        }
        $number = $request->getQueryParams()['return_number'] ?? '';
        if (!is_string($number) || mb_strlen($number) > 30) {
            return Json::error($response, 'stock.error.invalid_document', 'Neplatné číslo vratky.', 422);
        }
        return Json::ok($response, $this->matches->detail($supplierId, (int) $args['id'], trim($number)));
    }

    public function priceDetail(Request $request, Response $response, array $args): Response
    {
        $supplierId = $this->currentSupplierId($request);
        if (!$this->guardStockEnabled($this->db, $supplierId, $response, $err)
            || !$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)) {
            return $err;
        }
        $ids = $request->getQueryParams()['purchase_ids'] ?? '';
        if (!is_string($ids) || ($ids !== '' && !preg_match('/^\d{1,18}(,\d{1,18}){0,49}$/D', $ids))) {
            return Json::error($response, 'stock.error.invalid_document', 'Zkontrolujte výběr původních faktur.', 422);
        }
        try {
            return Json::ok($response, $this->prices->detail($supplierId, (int) $args['id'],
                $ids === '' ? [] : array_map('intval', explode(',', $ids))));
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    public function priceSettle(Request $request, Response $response, array $args): Response
    {
        if (!$this->allowMutation($request, $response, $err)) {
            return $err;
        }
        $supplierId = $this->currentSupplierId($request);
        $data = (array) ($request->getParsedBody() ?? []);
        try {
            $result = match ($args['operation']) {
                'reverse' => $this->prices->reverse($supplierId, (int) $args['id'],
                    is_string($data['request_id'] ?? null) ? $data['request_id'] : '',
                    is_string($data['entry_date'] ?? null) ? $data['entry_date'] : '', $this->userId($request)),
                'preview', 'confirm' => $this->prices->settle($supplierId, (int) $args['id'], $data, $this->userId($request), $args['operation'] === 'confirm'),
            };
            return Json::ok($response, $result);
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    public function preview(Request $request, Response $response, array $args): Response
    {
        return $this->settle($request, $response, (int) $args['id'], false);
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        return $this->settle($request, $response, (int) $args['id'], true);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->allowMutation($request, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        if (!is_string($body['entry_date'] ?? null)) {
            return Json::error($response, 'stock.error.invalid_document', 'Zadejte datum storna vypořádání.', 422);
        }
        try {
            return Json::ok($response, $this->matches->unlink(
                $this->currentSupplierId($request), (int) $args['id'], (int) $args['matchId'], $body['entry_date'], $this->userId($request),
            ));
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    private function settle(Request $request, Response $response, int $invoiceId, bool $post): Response
    {
        if (!$this->allowMutation($request, $response, $err)) {
            return $err;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $partnerEvidence = is_string($body['partner_evidence'] ?? null) ? $body['partner_evidence'] : null;
        $item = $body['purchase_invoice_item_id'] ?? null;
        $line = $body['stock_document_line_id'] ?? null;
        $quantity = $body['quantity'] ?? null;
        $date = $body['entry_date'] ?? null;
        if (!is_int($item) || $item <= 0 || !is_int($line) || $line <= 0 || (!is_string($quantity) && !is_int($quantity))
            || !is_string($date) || ($post && (!is_string($body['preview_hash'] ?? null) || !is_string($body['request_id'] ?? null)))) {
            return Json::error($response, 'stock.error.invalid_document', 'Vyberte položky dobropisu a vratky. Zadejte množství a datum vypořádání.', 422);
        }
        $supplierId = $this->currentSupplierId($request);
        try {
            return $post
                ? Json::ok($response, $this->matches->create(
                    $supplierId, $invoiceId, $item, $line, (string) $quantity, $date,
                    $body['preview_hash'], $body['request_id'], $this->userId($request), $partnerEvidence,
                ), 201)
                : Json::ok($response, $this->matches->preview($supplierId, $invoiceId, $item, $line, (string) $quantity, $date, $partnerEvidence));
        } catch (StockException $e) {
            return $this->error($response, $e);
        }
    }

    private function allowMutation(Request $request, Response $response, ?Response &$err): bool
    {
        return $this->guardStockEnabled($this->db, $this->currentSupplierId($request), $response, $err)
            && $this->requirePermission($request, $response, 'stock', AccessLevel::WRITE, $err)
            && $this->requirePermission($request, $response, 'purchase_invoices', AccessLevel::READ, $err)
            && $this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $err)
            && ($err = SessionOnlyAccountingAct::deny($request, $response, 'Vypořádání vratky dodavateli')) === null;
    }

    private function error(Response $response, StockException $e): Response
    {
        return Json::error($response, 'stock.error.' . $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
    }
}
