<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Mobile\QuickReceiptException;
use PDO;
use Psr\Clock\ClockInterface;

final class PosTerminalReversal
{
    public function __construct(
        private readonly Connection $db,
        private readonly PosTerminalService $terminals,
        private readonly ComgateTerminalClient $client,
        private readonly ClockInterface $clock,
    ) {}

    public function plan(int $supplierId, int $receiptId, int $creditId): ?array
    {
        $stored = $this->stored($supplierId, $receiptId);
        if ($stored !== null) {
            $state = $this->state($stored);
            if ((int) $stored['credit_note_id'] !== $creditId) {
                return $state === 'rejected' ? null : ['state' => 'blocked'];
            }

            return [
                'state' => $state,
                'device_id' => (int) $stored['device_id'],
            ];
        }

        $payment = $this->eligible($supplierId, $receiptId, $creditId);
        if ($payment === null || $this->terminals->credential($supplierId, (int) $payment['device_id']) === null) {
            return null;
        }
        return ['state' => 'available', 'device_id' => (int) $payment['device_id']];
    }

    public function blocksManual(int $supplierId, int $receiptId): bool
    {
        $stored = $this->stored($supplierId, $receiptId);
        return $stored !== null && $stored['status'] !== 'rejected';
    }

    public function settle(int $supplierId, int $receiptId, int $creditId, int $userId, bool $start): ?array
    {
        $stored = $this->stored($supplierId, $receiptId);
        if ($stored !== null) {
            if ((int) $stored['credit_note_id'] !== $creditId) {
                throw new QuickReceiptException('pos_reversal_other_return', 'K prodeji už existuje jiné terminálové storno.', 409);
            }
            if ($stored['status'] !== 'pending') {
                return $this->plan($supplierId, $receiptId, $creditId);
            }
            $this->verify($supplierId, $stored);
            return $this->plan($supplierId, $receiptId, $creditId);
        }

        if (!$start) {
            return $this->plan($supplierId, $receiptId, $creditId);
        }

        $payment = $this->eligible($supplierId, $receiptId, $creditId);
        $credential = $payment === null ? null : $this->terminals->credential($supplierId, (int) $payment['device_id']);
        if ($credential === null) {
            throw new QuickReceiptException('pos_reversal_unavailable', 'Pro tuto vratku není dostupné automatické storno platby.', 409);
        }
        if ($this->remoteStatus($credential, $payment) !== 'paid') {
            throw new QuickReceiptException('pos_reversal_not_started', 'Původní nevrácenou platbu se nepodařilo ověřit. Pokyn ke stornu nebyl odeslán.', 409);
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $device = $pdo->prepare('SELECT pos_profile FROM eet_devices WHERE supplier_id = ? AND id = ? AND active = 1 FOR UPDATE');
            $device->execute([$supplierId, $payment['device_id']]);
            $profile = $device->fetchColumn();
            if ($profile === false || $profile === PosDeviceProfile::Kitchen->value) {
                throw new QuickReceiptException('pos_reversal_unavailable', 'Pro tuto vratku není dostupné automatické storno platby.', 409);
            }
            $pdo->prepare(
                "INSERT INTO pos_terminal_reversals
                    (attempt_id, supplier_id, receipt_id, credit_note_id, operator_id, status, requested_at)
                 VALUES (?, ?, ?, ?, ?, 'pending', ?)"
            )->execute([$payment['attempt_id'], $supplierId, $receiptId, $creditId, $userId, $this->utcNow()]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($this->client->reverseSale($credential, $payment['provider_transaction_id']) === 'rejected') {
            $pdo->prepare('UPDATE pos_terminal_reversals SET provider_rejected = 1 WHERE supplier_id = ? AND attempt_id = ?')
                ->execute([$supplierId, $payment['attempt_id']]);
        }

        $stored = $this->stored($supplierId, $receiptId);
        if ($stored !== null) {
            $this->verify($supplierId, $stored);
        }
        return $this->plan($supplierId, $receiptId, $creditId);
    }

    private function verify(int $supplierId, array $payment): void
    {
        $credential = $this->terminals->credential($supplierId, (int) $payment['device_id']);
        $status = $credential === null ? null : $this->remoteStatus($credential, $payment);
        if ($status === 'reversed') {
            $this->db->pdo()->prepare(
                "UPDATE pos_terminal_reversals SET status = 'confirmed', confirmed_at = ?
                  WHERE supplier_id = ? AND attempt_id = ? AND status = 'pending'"
            )->execute([$this->utcNow(), $supplierId, $payment['attempt_id']]);
        } elseif ($status === 'paid' && (bool) $payment['provider_rejected']) {
            $this->db->pdo()->prepare(
                "UPDATE pos_terminal_reversals SET status = 'rejected'
                  WHERE supplier_id = ? AND attempt_id = ? AND status = 'pending'"
            )->execute([$supplierId, $payment['attempt_id']]);
        }
    }

    private function remoteStatus(array $credential, array $payment): ?string
    {
        if (!ComgateTerminalClient::validId($payment['provider_transaction_id'] ?? null) || !is_string($payment['attempt_key'] ?? null)) {
            return null;
        }
        try {
            return $this->client->reversalStatus($credential, $payment['provider_transaction_id'],
                $payment['attempt_key'], (int) $payment['amount_cents']);
        } catch (\RuntimeException | \InvalidArgumentException) {
            return null;
        }
    }

    private function eligible(int $supplierId, int $receiptId, int $creditId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.id AS attempt_id, a.device_id, a.provider_transaction_id, a.attempt_key, a.amount_cents
               FROM quick_receipts q
               JOIN pos_terminal_attempts a ON a.supplier_id = q.supplier_id AND a.receipt_id = q.id AND a.device_id = q.device_id
               JOIN eet_devices d ON d.supplier_id = a.supplier_id AND d.id = a.device_id AND d.active = 1 AND d.pos_profile <> ?
               JOIN invoices original ON original.supplier_id = q.supplier_id AND original.id = q.invoice_id
               JOIN payment_events p ON p.supplier_id = q.supplier_id AND p.id = q.payment_event_id
               JOIN payment_event_allocations x ON x.supplier_id = q.supplier_id AND x.invoice_id = original.id AND x.payment_event_id = p.id
               JOIN invoice_payments i ON i.supplier_id = q.supplier_id AND i.invoice_id = original.id AND i.id = x.invoice_payment_id
               JOIN pos_receipt_returns r ON r.supplier_id = q.supplier_id AND r.receipt_id = q.id AND r.credit_note_id = ?
               JOIN invoices credit ON credit.supplier_id = q.supplier_id AND credit.id = r.credit_note_id AND credit.parent_invoice_id = original.id
              WHERE q.supplier_id = ? AND q.id = ?
                AND q.parent_receipt_id IS NULL AND q.channel = 'card_terminal'
                AND a.status = 'completed' AND a.provider_transaction_id IS NOT NULL AND a.captured_at IS NOT NULL
                AND p.channel = 'card_terminal' AND p.payment_order_status IN ('settled','operator_confirmed') AND p.currency = 'CZK'
                AND original.status = 'paid' AND credit.status = 'draft' AND r.channel = 'card_terminal'
                AND p.amount * 100 = a.amount_cents AND x.amount = p.amount AND i.amount = p.amount AND i.currency = 'CZK'
                AND original.amount_to_pay = p.amount AND credit.amount_to_pay = -p.amount
                AND NOT EXISTS (SELECT 1 FROM invoice_payments other
                     WHERE other.supplier_id = q.supplier_id AND other.invoice_id = original.id AND other.id <> i.id)
                AND NOT EXISTS (SELECT 1 FROM payment_event_allocations other
                     WHERE other.supplier_id = q.supplier_id AND other.invoice_id = original.id AND other.id <> x.id)
                AND NOT EXISTS (SELECT 1 FROM invoices other
                     WHERE other.supplier_id = q.supplier_id AND other.parent_invoice_id = original.id
                       AND other.invoice_type = 'credit_note' AND other.id <> credit.id AND other.status <> 'cancelled')
                AND NOT EXISTS (SELECT 1 FROM pos_receipt_tenders t WHERE t.supplier_id = q.supplier_id AND t.receipt_id = q.id)
              LIMIT 1"
        );
        $stmt->execute([PosDeviceProfile::Kitchen->value, $creditId, $supplierId, $receiptId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function stored(int $supplierId, int $receiptId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT r.*, a.device_id, a.provider_transaction_id, a.attempt_key, a.amount_cents
               FROM pos_terminal_reversals r LEFT JOIN pos_terminal_attempts a
                 ON a.supplier_id = r.supplier_id AND a.id = r.attempt_id AND a.receipt_id = r.receipt_id
              WHERE r.supplier_id = ? AND r.receipt_id = ?'
        );
        $stmt->execute([$supplierId, $receiptId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function state(array $stored): string
    {
        if ($stored['status'] !== 'confirmed') {
            return $stored['status'];
        }

        $utc = new DateTimeZone('UTC');
        $requested = EetValues::local(new DateTimeImmutable($stored['requested_at'], $utc))->format('Y-m-d');
        $confirmed = EetValues::local(new DateTimeImmutable($stored['confirmed_at'], $utc))->format('Y-m-d');
        $today = EetValues::local($this->clock->now())->format('Y-m-d');
        return $requested === $confirmed && $confirmed === $today ? 'confirmed' : 'review';
    }

    private function utcNow(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
