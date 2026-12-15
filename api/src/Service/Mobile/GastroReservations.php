<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use DateTimeZone;
use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class GastroReservations
{
    private const int PAGE_SIZE = 60;
    private const int MAX_MINUTES = 720;
    private const string LOCAL_TIME = 'Europe/Prague';

    public function __construct(private readonly Connection $db) {}

    /** @return array{reservations:list<array<string,mixed>>,has_more:bool} */
    public function day(int $supplierId, mixed $rawDay, mixed $rawPage = null, mixed $rawTableId = null): array
    {
        $day = self::date($rawDay ?? (new DateTimeImmutable('now', new DateTimeZone(self::LOCAL_TIME)))->format('Y-m-d'));
        $page = $rawPage === null ? 1 : GastroOrders::positiveInt($rawPage, 'page');
        if ($page > 10000) throw QuickReceiptException::validation('Stránka je mimo rozsah.', 'page');
        $tableId = $rawTableId === null ? null : GastroOrders::positiveInt($rawTableId, 'table_id');
        $offset = ($page - 1) * self::PAGE_SIZE;
        $fetchLimit = self::PAGE_SIZE + 1;
        $sql = 'SELECT r.*, t.label, t.zone
                  FROM pos_gastro_reservations r
                  JOIN pos_gastro_tables t ON t.supplier_id = r.supplier_id AND t.id = r.table_id
                 WHERE r.supplier_id = ? AND r.starts_at >= ? AND r.starts_at < ? AND r.ends_at > ?';
        $params = [$supplierId, self::utc($day->setTimestamp($day->getTimestamp() - self::MAX_MINUTES * 60)),
            self::utc($day->modify('+1 day')), self::utc($day)];
        if ($tableId !== null) {
            $sql .= ' AND r.table_id = ?';
            $params[] = $tableId;
        }
        $query = $this->db->pdo()->prepare($sql . " ORDER BY r.starts_at, r.id LIMIT $fetchLimit OFFSET $offset");
        $query->execute($params);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > self::PAGE_SIZE;
        if ($hasMore) array_pop($rows);
        return ['reservations' => array_map(self::present(...), $rows), 'has_more' => $hasMore];
    }

    /** @param array<string,mixed> $input */
    public function book(int $supplierId, int $userId, array $input): array
    {
        $tableId = GastroOrders::positiveInt($input['table_id'] ?? null, 'table_id');
        $guests = GastroOrders::positiveInt($input['guests'] ?? null, 'guests');
        $minutes = GastroOrders::positiveInt($input['duration_minutes'] ?? null, 'duration_minutes');
        if ($guests > 99) throw QuickReceiptException::validation('Rezervace může mít nejvýše 99 hostů.', 'guests');
        if ($minutes < 15 || $minutes > self::MAX_MINUTES) {
            throw QuickReceiptException::validation('Délka rezervace musí být mezi 15 a 720 minutami.', 'duration_minutes');
        }
        $start = self::time($input['starts_at'] ?? null);
        $end = $start->setTimestamp($start->getTimestamp() + $minutes * 60);
        $startUtc = self::utc($start);
        $endUtc = self::utc($end);
        $name = self::guestName($input['guest_name'] ?? null);
        $phone = self::phone($input['guest_phone'] ?? null);
        $requestKey = $input['request_key'] ?? null;
        if (!is_string($requestKey) || preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $requestKey) !== 1) {
            throw QuickReceiptException::validation('Chybí platný identifikátor vytvoření rezervace.', 'request_key');
        }
        $hash = hash('sha256', json_encode([$startUtc, $endUtc, $guests, $name, $phone], JSON_THROW_ON_ERROR));

        return $this->transaction(function (PDO $pdo) use (
            $supplierId, $userId, $tableId, $requestKey, $hash, $start, $startUtc, $endUtc, $guests, $name, $phone,
        ): array {
            $table = self::lockTable($pdo, $supplierId, $tableId);
            $previous = $pdo->prepare(
                'SELECT * FROM pos_gastro_reservations WHERE supplier_id = ? AND table_id = ? AND request_key = ? FOR UPDATE'
            );
            $previous->execute([$supplierId, $tableId, $requestKey]);
            $existing = $previous->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false) {
                if (!hash_equals($existing['request_hash'], $hash)) {
                    throw new QuickReceiptException('gastro_reservation_request_conflict', 'Tento požadavek už byl použit pro jinou rezervaci.', 409);
                }
                return self::present($existing + $table);
            }

            $overlap = $pdo->prepare(
                "SELECT id
                   FROM pos_gastro_reservations
                  WHERE supplier_id = ? AND table_id = ? AND status IN ('booked', 'arrived')
                    AND starts_at >= ? AND starts_at < ? AND ends_at > ?
                  LIMIT 1 FOR UPDATE"
            );
            $overlap->execute([$supplierId, $tableId, self::utc($start->setTimestamp($start->getTimestamp() - self::MAX_MINUTES * 60)),
                $endUtc, $startUtc]);
            if ($overlap->fetchColumn() !== false) {
                throw new QuickReceiptException('gastro_reservation_overlap', 'Stůl je v tomto čase už rezervovaný.', 409);
            }

            $insert = $pdo->prepare(
                'INSERT INTO pos_gastro_reservations
                    (supplier_id, table_id, request_key, request_hash, starts_at, ends_at, guests, guest_name, guest_phone, created_by, changed_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$supplierId, $tableId, $requestKey, $hash, $startUtc, $endUtc, $guests, $name, $phone, $userId, $userId]);
            $id = (int) $pdo->lastInsertId();

            return self::present(self::find($pdo, $supplierId, $id) + $table);
        });
    }

    public function transition(int $supplierId, int $userId, int $id, string $next): array
    {
        $tableId = (int) self::find($this->db->pdo(), $supplierId, $id)['table_id'];

        return $this->transaction(function (PDO $pdo) use ($supplierId, $userId, $id, $next, $tableId): array {
            $table = self::lockTable($pdo, $supplierId, $tableId);
            $current = self::find($pdo, $supplierId, $id, true);
            if ($current['status'] === $next) return self::present($current + $table);
            $allowed = match ($current['status']) {
                'booked' => ['arrived', 'cancelled'],
                'arrived' => ['completed', 'cancelled'],
                default => [],
            };
            if (!in_array($next, $allowed, true)) {
                throw new QuickReceiptException('gastro_reservation_status_conflict', 'Stav rezervace se změnil. Obnovte seznam.', 409);
            }

            $update = $pdo->prepare('UPDATE pos_gastro_reservations SET status = ?, changed_by = ? WHERE supplier_id = ? AND id = ?');
            $update->execute([$next, $userId, $supplierId, $id]);
            $current['status'] = $next;
            return self::present($current + $table);
        });
    }

    private function transaction(callable $work): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $result = $work($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private static function lockTable(PDO $pdo, int $supplierId, int $tableId): array
    {
        $statement = $pdo->prepare('SELECT label, zone FROM pos_gastro_tables WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $statement->execute([$supplierId, $tableId]);
        $table = $statement->fetch(PDO::FETCH_ASSOC);
        if ($table === false) throw new QuickReceiptException('gastro_table_missing', 'Stůl nebyl nalezen.', 404);
        return $table;
    }

    private static function find(PDO $pdo, int $supplierId, int $id, bool $lock = false): array
    {
        $statement = $pdo->prepare('SELECT * FROM pos_gastro_reservations WHERE supplier_id = ? AND id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$supplierId, $id]);
        $reservation = $statement->fetch(PDO::FETCH_ASSOC);
        if ($reservation === false) throw new QuickReceiptException('gastro_reservation_missing', 'Rezervace nebyla nalezena.', 404);
        return $reservation;
    }

    private static function present(array $row): array
    {
        $utc = new DateTimeZone('UTC');
        $local = new DateTimeZone(self::LOCAL_TIME);
        return [
            'id' => (int) $row['id'], 'table_id' => (int) $row['table_id'],
            'label' => $row['label'], 'zone' => $row['zone'],
            'starts_at' => (new DateTimeImmutable($row['starts_at'], $utc))->setTimezone($local)->format(DATE_ATOM),
            'ends_at' => (new DateTimeImmutable($row['ends_at'], $utc))->setTimezone($local)->format(DATE_ATOM),
            'guests' => (int) $row['guests'], 'status' => $row['status'],
            'guest_name' => $row['guest_name'], 'guest_phone' => $row['guest_phone'],
        ];
    }

    private static function date(mixed $value): DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(self::LOCAL_TIME));
            if ($date !== false && $date->format('Y-m-d') === $value) return $date;
        }
        throw QuickReceiptException::validation('Zadejte platný den rezervace.', 'day');
    }

    private static function time(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $value) !== 1) {
            throw QuickReceiptException::validation('Zadejte platný začátek rezervace.', 'starts_at');
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(self::LOCAL_TIME));
        if ($time === false || $time->format('Y-m-d\TH:i') !== $value) {
            throw QuickReceiptException::validation('Zadejte platný začátek rezervace.', 'starts_at');
        }
        foreach ([-3600, 3600] as $shift) {
            if ($time->setTimestamp($time->getTimestamp() + $shift)->format('Y-m-d\TH:i') === $value) {
                throw QuickReceiptException::validation('Při změně času zvolte jednoznačný začátek rezervace.', 'starts_at');
            }
        }
        return $time;
    }

    private static function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function guestName(mixed $value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/[\p{Cc}]/u', $name) !== 0) {
            throw QuickReceiptException::validation('Zadejte jméno pro rezervaci do 120 znaků.', 'guest_name');
        }
        return $name;
    }

    private static function phone(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) return null;
        if (!is_string($value) || preg_match('/^[0-9+ ().-]{4,32}$/D', trim($value)) !== 1
            || preg_match('/[0-9]/', $value) !== 1) {
            throw QuickReceiptException::validation('Telefon obsahuje nepovolený znak nebo má nesprávnou délku.', 'guest_phone');
        }
        return trim($value);
    }
}
