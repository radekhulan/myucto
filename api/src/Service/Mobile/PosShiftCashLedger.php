<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Cash\CashException;
use MyInvoice\Service\Eet\EetValues;
use PDO;
use Psr\Clock\ClockInterface;

final class PosShiftCashLedger
{
    public function __construct(private readonly Connection $db, private readonly ClockInterface $clock) {}

    /** @return array<string,mixed>|null */
    public function register(int $supplierId, int $registerId, bool $lock = false): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, currency_code, is_active FROM cash_registers
            WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId, $registerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function recordPosted(int $supplierId, array $doc, ?int $userId, ?string $receivedAt, ?int $existingEventId = null): void
    {
        if ($existingEventId !== null) {
            $stmt = $this->db->pdo()->prepare("SELECT pe.received_at, er.sale_at_offset
                FROM payment_events pe LEFT JOIN eet_records er
                    ON er.supplier_id = pe.supplier_id AND er.payment_event_id = pe.id AND er.kind = 'sale'
                WHERE pe.supplier_id = ? AND pe.id = ? LIMIT 1");
            $stmt->execute([$supplierId, $existingEventId]);
            $original = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($original !== false && $original['received_at'] !== null) {
                $receivedAt = $original['received_at'] . ($original['sale_at_offset'] ?? '');
            }
        }
        $this->record($supplierId, $doc, $userId, 'post', $receivedAt);
    }

    public function recordReversed(int $supplierId, array $doc, ?int $userId): void
    {
        $this->record($supplierId, $doc, $userId, 'reverse', null);
    }

    public function assertMayDelete(int $supplierId, int $documentId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM pos_shift_cash_movements
            WHERE supplier_id = ? AND cash_document_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$supplierId, $documentId]);
        if ($stmt->fetchColumn() !== false) {
            throw new CashException('pos_shift_cash_document', 'Doklad je součástí směny. K opravě použijte storno.', 409);
        }
    }

    public static function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function iso(?string $value): ?string
    {
        return $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function record(int $supplierId, array $doc, ?int $userId, string $operation, ?string $receivedAt): void
    {
        if ($doc['currency_code'] !== 'CZK') {
            return;
        }
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Pokladní pohyb musí mít společnou transakci s dokladem.');
        }

        $registerId = (int) $doc['register_id'];
        $this->register($supplierId, $registerId, true);
        $now = $this->clock->now();
        if ($operation === 'post' && $receivedAt === null && $doc['issue_date'] !== EetValues::local($now)->format('Y-m-d')) {
            return;
        }

        $recorded = self::utc($now);
        $occurred = $receivedAt === null ? $recorded : min($recorded, self::utc(new DateTimeImmutable($receivedAt, EetValues::zone())));
        $stmt = $pdo->prepare('SELECT id, closed_at FROM pos_shifts
            WHERE supplier_id = ? AND cash_register_id = ? AND opened_at <= ?
            ORDER BY opened_at DESC, id DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([$supplierId, $registerId, $occurred]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($shift === false || ($shift['closed_at'] !== null && $occurred >= $shift['closed_at'])) {
            return;
        }

        $in = $doc['doc_type'] === 'in';
        $direction = ($operation === 'post' ? $in : !$in) ? 'in' : 'out';
        $pdo->prepare('INSERT INTO pos_shift_cash_movements
            (supplier_id, shift_id, cash_document_id, operation, doc_type, purpose, direction, amount,
             occurred_at, recorded_at, recorded_by, is_late)
            SELECT cd.supplier_id, ?, cd.id, ?, cd.doc_type, cd.purpose, ?, cd.total_amount, ?, ?, ?, ?
            FROM cash_documents cd WHERE cd.supplier_id = ? AND cd.id = ?
            ON DUPLICATE KEY UPDATE pos_shift_cash_movements.id = pos_shift_cash_movements.id')
            ->execute([
                (int) $shift['id'], $operation, $direction, $occurred, $recorded, $userId, (int) ($shift['closed_at'] !== null),
                $supplierId, (int) $doc['id'],
            ]);
    }
}
