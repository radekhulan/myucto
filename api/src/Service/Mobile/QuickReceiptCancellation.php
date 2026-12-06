<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\DocumentJournalSync;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eet\EetHistoryGuard;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\Eet\PaymentEventService;
use MyInvoice\Service\Integration\InvoiceWebhookEvents;
use MyInvoice\Service\Invoice\InvoiceCancellationRecord;
use MyInvoice\Service\Pdf\InvoicePdfRenderer;
use MyInvoice\Service\Stats\StatsRecomputer;
use MyInvoice\Service\Stock\StockIssueService;
use PDO;

final class QuickReceiptCancellation
{
    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
        private readonly DocumentLockService $locks,
        private readonly PaymentEventService $events,
        private readonly EetHistoryGuard $eetHistory,
        private readonly DocumentJournalSync $journal,
        private readonly StockIssueService $stock,
        private readonly InvoicePdfRenderer $pdf,
        private readonly StatsRecomputer $stats,
        private readonly ActivityLogger $logger,
    ) {}

    /** @return array{receipt_id:int,invoice_id:int,invoice_status:string,payment_order_status:string} */
    public function cancel(int $supplierId, int $userId, int $receiptId, string $key, ?string $ip, ?string $userAgent): array
    {
        $key = hash('sha256', PaymentEventService::validateKey($key));
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Zrušení rychlé účtenky řídí vlastní transakci.');
        }

        try {
            [$invoiceId, $changed] = TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $userId, $receiptId, $key, $ip, $userAgent): array {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $pdo->beginTransaction();
                try {
                    $result = $this->cancelLocked($supplierId, $userId, $receiptId, $key, $ip, $userAgent);
                    $pdo->commit();
                    return $result;
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            });
        } catch (\PDOException $e) {
            if (PaymentEventService::isDuplicateKey($e) && $this->keyOwner($supplierId, $key) !== null) {
                throw new IdempotencyConflictException();
            }
            throw $e;
        }

        if ($changed) {
            try {
                $this->pdf->invalidate($invoiceId);
            } catch (\Throwable $e) {
                error_log('PDF stornované rychlé účtenky #' . $invoiceId . ' se nepodařilo obnovit: ' . $e->getMessage());
            }
            $this->stats->recomputeAfterCommit($invoiceId);
        }

        return [
            'receipt_id' => $receiptId,
            'invoice_id' => $invoiceId,
            'invoice_status' => 'cancelled',
            'payment_order_status' => 'cancelled',
        ];
    }

    /** @return array{int,bool} */
    private function cancelLocked(int $supplierId, int $userId, int $receiptId, string $key, ?string $ip, ?string $userAgent): array
    {
        $pdo = $this->db->pdo();
        $receiptQuery = $pdo->prepare('SELECT * FROM quick_receipts WHERE id = ? AND supplier_id = ? AND parent_receipt_id IS NULL FOR UPDATE');
        $receiptQuery->execute([$receiptId, $supplierId]);
        $receipt = $receiptQuery->fetch(PDO::FETCH_ASSOC);
        if ($receipt === false) {
            throw new QuickReceiptException('receipt_not_found', 'Rychlá účtenka nebyla nalezena.', 404);
        }
        $keyOwner = $this->keyOwner($supplierId, $key);
        if ($keyOwner !== null && $keyOwner !== $receiptId) {
            throw new IdempotencyConflictException();
        }
        if ($receipt['channel'] !== QuickReceiptService::QR_CHANNEL) {
            throw new QuickReceiptException('receipt_channel_not_cancellable', 'Zrušit lze pouze rychlou účtenku s nepotvrzenou QR platbou.', 409);
        }

        $invoiceId = (int) $receipt['invoice_id'];
        if ($receipt['cancel_idempotency_key'] === $key) {
            return [$invoiceId, false];
        }
        $invoiceQuery = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND supplier_id = ? FOR UPDATE');
        $invoiceQuery->execute([$invoiceId, $supplierId]);
        $invoice = $invoiceQuery->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) {
            throw new QuickReceiptException('receipt_not_found', 'Doklad rychlé účtenky nebyl nalezen.', 404);
        }
        if ($receipt['cancel_idempotency_key'] !== null && $invoice['status'] === 'cancelled') {
            return [$invoiceId, false];
        }

        $intentId = (int) $receipt['payment_event_id'];
        $intent = $this->events->find($supplierId, $intentId, true);
        $this->assertUnpaid($supplierId, $invoice);
        if ($intent === null || (int) $intent['invoice_id'] !== $invoiceId || $intent['origin'] !== 'payment_intent'
            || $intent['kind'] !== 'intent' || $intent['channel'] !== QuickReceiptService::QR_CHANNEL
            || $intent['payment_order_status'] !== 'initiated') {
            throw new QuickReceiptException('receipt_qr_not_pending', 'Účtenka nemá čekající QR záměr.', 409);
        }
        if ($invoice['invoice_type'] !== 'invoice' || !in_array($invoice['status'], ['issued', 'sent', 'reminded'], true)
            || $invoice['calendar_id'] !== null || $invoice['other_item_id'] !== null || $invoice['parent_invoice_id'] !== null) {
            throw new QuickReceiptException('receipt_document_conflict', 'Doklad už není možné zrušit jako rychlou účtenku. Zkontrolujte jej ve webové aplikaci.', 409);
        }

        $date = DocumentLockService::invoiceRefDate($invoice);
        if ($date !== null) {
            $this->periods->findForDateForUpdate($supplierId, $date);
        }
        $this->locks->reset();
        $lock = $this->locks->forInvoice($invoice);
        if ($lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
            throw new QuickReceiptException('period_closed', 'Doklad rychlé účtenky spadá do zamčeného účetního období.', 409);
        }

        $pdo->prepare('UPDATE quick_receipts SET cancel_idempotency_key = ? WHERE id = ? AND supplier_id = ?')
            ->execute([$key, $receiptId, $supplierId]);
        $this->journal->onCancel($supplierId, 'invoice', $invoiceId, [
            'user_id' => $userId, 'posted_by' => $userId, 'ip' => $ip, 'user_agent' => $userAgent,
        ]);
        $reason = 'Zrušení nepotvrzené QR platby u rychlé účtenky';
        $cancellationId = InvoiceCancellationRecord::create($pdo, $invoice, $userId, $reason);
        $pdo->prepare("UPDATE invoices SET status = 'cancelled', cancelled_at = NOW() WHERE id = ? AND supplier_id = ?")
            ->execute([$invoiceId, $supplierId]);
        $pdo->prepare("UPDATE payment_events SET payment_order_status = 'cancelled', accounting_settlement_status = 'not_applicable'
                         WHERE id = ? AND supplier_id = ?")
            ->execute([$intentId, $supplierId]);
        $this->stock->reverseForInvoice($supplierId, $invoiceId, $userId);
        InvoiceWebhookEvents::publish($pdo, $invoiceId, InvoiceWebhookEvents::CANCELLED);
        $this->logger->log('invoice.cancelled', $userId, 'invoice', $invoiceId, [
            'mode' => 'internal', 'cancellation_id' => $cancellationId, 'reason' => $reason, 'quick_receipt_id' => $receiptId,
        ], $ip, $userAgent, $supplierId);
        return [$invoiceId, true];
    }

    /** @param array<string,mixed> $invoice */
    private function assertUnpaid(int $supplierId, array $invoice): void
    {
        $payments = $this->db->pdo()->prepare('SELECT 1 FROM invoice_payments WHERE supplier_id = ? AND invoice_id = ? LIMIT 1');
        $payments->execute([$supplierId, (int) $invoice['id']]);
        if ($invoice['status'] === 'paid' || EetValues::toCents((string) $invoice['paid_total']) !== 0
            || $payments->fetchColumn() !== false || $this->eetHistory->invoiceConflict($supplierId, [(int) $invoice['id']]) !== null) {
            throw new QuickReceiptException('receipt_already_paid', 'Účtenka už má potvrzenou platbu, úhradu nebo záznam EET.', 409);
        }
    }

    private function keyOwner(int $supplierId, string $key): ?int
    {
        $query = $this->db->pdo()->prepare('SELECT id FROM quick_receipts WHERE supplier_id = ? AND cancel_idempotency_key = ?');
        $query->execute([$supplierId, $key]);
        $id = $query->fetchColumn();
        return $id === false ? null : (int) $id;
    }
}
