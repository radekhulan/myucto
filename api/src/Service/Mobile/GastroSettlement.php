<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Pos\PosCommercialLicense;
use PDO;
use PDOException;

final class GastroSettlement
{
    public function __construct(
        private readonly Connection $db,
        private readonly GastroOrders $orders,
        private readonly PosCommercialLicense $license,
    ) {}

    public function reserve(int $supplierId, int $userId, int $orderId, int $version, string $claim, mixed $itemIds = null): array
    {
        return $this->transaction(function (PDO $pdo) use ($supplierId, $userId, $orderId, $version, $claim, $itemIds): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId);
            $reservation = $this->find($pdo, $supplierId, $orderId, $claim);
            if ($reservation !== null) {
                $this->assertOwner($reservation, $userId, $version, $claim);
                if ($reservation['released_at'] !== null) {
                    throw new QuickReceiptException('gastro_claim_released', 'Tato rezervace placení byla uvolněna.', 409);
                }
                $reserved = $this->orders->detail($supplierId, $orderId);
                $reserved['version'] = $version;
                $reserved['items'] = self::reservedItems($reservation, $order);
                if ($reservation['completed_at'] !== null) {
                    $reserved['status'] = 'paid';
                }
                return $reserved;
            }
            if ($this->hasActive($pdo, $supplierId, $orderId)) {
                throw new QuickReceiptException('gastro_payment_locked', 'Tento účet právě platí jiná obsluha nebo jiná relace.', 409);
            }
            if ($order['status'] !== 'ready' || (int) $order['version'] !== $version) {
                throw new QuickReceiptException('gastro_version_conflict', 'Načtěte aktuální účet připravený k placení.', 409);
            }
            $items = $this->orders->paymentItems(self::decode($order['items_json']), $itemIds);
            $this->license->requireNewSale();
            try {
                $pdo->prepare(
                    'INSERT INTO pos_gastro_order_settlements
                     (supplier_id, order_id, order_version, claim_key, claimed_by, sale_key, recovery_key, items_json)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$supplierId, $orderId, $version, $claim, $userId, bin2hex(random_bytes(24)), bin2hex(random_bytes(24)),
                    json_encode($items, JSON_THROW_ON_ERROR)]);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                    throw $e;
                }
                throw new QuickReceiptException('gastro_payment_locked', 'Rezervaci tohoto účtu nelze použít.', 409);
            }
            $reserved = $this->orders->detail($supplierId, $orderId);
            $reserved['items'] = $items;
            return $reserved;
        });
    }

    public function release(int $supplierId, int $userId, int $orderId, int $version, string $claim): array
    {
        return $this->transaction(function (PDO $pdo) use ($supplierId, $userId, $orderId, $version, $claim): array {
            $this->findOrder($pdo, $supplierId, $orderId);
            $reservation = $this->find($pdo, $supplierId, $orderId, $claim);
            if ($reservation === null && $this->hasActive($pdo, $supplierId, $orderId)) {
                throw new QuickReceiptException('gastro_payment_locked', 'Tento účet právě platí jiná obsluha nebo jiná relace.', 409);
            }
            if ($reservation !== null) {
                $this->assertOwner($reservation, $userId, $version, $claim);
                if ($reservation['payment_json'] !== null) {
                    throw new QuickReceiptException('gastro_payment_started', 'Platba už byla potvrzena. Ověřte její stav u tohoto účtu.', 409);
                }
                $pdo->prepare(
                    'UPDATE pos_gastro_order_settlements SET released_at = COALESCE(released_at, NOW())
                      WHERE supplier_id = ? AND order_id = ? AND claim_key = ?'
                )->execute([$supplierId, $orderId, $claim]);
            }
            return ['released' => true];
        });
    }

    public function prepare(int $supplierId, int $userId, int $orderId, int $version, string $claim, array $input, bool $recover): array
    {
        return $this->transaction(function (PDO $pdo) use ($supplierId, $userId, $orderId, $version, $claim, $input, $recover): array {
            $order = $this->findOrder($pdo, $supplierId, $orderId);
            $settlement = $this->find($pdo, $supplierId, $orderId, $claim);
            if ($settlement === null || $settlement['released_at'] !== null) {
                throw new QuickReceiptException('gastro_claim_released', 'Nejdřív znovu otevřete placení účtu.', 409);
            }
            $this->assertOwner($settlement, $userId, $version, $claim);
            $body = $settlement['payment_json'] === null ? null : self::decode($settlement['payment_json']);
            $items = array_map(self::receiptLine(...), self::reservedItems($settlement, $order));
            if ($recover && $settlement['final_receipt_id'] !== null
                && $settlement['initial_receipt_id'] === $settlement['final_receipt_id']) {
                return ['key' => $settlement['sale_key'], 'recovery' => false,
                    'body' => $body + ['items' => $items]];
            }
            if ($recover) {
                if ($body === null || $settlement['initial_receipt_id'] === null) {
                    throw new QuickReceiptException('gastro_receipt_missing', 'Nejdřív ověřte stav původní platby.', 409);
                }
                $existing = $pdo->prepare(
                    'SELECT id FROM quick_receipts WHERE supplier_id = ?
                      AND ((id = ? AND document_issue_code IS NOT NULL) OR idempotency_key = ?) LIMIT 1'
                );
                $existing->execute([$supplierId, $settlement['initial_receipt_id'], $settlement['recovery_key']]);
                if ($existing->fetchColumn() === false) {
                    throw new QuickReceiptException('gastro_receipt_missing', 'Tato účtenka nemá nedokončený doklad.', 409);
                }
                $body['resume_receipt_id'] = (int) $settlement['initial_receipt_id'];
                $key = $settlement['recovery_key'];
            } else {
                $key = $settlement['sale_key'];
                $payment = self::paymentOptions($input);
                if ($body === null) {
                    if ($order['status'] !== 'ready' || (int) $order['version'] !== $version) {
                        throw new QuickReceiptException('gastro_version_conflict', 'Účet už není připravený v této verzi.', 409);
                    }
                    $body = $payment;
                    $pdo->prepare(
                        'UPDATE pos_gastro_order_settlements SET payment_json = ? WHERE supplier_id = ? AND order_id = ? AND claim_key = ?'
                    )->execute([json_encode($body, JSON_THROW_ON_ERROR), $supplierId, $orderId, $claim]);
                } elseif ($body !== $payment) {
                    throw new QuickReceiptException('gastro_payment_changed', 'Platba je už rozpracovaná s jinými hodnotami. Ověřte původní platbu.', 409);
                }
            }

            return [
                'key' => $key, 'recovery' => $recover,
                'body' => $body + ['items' => $items],
            ];
        });
    }

    public function recordResult(int $supplierId, int $userId, int $orderId, int $version, string $claim, array $result, bool $recover): void
    {
        $this->transaction(function (PDO $pdo) use ($supplierId, $userId, $orderId, $version, $claim, $result, $recover): void {
            $order = $this->findOrder($pdo, $supplierId, $orderId);
            $reservation = $this->find($pdo, $supplierId, $orderId, $claim);
            if ($reservation === null || $reservation['released_at'] !== null || $reservation['payment_json'] === null) {
                throw new \LogicException('Unreserved gastro payment result.');
            }
            $this->assertOwner($reservation, $userId, $version, $claim);
            $publicReceiptId = (int) ($result['receipt_id'] ?? 0);
            $receipt = $pdo->prepare(
                'SELECT r.id, r.parent_receipt_id, COALESCE(parent.invoice_id, r.invoice_id) AS invoice_id
                   FROM quick_receipts r LEFT JOIN quick_receipts parent
                     ON parent.supplier_id = r.supplier_id AND parent.id = r.parent_receipt_id
                  WHERE r.supplier_id = ? AND r.idempotency_key = ?'
            );
            $receipt->execute([$supplierId, $recover ? $reservation['recovery_key'] : $reservation['sale_key']]);
            $recorded = $receipt->fetch(PDO::FETCH_ASSOC);
            if ($recorded === false || $publicReceiptId !== (int) ($recorded['parent_receipt_id'] ?? $recorded['id'])
                || ($recover && (int) $recorded['parent_receipt_id'] !== (int) $reservation['initial_receipt_id'])) {
                throw new \LogicException('Unrelated gastro payment result.');
            }
            $receiptId = (int) $recorded['id'];
            if (!$recover && $reservation['initial_receipt_id'] === null) {
                $pdo->prepare(
                    'UPDATE pos_gastro_order_settlements SET initial_receipt_id = ? WHERE supplier_id = ? AND order_id = ? AND claim_key = ?'
                )->execute([$receiptId, $supplierId, $orderId, $claim]);
            }
            $settled = is_array($result['invoice'] ?? null) && (int) ($result['invoice']['id'] ?? 0) > 0
                && (int) $recorded['invoice_id'] === (int) $result['invoice']['id']
                && empty($result['document_issue']) && in_array($result['states']['money'] ?? null, ['settled', 'operator_confirmed'], true);
            if (!$settled || $reservation['final_receipt_id'] !== null) {
                return;
            }
            if ($order['status'] !== 'ready' || (int) $order['version'] !== $version) {
                throw new \LogicException('The settled gastro order is no longer ready.');
            }
            $pdo->prepare(
                'UPDATE pos_gastro_order_settlements SET final_receipt_id = ?, completed_at = NOW()
                  WHERE supplier_id = ? AND order_id = ? AND claim_key = ?'
            )->execute([$receiptId, $supplierId, $orderId, $claim]);
            $this->orders->applyReceiptSettlement($pdo, $order, $userId, $receiptId, (int) $result['invoice']['id'],
                array_column(self::reservedItems($reservation, $order), 'id'));
        });
    }

    public static function claimKey(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value)) {
            throw QuickReceiptException::validation('Chybí platná rezervace placení.', 'claim_key');
        }
        return $value;
    }

    private function assertOwner(array $row, int $actor, int $version, string $key): void
    {
        if (!hash_equals($row['claim_key'], $key) || (int) $row['claimed_by'] !== $actor || (int) $row['order_version'] !== $version) {
            throw new QuickReceiptException('gastro_payment_locked', 'Tento účet právě platí jiná obsluha nebo jiná relace.', 409);
        }
    }

    private function findOrder(PDO $pdo, int $company, int $order): array
    {
        $statement = $pdo->prepare('SELECT * FROM pos_gastro_orders WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $statement->execute([$company, $order]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: throw new QuickReceiptException('not_found', 'Účet nebyl nalezen.', 404);
    }

    private function find(PDO $pdo, int $company, int $order, string $claim): ?array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM pos_gastro_order_settlements WHERE supplier_id = ? AND order_id = ? AND claim_key = ? FOR UPDATE'
        );
        $statement->execute([$company, $order, $claim]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function hasActive(PDO $pdo, int $company, int $order): bool
    {
        $statement = $pdo->prepare('SELECT 1 FROM pos_gastro_order_settlements WHERE supplier_id = ? AND active_order_id = ?');
        $statement->execute([$company, $order]);
        return $statement->fetchColumn() !== false;
    }

    private static function reservedItems(array $settlement, array $order): array
    {
        return self::decode($settlement['items_json'] ?? $order['items_json']);
    }

    private static function paymentOptions(array $input): array
    {
        $channel = $input['channel'] ?? null;
        if (!in_array($channel, ['cash', 'card_terminal'], true) || ($input['payment_received'] ?? false) !== true) {
            throw QuickReceiptException::validation('Potvrďte skutečně přijatou platbu hotově nebo na externím terminálu.', 'channel');
        }
        $clock = $input['received_at'] ?? null;
        if (!is_string($clock) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $clock)) {
            throw QuickReceiptException::validation('Čas přijetí platby je neplatný.', 'received_at');
        }
        $amount = EetValues::amount($input['confirmed_amount'] ?? null, 'confirmed_amount');
        if (EetValues::toCents($amount) <= 0 || EetValues::toCents($amount) > EetValues::MAX_ABS_CENTS) {
            throw QuickReceiptException::validation('Potvrzená částka musí být kladná.', 'confirmed_amount');
        }
        $body = [
            'channel' => $channel, 'payment_received' => true,
            'confirmed_amount' => $amount, 'received_at' => $clock,
        ];
        if (isset($input['device_id'])) {
            $body['device_id'] = GastroOrders::positiveInt($input['device_id'], 'device_id');
        }
        if (isset($input['stock_warehouse_token'])) {
            if (!is_string($input['stock_warehouse_token']) || strlen($input['stock_warehouse_token']) > 512) {
                throw QuickReceiptException::validation('Ověření skladu pokladního zařízení nemá platný formát.', 'stock_warehouse_token');
            }
            $body['stock_warehouse_token'] = $input['stock_warehouse_token'];
        }
        $cashDue = $amount;
        if (isset($input['payment_parts'])) {
            $parts = $input['payment_parts'];
            if ($channel !== 'cash' || !is_array($parts) || count($parts) !== 2
                || !isset($parts['cash'], $parts['card_terminal'])) {
                throw QuickReceiptException::validation('Dělená úhrada vyžaduje hotovost a kartu.', 'payment_parts');
            }
            $cashDue = EetValues::amount($parts['cash'], 'payment_parts.cash');
            $cardDue = EetValues::amount($parts['card_terminal'], 'payment_parts.card_terminal');
            $cashCents = EetValues::toCents($cashDue);
            $cardCents = EetValues::toCents($cardDue);
            if ($cashCents <= 0 || $cardCents <= 0 || $cashCents + $cardCents !== EetValues::toCents($amount)) {
                throw QuickReceiptException::validation('Obě části musí být kladné a dohromady pokrýt účet.', 'payment_parts');
            }
            $body['payment_parts'] = ['cash' => $cashDue, 'card_terminal' => $cardDue];
        }
        if ($channel === 'cash') {
            $body['cash_register_id'] = GastroOrders::positiveInt($input['cash_register_id'] ?? null, 'cash_register_id');
            $received = EetValues::amount($input['received_amount'] ?? null, 'received_amount');
            if (EetValues::toCents($received) < EetValues::toCents($cashDue)) {
                throw QuickReceiptException::validation('Přijatá hotovost musí pokrýt hotovostní část účtu.', 'received_amount');
            }
            $body['received_amount'] = $received;
            if (isset($input['staff_cash_tip'])) {
                $tip = EetValues::amount($input['staff_cash_tip'], 'staff_cash_tip');
                if (EetValues::toCents($tip) < 0 || EetValues::toCents($tip) > EetValues::MAX_ABS_CENTS) {
                    throw QuickReceiptException::validation('Zadejte platnou částku spropitného.', 'staff_cash_tip');
                }
                $body['staff_cash_tip'] = $tip;
            }
        }
        return $body;
    }

    private static function receiptLine(array $row): array
    {
        return [
            'stock_item_id' => $row['stock_item_id'], 'description' => $row['description'],
            'unit' => $row['unit'], 'quantity' => $row['quantity'], 'unit_price' => $row['unit_price'],
            'vat_rate' => $row['vat_rate'], 'prices_include_vat' => true,
        ];
    }

    private static function decode(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function transaction(callable $work): mixed
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $work): mixed {
            $pdo->beginTransaction();
            try {
                $result = $work($pdo);
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        });
    }
}
