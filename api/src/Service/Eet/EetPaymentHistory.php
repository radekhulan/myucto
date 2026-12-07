<?php

declare(strict_types=1);

namespace MyInvoice\Service\Eet;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use PDO;
use Psr\Clock\ClockInterface;

final class EetPaymentHistory
{
    private const CURRENCY = 'COALESCE(e.original_currency, e.currency)';
    private const AMOUNT = 'COALESCE(e.original_amount, e.amount)';
    private const RECORD_JOIN = "LEFT JOIN eet_records r ON r.supplier_id = e.supplier_id AND r.payment_event_id = e.id
        AND r.kind = CASE WHEN e.kind = 'refund' THEN 'correction' ELSE 'sale' END";

    public function __construct(private readonly Connection $db, private readonly ClockInterface $clock) {}

    /** @param array<string,mixed> $filters */
    public function list(int $supplierId, array $filters): array
    {
        [$where, $parameters] = $this->criteria($supplierId, $filters);
        $limit = self::positiveInteger($filters, 'limit', 100) ?? 50;
        if (array_key_exists('cursor', $filters)) {
            [$at, $id] = self::decodeCursor($filters['cursor']);
            $where .= ' AND (e.sale_payment_at < ? OR (e.sale_payment_at = ? AND e.id < ?))';
            array_push($parameters, $at, $at, $id);
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT e.id, e.public_id, e.kind, e.origin, e.sale_payment_at, e.channel, e.payment_method,
                    e.device_id, e.unit_id, e.eet_decision, original.public_id AS corrects_public_id,
                    i.id AS document_invoice_id, i.varsymbol AS document_invoice_number,
                    r.id AS record_id, r.status AS record_status, r.pok, '
                . self::CURRENCY . ' AS sale_currency, ' . self::AMOUNT . ' AS sale_amount
               FROM payment_events e ' . self::RECORD_JOIN . '
               LEFT JOIN payment_events original ON original.id = e.corrects_event_id AND original.supplier_id = e.supplier_id
               LEFT JOIN invoices i ON i.id = e.invoice_id AND i.supplier_id = e.supplier_id
              WHERE ' . $where . ' ORDER BY e.sale_payment_at DESC, e.id DESC LIMIT ' . ($limit + 1),
        );
        $stmt->execute($parameters);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = $rows[array_key_last($rows)];
            $next = rtrim(strtr(base64_encode($last['sale_payment_at'] . '|' . $last['id']), '+/', '-_'), '=');
        }

        $allocationEvents = [];
        foreach ($rows as $row) {
            if ($row['origin'] === 'cash_document' || $row['kind'] === 'refund' || $row['document_invoice_id'] === null) {
                $allocationEvents[] = (int) $row['id'];
            }
        }
        $allocationDocuments = $this->allocationDocuments($supplierId, $allocationEvents);

        return [
            'items' => array_map(static function (array $row) use ($allocationDocuments): array {
                $invoice = $row['document_invoice_id'] !== null
                    ? ['kind' => 'invoice', 'id' => (int) $row['document_invoice_id'], 'number' => $row['document_invoice_number']]
                    : null;
                return [
                    'payment_event_id' => $row['public_id'],
                    'kind' => $row['kind'],
                    'paid_at' => EetValues::iso($row['sale_payment_at']),
                    'amount' => (string) $row['sale_amount'],
                    'currency' => $row['sale_currency'],
                    'channel' => $row['channel'],
                    'payment_method' => $row['payment_method'],
                    'device_id' => $row['device_id'] !== null ? (int) $row['device_id'] : null,
                    'unit_id' => $row['unit_id'] !== null ? (int) $row['unit_id'] : null,
                    'document' => $allocationDocuments[(int) $row['id']] ?? $invoice,
                    'corrects_payment_event_id' => $row['corrects_public_id'],
                    'eet_decision' => $row['eet_decision'],
                    'eet' => $row['record_id'] !== null
                        ? ['record_id' => (int) $row['record_id'], 'status' => $row['record_status'], 'pok' => $row['pok']]
                        : null,
                ];
            }, $rows),
            'next_cursor' => $next,
        ];
    }

    /** @param array<string,mixed> $filters */
    public function summary(int $supplierId, array $filters): array
    {
        [$where, $parameters, $from, $to, $deviceId] = $this->criteria($supplierId, $filters);
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::CURRENCY . ' AS sale_currency, e.channel, r.status,
                    COUNT(*) AS cnt, SUM(' . self::AMOUNT . ') AS total
               FROM payment_events e ' . self::RECORD_JOIN . '
              WHERE ' . $where . '
              GROUP BY sale_currency, e.channel, r.status
              ORDER BY sale_currency, e.channel IS NULL, e.channel, r.status',
        );
        $stmt->execute($parameters);

        $count = 0;
        $totals = [];
        $channels = [];
        $statuses = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $currency = $row['sale_currency'];
            $channelKey = $currency . ':' . ($row['channel'] ?? '');
            $statusKey = $row['status'] ?? '';
            $rowCount = (int) $row['cnt'];
            $rowTotal = (string) $row['total'];
            $count += $rowCount;
            $totals[$currency] ??= ['currency' => $currency, 'count' => 0, 'total' => '0.00'];
            $channels[$channelKey] ??= ['currency' => $currency, 'channel' => $row['channel'], 'count' => 0, 'total' => '0.00'];
            $statuses[$statusKey] ??= ['status' => $row['status'], 'count' => 0];
            $totals[$currency]['count'] += $rowCount;
            $totals[$currency]['total'] = bcadd($totals[$currency]['total'], $rowTotal, 2);
            $channels[$channelKey]['count'] += $rowCount;
            $channels[$channelKey]['total'] = bcadd($channels[$channelKey]['total'], $rowTotal, 2);
            $statuses[$statusKey]['count'] += $rowCount;
        }
        ksort($statuses);

        return [
            'from' => $from,
            'to' => $to,
            'device_id' => $deviceId,
            'count' => $count,
            'totals' => array_values($totals),
            'by_channel' => array_values($channels),
            'by_eet_status' => array_values($statuses),
        ];
    }

    /**
     * @param list<int> $eventIds
     * @return array<int,array{kind:string,id:int,number:?string}>
     */
    private function allocationDocuments(int $supplierId, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($eventIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT a.payment_event_id, c.id AS cash_id, c.doc_number, i.id AS invoice_id, i.varsymbol
               FROM payment_event_allocations a
               LEFT JOIN cash_documents c ON c.id = a.cash_document_id AND c.supplier_id = a.supplier_id
               LEFT JOIN invoices i ON i.id = a.invoice_id AND i.supplier_id = a.supplier_id
              WHERE a.supplier_id = ? AND a.payment_event_id IN ({$marks}) AND (c.id IS NOT NULL OR i.id IS NOT NULL)
              ORDER BY a.payment_event_id, c.id IS NULL, a.id",
        );
        $stmt->execute([$supplierId, ...$eventIds]);
        $documents = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $documents[(int) $row['payment_event_id']] ??= $row['cash_id'] !== null
                ? ['kind' => 'cash_document', 'id' => (int) $row['cash_id'], 'number' => $row['doc_number']]
                : ['kind' => 'invoice', 'id' => (int) $row['invoice_id'], 'number' => $row['varsymbol']];
        }
        return $documents;
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{string,list<int|string>,string,string,?int}
     */
    private function criteria(int $supplierId, array $filters): array
    {
        $from = self::date($filters, 'from');
        $to = self::date($filters, 'to');
        $from ??= $to ?? EetValues::local($this->clock->now())->format('Y-m-d');
        $to ??= $from;
        if ($to < $from) {
            throw EetCommandException::validation('Konec období nesmí předcházet začátku.', 'to');
        }
        $deviceId = self::positiveInteger($filters, 'device_id');
        $where = "e.supplier_id = ? AND e.sale_payment_at >= ? AND e.sale_payment_at <= ?
            AND e.kind IN ('payment', 'refund') AND e.payment_order_status IN ('operator_confirmed', 'settled')
            AND e.contact_context IN ('in_person', 'on_premises', 'in_vehicle') AND e.origin <> 'bank_reconciliation'";
        $parameters = [$supplierId, $from . ' 00:00:00.000000', $to . ' 23:59:59.999999'];
        if ($deviceId !== null) {
            $where .= ' AND e.device_id = ?';
            $parameters[] = $deviceId;
        }
        return [$where, $parameters, $from, $to, $deviceId];
    }

    /** @param array<string,mixed> $filters */
    private static function date(array $filters, string $field): ?string
    {
        if (!array_key_exists($field, $filters)) {
            return null;
        }
        $value = $filters[$field];
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw EetCommandException::validation('Datum musí být ve formátu RRRR-MM-DD.', $field);
        }
        return $value;
    }

    /** @param array<string,mixed> $filters */
    private static function positiveInteger(array $filters, string $field, int $max = PHP_INT_MAX): ?int
    {
        if (!array_key_exists($field, $filters)) {
            return null;
        }
        $value = $filters[$field];
        $number = is_string($value) || is_int($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]])
            : false;
        if ($number === false) {
            throw EetCommandException::validation('Neplatná číselná hodnota.', $field);
        }
        return $number;
    }

    /** @return array{string,int} */
    private static function decodeCursor(mixed $cursor): array
    {
        $raw = is_string($cursor) && strlen($cursor) <= 64 && preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) === 1
            ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        if ($raw !== false && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6})\|([1-9]\d*)$/D', $raw, $matches) === 1) {
            $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $matches[1], EetValues::zone());
            $id = filter_var($matches[2], FILTER_VALIDATE_INT);
            if ($at !== false && $at->format('Y-m-d H:i:s.u') === $matches[1] && $id !== false) {
                return [$matches[1], $id];
            }
        }
        throw EetCommandException::validation('Neplatný kurzor stránkování.', 'cursor');
    }
}
