<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Payment\PayrollCashPayoutService;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\Run\PayrollRunAutoSettlementService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollCashPayoutAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollCashPayoutService $payouts,
        private readonly PayrollRunAutoSettlementService $autoSettlement,
        private readonly PayrollModuleAccess $moduleAccess,
        private readonly ActivityLogger $activity,
        private readonly Connection $db,
    ) {}

    /** POST /payroll/payments/batches/{batchId}/cash-payout */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response);
        }
        foreach (['payroll.payments', 'cash.document.write'] as $permission) {
            if (!$this->requirePermission($request, $response, $permission, AccessLevel::WRITE, $error)) {
                return $error;
            }
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->moduleAccess, $error)) {
            return $error;
        }
        $body = $request->getParsedBody();
        $registerId = is_array($body) ? ($body['register_id'] ?? null) : null;
        $paidOn = is_array($body) ? ($body['paid_on'] ?? null) : null;
        $userId = $this->userId($request);
        if (!is_int($registerId) || $registerId < 1 || !is_string($paidOn) || $userId === null) {
            return Json::error($response, 'validation_failed', 'Vyberte pokladnu a datum výplaty.', 422);
        }
        $supplierId = $this->currentSupplierId($request);
        $batchId = (int) $args['batchId'];
        $pdo = $this->db->pdo();
        try {
            $result = TransactionFailure::retrying($pdo, function () use (
                $pdo, $supplierId, $batchId, $registerId, $paidOn, $userId,
            ): array {
                $ownsTransaction = !$pdo->inTransaction();
                if ($ownsTransaction) {
                    $pdo->beginTransaction();
                }
                try {
                    $result = $this->payouts->pay($supplierId, $batchId, $registerId, $paidOn, $userId);
                    $this->activity->log('payroll.cash_payout', $userId, 'payroll_payment_batch', $batchId, [
                        'cash_register_id' => $registerId,
                        'paid_on' => $paidOn,
                        'cash_document_ids' => array_column($result['documents'], 'id'),
                    ], supplierId: $supplierId);
                    if ($ownsTransaction) {
                        $pdo->commit();
                    }

                    return $result;
                } catch (\Throwable $exception) {
                    if ($ownsTransaction && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            });
        } catch (CashException $exception) {
            return Json::error(
                $response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus, $exception->extra,
            );
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        } catch (PostingException | \DomainException $exception) {
            return Json::error($response, 'payroll_cash_payout_blocked', $exception->getMessage(), 409);
        }

        foreach ($result['allocation_ids'] as $allocationId) {
            $this->autoSettlement->settleForAllocation($supplierId, $allocationId, $userId);
        }
        unset($result['allocation_ids']);

        return Json::ok($response, $result, 201)->withHeader('Cache-Control', 'private, no-store');
    }
}
