<?php

declare(strict_types=1);

namespace MyInvoice\Action\Stock;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\Stock\StockDeliveryCases;
use MyInvoice\Service\Stock\StockException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StockDeliveryCaseAction
{
    use AccountingActionSupport;

    public function __construct(private readonly StockDeliveryCases $cases) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $write = $request->getMethod() === 'POST';
        $sid = SupplierGuard::currentId($request);
        if (!$this->requirePermission($request, $response, 'stock', AccessLevel::READ, $err)
            || !$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $err)
            || ($write && !$this->requirePermission($request, $response, 'stock.fulfillment.write', AccessLevel::WRITE, $err))) {
            return $err;
        }
        try {
            if (!$write) return Json::ok($response, $this->cases->list($sid, $request->getQueryParams()));
            $data = (array) $request->getParsedBody();
            if (($data['supplier_id'] ?? null) !== $sid || !$this->userId($request)) {
                return Json::error($response, 'supplier_context_changed', 'Zkontrolujte aktivní firmu.', 409);
            }
            return Json::ok($response, $this->cases->write($sid, $data, (int) $this->userId($request)));
        } catch (StockException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\PDOException $e) {
            if (!TransactionFailure::lockConflict($e) && (int) ($e->errorInfo[1] ?? 0) !== 1062) throw $e;
            return Json::error($response, 'delivery_busy', 'Případ se mezitím změnil. Obnovte seznam.', 409);
        }
    }
}
