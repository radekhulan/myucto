<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Eet\IdempotencyConflictException;
use MyInvoice\Service\Eet\PaymentEventService;
use MyInvoice\Service\Mobile\QuickReceiptException;
use MyInvoice\Service\Mobile\PosStockWarehouse;
use MyInvoice\Service\Mobile\QuickReceiptService;
use PDO;
use Psr\Clock\ClockInterface;

final class PosTerminalService
{
    public function __construct(
        private readonly Connection $db,
        private readonly Config $config,
        private readonly QuickReceiptService $receipts,
        private readonly ComgateTerminalClient $terminal,
        private readonly ClockInterface $clock,
        private readonly DocumentLockService $documentLocks,
    ) {}

    public function available(int $supplierId, int $deviceId): bool
    {
        if ($this->credential($supplierId, $deviceId) === null) {
            return false;
        }
        $q = $this->db->pdo()->prepare('SELECT 1 FROM eet_devices WHERE supplier_id = ? AND id = ? AND active = 1 AND pos_profile <> ?');
        $q->execute([$supplierId, $deviceId, PosDeviceProfile::Kitchen->value]);
        return $q->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $input */
    public function start(int $supplierId, int $userId, string $attemptKey, array $input, bool $mayRecordEet): array
    {
        $key = self::key($attemptKey);
        $deviceId = filter_var($input['device_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($deviceId === false || $deviceId === null || ($input['channel'] ?? null) !== 'card_terminal') {
            throw QuickReceiptException::validation('Vyberte zařízení s platebním terminálem a platbu kartou.', 'device_id');
        }
        $sale = array_intersect_key($input, array_flip(['channel', 'device_id', 'client_id', 'consumer_sale', 'items', 'public_link', 'stock_warehouse_token']));
        $hash = PaymentEventService::requestHash('pos.terminal.sale', $sale);
        $existing = $this->find($supplierId, $key);
        if ($existing !== null) {
            $this->assertOwner($existing, $userId);
            if (!hash_equals(bin2hex((string) $existing['request_hash']), $hash)) {
                throw new IdempotencyConflictException();
            }
            return $this->present($existing);
        }

        $credential = $this->credential($supplierId, $deviceId)
            ?? throw new QuickReceiptException('pos_terminal_unavailable', 'Pro vybrané zařízení není terminál nastavený.', 409);
        $token = $sale['stock_warehouse_token'] ?? null;
        if ($token !== null && (!is_string($token) || strlen($token) > 512)) {
            throw QuickReceiptException::validation('Ověření skladu pokladního zařízení nemá platný formát.', 'stock_warehouse_token');
        }
        $warehouse = $this->receipts->captureStockWarehouse($supplierId, $userId, $deviceId, $token);
        $amount = $this->receipts->previewTerminalAmount($supplierId, $userId, $sale, $mayRecordEet, $warehouse);
        $sale['stock_warehouse_id'] = $warehouse->id;
        if ($amount < 100 || $amount > 100_000_000) {
            throw QuickReceiptException::validation('Částka je mimo rozsah podporovaný terminálem.', 'amount');
        }

        $pdo = $this->db->pdo();
        try {
            $pdo->beginTransaction();
            $station = $pdo->prepare('SELECT pos_profile FROM eet_devices WHERE supplier_id = ? AND id = ? AND active = 1 FOR UPDATE');
            $station->execute([$supplierId, $deviceId]);
            $profile = $station->fetchColumn();
            if ($profile === false || $profile === PosDeviceProfile::Kitchen->value) {
                throw new QuickReceiptException('pos_terminal_unavailable', 'Pro vybrané zařízení není terminál dostupný.', 409);
            }
            $pdo->prepare(
                "INSERT INTO pos_terminal_attempts
                    (supplier_id, device_id, operator_id, attempt_key, request_hash, sale_input, amount_cents, status, created_at)
                 VALUES (?, ?, ?, ?, UNHEX(?), ?, ?, 'starting', ?)"
            )->execute([$supplierId, $deviceId, $userId, $key, $hash, json_encode($sale, JSON_THROW_ON_ERROR), $amount,
                $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (!$e instanceof \PDOException || !PaymentEventService::isDuplicateKey($e)) {
                throw $e;
            }
            $raced = $this->find($supplierId, $key);
            if ($raced !== null) {
                $this->assertOwner($raced, $userId);
                if (!hash_equals(bin2hex((string) $raced['request_hash']), $hash)) {
                    throw new IdempotencyConflictException();
                }
                return $this->present($raced);
            }
            throw new QuickReceiptException('pos_terminal_busy', 'Na vybraném terminálu už čeká jiná platba.', 409);
        }

        try {
            $transaction = $this->terminal->start($credential, $key, $amount);
        } catch (\RuntimeException) {
            $pdo->prepare("UPDATE pos_terminal_attempts SET status = 'unknown' WHERE supplier_id = ? AND attempt_key = ? AND status = 'starting'")
                ->execute([$supplierId, $key]);
            return $this->present($this->required($supplierId, $key));
        }
        $pdo->prepare("UPDATE pos_terminal_attempts SET status = 'pending', provider_transaction_id = ?
            WHERE supplier_id = ? AND attempt_key = ? AND status = 'starting'")
            ->execute([$transaction, $supplierId, $key]);
        return $this->present($this->required($supplierId, $key));
    }

    public function sync(int $supplierId, int $userId, string $attemptKey, bool $mayRecordEet, ?string $recoveredTransaction = null, ?string $receivedAt = null): array
    {
        $key = self::key($attemptKey);
        $row = $this->required($supplierId, $key);
        $this->assertOwner($row, $userId);
        if ($row['status'] === 'cancelled') {
            return $this->present($row);
        }
        $transaction = $row['provider_transaction_id'] ?? $recoveredTransaction;
        if ($row['provider_transaction_id'] !== null && $recoveredTransaction !== null && $recoveredTransaction !== $transaction) {
            throw new QuickReceiptException('pos_terminal_reference_changed', 'Tato platba je již spojena s jinou transakcí terminálu.', 409);
        }
        if ($transaction === null) {
            return $this->present($row);
        }
        if (!in_array($row['status'], ['paid', 'completed'], true)) {
            $credential = $this->credential($supplierId, (int) $row['device_id'])
                ?? throw new QuickReceiptException('pos_terminal_unavailable', 'K ověření platby chybí nastavení terminálu.', 409);
            try {
                $status = $this->terminal->status($credential, $transaction, $key, (int) $row['amount_cents']);
            } catch (\RuntimeException | \InvalidArgumentException) {
                throw new QuickReceiptException('pos_terminal_unverified', 'Výsledek platby zatím nelze ověřit. Zákazníka znovu neúčtujte.', 409);
            }
            $confirmedAt = $status === 'paid' ? $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
            try {
                $this->db->pdo()->prepare("UPDATE pos_terminal_attempts
                    SET status = ?, provider_transaction_id = ?, verified_at = COALESCE(verified_at, ?)
                    WHERE supplier_id = ? AND attempt_key = ? AND status IN ('starting','unknown','pending')
                      AND (provider_transaction_id IS NULL OR provider_transaction_id = ?)")
                    ->execute([$status, $transaction, $confirmedAt, $supplierId, $key, $transaction]);
            } catch (\PDOException $e) {
                if (!PaymentEventService::isDuplicateKey($e)) {
                    throw $e;
                }
                throw new QuickReceiptException('pos_terminal_reference_in_use', 'Tato transakce terminálu je již použitá u jiného prodeje.', 409);
            }
            $row = $this->required($supplierId, $key);
        }
        if (!in_array($row['status'], ['paid', 'completed'], true)) {
            return $this->present($row);
        }
        $utc = new DateTimeZone('UTC');
        $verifiedAt = new DateTimeImmutable($row['verified_at'], $utc);
        $startedAt = new DateTimeImmutable($row['created_at'], $utc);
        if ($row['captured_at'] === null) {
            $crossedDate = EetValues::local($startedAt)->format('Y-m-d') !== EetValues::local($verifiedAt)->format('Y-m-d');
            if ($crossedDate && $receivedAt === null) {
                return $this->present($row) + ['requires_payment_time' => true];
            }
            $capturedAt = $receivedAt === null
                ? $verifiedAt
                : EetValues::clientTime($receivedAt, $verifiedAt, 'received_at', allowLate: true)->setTimezone($utc);
            if ($capturedAt < $startedAt || $capturedAt > $verifiedAt) {
                throw QuickReceiptException::validation('Čas platby musí být mezi zahájením na terminálu a ověřením transakce.', 'received_at');
            }
            $this->db->pdo()->prepare("UPDATE pos_terminal_attempts SET captured_at = ?
                WHERE supplier_id = ? AND attempt_key = ? AND captured_at IS NULL AND status = 'paid'")
                ->execute([$capturedAt->format('Y-m-d H:i:s'), $supplierId, $key]);
            $row = $this->required($supplierId, $key);
        }
        $capturedAt = new DateTimeImmutable($row['captured_at'], $utc);
        $sale = json_decode((string) $row['sale_input'], true, 32, JSON_THROW_ON_ERROR);
        $lock = $this->documentLocks->forDate($supplierId, EetValues::local($this->clock->now())->format('Y-m-d'));
        $block = $lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked
            ? new QuickReceiptException('period_closed', 'Platba proběhla, doklad ale spadá do zamčeného období.', 409)
            : null;
        $receipt = $this->receipts->create($supplierId, $userId, 'comgate-' . $key, $sale + [
            'payment_received' => true,
            'confirmed_amount' => EetValues::fromCents((int) $row['amount_cents']),
            'received_at' => $capturedAt->format(DATE_ATOM),
        ], $mayRecordEet, documentBlock: $block, verifiedSaleAt: $capturedAt,
            posWarehouse: new PosStockWarehouse(isset($sale['stock_warehouse_id']) ? (int) $sale['stock_warehouse_id'] : null));
        $this->db->pdo()->prepare("UPDATE pos_terminal_attempts SET status = 'completed', receipt_id = ?
            WHERE supplier_id = ? AND attempt_key = ? AND status = 'paid'")
            ->execute([$receipt['receipt_id'], $supplierId, $key]);
        $row['status'] = 'completed';
        return $this->present($row) + ['receipt' => $receipt];
    }

    /** @return ?array{login:string, secret:string} */
    public function credential(int $supplierId, int $deviceId): ?array
    {
        $value = $this->config->get("pos.terminals.{$supplierId}.{$deviceId}");
        if (!is_array($value) || !is_string($value['login'] ?? null) || !is_string($value['secret'] ?? null)
            || $value['login'] === '' || $value['secret'] === '') {
            return null;
        }
        return ['login' => $value['login'], 'secret' => $value['secret']];
    }

    private function find(int $supplierId, string $key): ?array
    {
        $q = $this->db->pdo()->prepare('SELECT * FROM pos_terminal_attempts WHERE supplier_id = ? AND attempt_key = ? LIMIT 1');
        $q->execute([$supplierId, $key]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function required(int $supplierId, string $key): array
    {
        return $this->find($supplierId, $key)
            ?? throw new QuickReceiptException('pos_terminal_not_found', 'Platba na terminálu nebyla nalezena.', 404);
    }

    private function assertOwner(array $row, int $userId): void
    {
        if ((int) $row['operator_id'] !== $userId) {
            throw new QuickReceiptException('pos_terminal_not_found', 'Platba na terminálu nebyla nalezena.', 404);
        }
    }

    private static function key(string $value): string
    {
        if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $value) !== 1) {
            throw QuickReceiptException::validation('Chybí platný identifikátor platby.', 'attempt_key');
        }
        return $value;
    }

    private function present(array $row): array
    {
        return [
            'key' => $row['attempt_key'],
            'status' => $row['status'],
            'amount_cents' => (int) $row['amount_cents'],
            'transaction_id' => $row['provider_transaction_id'],
        ];
    }
}
