<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\Accounting\Cash\CashDocumentService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Pos\PosDeviceProfile;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

final class PosShiftService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PosShiftCashLedger $ledger,
        private readonly CashDocumentService $documents,
        private readonly ActivityLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{active:?array,latest_closed:?array} */
    public function status(int $supplierId, int $registerId): array
    {
        $this->requireRegister($supplierId, $registerId, false, false);
        $active = $this->active($supplierId, $registerId);
        $closed = $this->row('SELECT * FROM pos_shifts
            WHERE supplier_id = ? AND cash_register_id = ? AND closed_at IS NOT NULL
            ORDER BY closed_at DESC, id DESC LIMIT 1', [$supplierId, $registerId]);
        return [
            'active' => $active === null ? null : $this->present($active),
            'latest_closed' => $closed === null ? null : $this->present($closed),
        ];
    }

    /** @return array{shift:array,movements:list<array>,next_before_id:?int} */
    public function detail(int $supplierId, int $shiftId, ?int $beforeId): array
    {
        $shift = $this->requireShift($supplierId, $shiftId);
        $stmt = $this->db->pdo()->prepare('SELECT id, cash_document_id, operation, direction, purpose, amount,
            occurred_at, recorded_at, recorded_by, is_late
            FROM pos_shift_cash_movements WHERE supplier_id = ? AND shift_id = ?'
            . ($beforeId === null ? '' : ' AND id < ?') . ' ORDER BY id DESC LIMIT 51');
        $stmt->execute($beforeId === null ? [$supplierId, $shiftId] : [$supplierId, $shiftId, $beforeId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 50;
        $movements = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'cash_document_id' => (int) $row['cash_document_id'],
            'operation' => $row['operation'],
            'direction' => $row['direction'],
            'purpose' => $row['purpose'],
            'amount' => (string) $row['amount'],
            'occurred_at' => PosShiftCashLedger::iso($row['occurred_at']),
            'recorded_at' => PosShiftCashLedger::iso($row['recorded_at']),
            'recorded_by' => isset($row['recorded_by']) ? (int) $row['recorded_by'] : null,
            'is_late' => (bool) $row['is_late'],
        ], array_slice($rows, 0, 50));

        return [
            'shift' => $this->present($shift),
            'movements' => $movements,
            'next_before_id' => $more ? $movements[49]['id'] : null,
        ];
    }

    public function open(int $supplierId, int $registerId, ?int $deviceId, int $userId, string $key, mixed $openingAmount): array
    {
        $amount = $this->validAmount($openingAmount, 'opening_amount');
        $hash = self::hash([$registerId, $deviceId, $userId, $amount]);

        return $this->mutate(function (PDO $pdo) use ($supplierId, $registerId, $deviceId, $userId, $key, $hash, $amount): array {
            $this->requireRegister($supplierId, $registerId, true, false);
            $previous = $this->row('SELECT * FROM pos_shifts WHERE supplier_id = ? AND open_request_key = ? FOR UPDATE', [$supplierId, $key]);
            if ($previous !== null) {
                self::checkReplay($previous['open_request_hash'], $hash);
                return $this->present($previous, true);
            }
            $this->requireRegister($supplierId, $registerId, true);
            if ($deviceId !== null) {
                $device = $this->row('SELECT cash_register_id, active, pos_profile FROM eet_devices WHERE supplier_id = ? AND id = ? FOR UPDATE',
                    [$supplierId, $deviceId]);
                if (($device['pos_profile'] ?? null) === PosDeviceProfile::Kitchen->value) {
                    throw new QuickReceiptException('pos_kitchen_only', 'Na kuchyňském zařízení nelze otevřít pokladní směnu.', 409);
                }
                if ($device === null || !(bool) $device['active'] || ($device['cash_register_id'] !== null && (int) $device['cash_register_id'] !== $registerId)) {
                    throw QuickReceiptException::validation('Vyberte aktivní zařízení EET pro tuto pokladnu.', 'device_id');
                }
                $activeDevice = $this->row('SELECT id FROM pos_shifts WHERE supplier_id = ? AND active_device_id = ? FOR UPDATE',
                    [$supplierId, $deviceId]);
                if ($activeDevice !== null) {
                    throw new QuickReceiptException('pos_shift_active', 'Zařízení už má otevřenou směnu.', 409);
                }
            }
            if ($this->active($supplierId, $registerId, true) !== null) {
                throw new QuickReceiptException('pos_shift_active', 'Pokladna už má otevřenou směnu.', 409);
            }
            $now = PosShiftCashLedger::utc($this->clock->now());
            $pdo->prepare('INSERT INTO pos_shifts
                (supplier_id, cash_register_id, device_id, opened_at, opened_by, opening_amount, open_request_key, open_request_hash)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$supplierId, $registerId, $deviceId, $now, $userId, $amount, $key, $hash]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->log('pos.shift_opened', $userId, 'pos_shift', $id, [
                'cash_register_id' => $registerId, 'device_id' => $deviceId, 'opening_amount' => $amount,
            ], supplierId: $supplierId);

            return $this->present($this->requireShift($supplierId, $id, true), true);
        });
    }

    public function close(int $supplierId, int $shiftId, int $userId, mixed $countedAmount, mixed $description, mixed $expectedAmount = null): array
    {
        $counted = $this->validAmount($countedAmount, 'counted_amount');
        $note = $this->note($description);
        $clientExpected = $expectedAmount === null ? null : EetValues::amount($expectedAmount, 'expected_amount');
        $registerId = (int) $this->requireShift($supplierId, $shiftId)['cash_register_id'];

        return $this->mutate(function (PDO $pdo) use ($supplierId, $shiftId, $registerId, $userId, $counted, $note, $clientExpected): array {
            $this->requireRegister($supplierId, $registerId, true, false);
            $shift = $this->requireShift($supplierId, $shiftId, true);
            if ($shift['closed_at'] !== null) {
                if ($shift['counted_amount'] === $counted && $shift['close_note'] === $note) {
                    return $this->present($shift, true);
                }
                throw new QuickReceiptException('pos_shift_closed', 'Směna už je uzavřená.', 409);
            }

            $totals = $this->totals($supplierId, $shiftId, false, true);
            $expected = EetValues::toCents($shift['opening_amount']) + $totals['in'] - $totals['out'];
            if ($clientExpected !== null && EetValues::toCents($clientExpected) !== $expected) {
                throw new QuickReceiptException('pos_shift_cash_changed',
                    'Od poslední kontroly přibyl pokladní pohyb. Zkontrolujte aktuální stav a uzavření potvrďte znovu.', 409,
                    ['expected_amount' => EetValues::fromCents($expected)]);
            }
            if (EetValues::toCents($counted) !== $expected && $note === null) {
                throw QuickReceiptException::validation('Při rozdílu hotovosti zadejte důvod uzavření směny.', 'note');
            }
            $closedAt = max($shift['opened_at'], PosShiftCashLedger::utc($this->clock->now()));
            $pdo->prepare('UPDATE pos_shifts SET closed_at = ?, closed_by = ?, incoming_amount = ?, outgoing_amount = ?,
                counted_amount = ?, close_note = ? WHERE supplier_id = ? AND id = ? AND closed_at IS NULL')
                ->execute([$closedAt, $userId, EetValues::fromCents($totals['in']), EetValues::fromCents($totals['out']),
                    $counted, $note, $supplierId, $shiftId]);
            $this->audit->log('pos.shift_closed', $userId, 'pos_shift', $shiftId, [
                'expected_amount' => EetValues::fromCents($expected), 'counted_amount' => $counted,
            ], supplierId: $supplierId);

            return $this->present($this->requireShift($supplierId, $shiftId, true), true);
        });
    }

    /** @return array{shift:array,cash_document_id:int} */
    public function transfer(int $supplierId, int $shiftId, int $userId, string $key, mixed $direction, mixed $value, mixed $description): array
    {
        if (!in_array($direction, ['in', 'out'], true)) {
            throw QuickReceiptException::validation('Vyberte směr převodu hotovosti.', 'direction');
        }
        $amount = $this->validAmount($value, 'amount', true);
        $note = $this->note($description);
        if ($note === null) {
            throw QuickReceiptException::validation('Uveďte popis převodu hotovosti.', 'note');
        }
        $hash = self::hash([$shiftId, $userId, $direction, $amount, $note]);
        $registerId = (int) $this->requireShift($supplierId, $shiftId)['cash_register_id'];

        return $this->mutate(function (PDO $pdo) use ($supplierId, $registerId, $shiftId, $userId, $direction, $amount, $note, $key, $hash): array {
            $this->requireRegister($supplierId, $registerId, true, false);
            $shift = $this->requireShift($supplierId, $shiftId, true);
            $previous = $this->row('SELECT cash_document_id, transfer_request_hash
                FROM pos_shift_cash_movements WHERE supplier_id = ? AND transfer_request_key = ? FOR UPDATE', [$supplierId, $key]);
            if ($previous !== null) {
                self::checkReplay($previous['transfer_request_hash'], $hash);
                return ['shift' => $this->present($shift, true), 'cash_document_id' => (int) $previous['cash_document_id']];
            }
            if ($shift['closed_at'] !== null) {
                throw new QuickReceiptException('pos_shift_closed', 'Směna už je uzavřená.', 409);
            }
            $this->requireRegister($supplierId, $registerId, true);
            $now = EetValues::local($this->clock->now());
            $document = $this->documents->create($supplierId, [
                'register_id' => $registerId,
                'doc_type' => $direction,
                'purpose' => 'transfer',
                'issue_date' => $now->format('Y-m-d'),
                'description' => $note,
                'total_amount' => $amount,
                'vat_mode' => 'none',
            ], $userId);
            $update = $pdo->prepare("UPDATE pos_shift_cash_movements SET transfer_request_key = ?, transfer_request_hash = ?
                WHERE supplier_id = ? AND cash_document_id = ? AND shift_id = ? AND operation = 'post'");
            $update->execute([$key, $hash, $supplierId, (int) $document['id'], $shiftId]);
            if ($update->rowCount() !== 1) {
                throw new \LogicException('Pokladní převod se nepřiřadil do otevřené směny.');
            }
            $this->audit->log('pos.shift_cash_transfer', $userId, 'pos_shift', $shiftId, [
                'cash_document_id' => (int) $document['id'], 'direction' => $direction, 'amount' => $amount,
            ], supplierId: $supplierId);

            return ['shift' => $this->present($shift, true), 'cash_document_id' => (int) $document['id']];
        });
    }

    private function present(array $shift, bool $lock = false): array
    {
        $closed = $shift['closed_at'] !== null;
        $supplierId = (int) $shift['supplier_id'];
        $id = (int) $shift['id'];
        $totals = $closed
            ? ['in' => EetValues::toCents($shift['incoming_amount']), 'out' => EetValues::toCents($shift['outgoing_amount'])]
            : $this->totals($supplierId, $id, false, $lock);
        $late = $closed ? $this->totals($supplierId, $id, true, $lock) : ['in' => 0, 'out' => 0, 'count' => 0];
        $expected = EetValues::toCents($shift['opening_amount']) + $totals['in'] - $totals['out'];

        return [
            'id' => $id,
            'cash_register_id' => (int) $shift['cash_register_id'],
            'device_id' => isset($shift['device_id']) ? (int) $shift['device_id'] : null,
            'status' => $closed ? 'closed' : 'open',
            'opened_at' => PosShiftCashLedger::iso($shift['opened_at']),
            'opened_by' => isset($shift['opened_by']) ? (int) $shift['opened_by'] : null,
            'closed_at' => PosShiftCashLedger::iso($shift['closed_at']),
            'closed_by' => isset($shift['closed_by']) ? (int) $shift['closed_by'] : null,
            'opening_amount' => (string) $shift['opening_amount'],
            'incoming_amount' => EetValues::fromCents($totals['in']),
            'outgoing_amount' => EetValues::fromCents($totals['out']),
            'expected_amount' => EetValues::fromCents($expected),
            'counted_amount' => $shift['counted_amount'],
            'difference_amount' => $closed ? EetValues::fromCents(EetValues::toCents($shift['counted_amount']) - $expected) : null,
            'note' => $shift['close_note'],
            'late_movement_count' => $late['count'],
            'late_net_amount' => EetValues::fromCents($late['in'] - $late['out']),
        ];
    }

    /** @return array{in:int,out:int,count:int} */
    private function totals(int $supplierId, int $shiftId, bool $late, bool $lock): array
    {
        $row = $this->row("SELECT COALESCE(SUM(IF(direction = 'in', amount, 0)), 0) AS cash_in,
            COALESCE(SUM(IF(direction = 'out', amount, 0)), 0) AS cash_out, COUNT(*) AS movement_count
            FROM pos_shift_cash_movements WHERE supplier_id = ? AND shift_id = ? AND is_late = ?"
            . ($lock ? ' FOR UPDATE' : ''), [$supplierId, $shiftId, (int) $late]);
        return [
            'in' => EetValues::toCents((string) $row['cash_in']),
            'out' => EetValues::toCents((string) $row['cash_out']),
            'count' => (int) $row['movement_count'],
        ];
    }

    private function active(int $supplierId, int $registerId, bool $lock = false): ?array
    {
        return $this->row('SELECT * FROM pos_shifts WHERE supplier_id = ? AND active_register_id = ?'
            . ($lock ? ' FOR UPDATE' : ''), [$supplierId, $registerId]);
    }

    private function requireShift(int $supplierId, int $shiftId, bool $lock = false): array
    {
        return $this->row('SELECT * FROM pos_shifts WHERE supplier_id = ? AND id = ?'
            . ($lock ? ' FOR UPDATE' : ''), [$supplierId, $shiftId])
            ?? throw new QuickReceiptException('pos_shift_not_found', 'Směna nebyla nalezena.', 404);
    }

    private function requireRegister(int $supplierId, int $registerId, bool $lock, bool $active = true): void
    {
        $register = $this->ledger->register($supplierId, $registerId, $lock);
        if ($register === null || $register['currency_code'] !== 'CZK' || ($active && !(bool) $register['is_active'])) {
            throw new QuickReceiptException('pos_shift_register', 'Vyberte aktivní korunovou pokladnu.', 422);
        }
    }

    private function row(string $sql, array $params): ?array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function validAmount(mixed $value, string $field, bool $positive = false): string
    {
        $amount = EetValues::amount($value, $field);
        if (EetValues::toCents($amount) < (int) $positive) {
            throw QuickReceiptException::validation('Zadejte platnou částku hotovosti.', $field);
        }
        return $amount;
    }

    private function note(mixed $value): ?string
    {
        if ($value !== null && (!is_string($value) || mb_strlen($value) > 255)) {
            throw QuickReceiptException::validation('Popis může mít nejvýše 255 znaků.', 'note');
        }
        $note = trim($value ?? '');
        return $note === '' ? null : $note;
    }

    private static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private static function checkReplay(string $stored, string $expected): void
    {
        if (!hash_equals($stored, $expected)) {
            throw new QuickReceiptException('idempotency_conflict', 'Stejný klíč už byl použit pro jinou operaci.', 409);
        }
    }

    /** @param callable(PDO):array $operation */
    private function mutate(callable $operation): array
    {
        $pdo = $this->db->pdo();
        try {
            return TransactionFailure::retrying($pdo, static function () use ($pdo, $operation): array {
                $own = !$pdo->inTransaction();
                if ($own) {
                    $pdo->beginTransaction();
                }
                try {
                    $result = $operation($pdo);
                    if ($own) {
                        $pdo->commit();
                    }
                    return $result;
                } catch (\Throwable $e) {
                    if ($own && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            });
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new QuickReceiptException('pos_shift_conflict', 'Jiný požadavek mezitím změnil pokladní směnu.', 409);
            }
            throw $e;
        }
    }
}
