<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mobile;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Eet\EetValues;
use MyInvoice\Service\Stock\StockFifoSalesReader;
use PDO;
use Psr\Clock\ClockInterface;

final class PosSalesReport
{
    private const ZERO = [
        'sales_count' => 0, 'return_count' => 0,
        'sales_total' => '0.00', 'returns_total' => '0.00', 'net_total' => '0.00',
    ];

    private const TOTALS_SQL = "
        COUNT(DISTINCT IF(kind = 'sale', receipt_id, NULL)) AS sales_count,
        COUNT(IF(kind = 'return', 1, NULL)) AS return_count,
        COALESCE(SUM(IF(kind = 'sale', amount, 0)), 0) AS sales_total,
        COALESCE(SUM(IF(kind = 'return', amount, 0)), 0) AS returns_total";

    public function __construct(
        private readonly Connection $db,
        private readonly StockFifoSalesReader $fifo,
        private readonly ClockInterface $clock,
    ) {}

    public function report(int $supplierId, array $query, bool $canReadMargin, bool $canReadStock = false): array
    {
        $today = EetValues::local($this->clock->now());
        $from = self::date($query['from'] ?? $today->format('Y-m-01'), 'from');
        $to = self::date($query['to'] ?? $today->format('Y-m-d'), 'to');
        if ($to < $from || (int) $from->diff($to)->days >= 366) {
            throw QuickReceiptException::validation('Vyberte souvislé období nejvýše 366 dnů.', 'to');
        }
        $deviceId = self::integer($query['device_id'] ?? null, 'device_id', 0);
        $unitId = self::integer($query['unit_id'] ?? null, 'unit_id', 1);
        $warehouseId = $canReadStock ? self::integer($query['warehouse_id'] ?? null, 'warehouse_id', 1) : null;
        $perPage = min(100, self::integer($query['per_page'] ?? 25, 'per_page', 1));
        $page = self::integer($query['page'] ?? 1, 'page', 1);
        $includeMargin = $canReadMargin && ($query['include_margin'] ?? null) === '1';

        [$rows, $params] = self::rowsQuery($supplierId, $from, $to->modify('+1 day'), $deviceId, $unitId, $warehouseId);
        $pdo = $this->db->pdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $totals = self::totals($this->fetch('SELECT ' . self::TOTALS_SQL . ' FROM (' . $rows . ') report', $params)[0]);
            $totalCount = $totals['sales_count'] + $totals['return_count'];
            $pages = max(1, (int) ceil($totalCount / $perPage));
            $page = min($page, $pages);
            $offset = ($page - 1) * $perPage;
            $result = [
                'filters' => [
                    'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
                    'device_id' => $deviceId, 'unit_id' => $unitId, 'warehouse_id' => $warehouseId,
                ],
                'totals' => $totals,
                'channels' => $this->channels($rows, $params),
                'stations' => $this->stations($rows, $params, $supplierId),
                'items' => $this->items($rows, $params, $supplierId, $perPage, $offset),
                'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $totalCount, 'pages' => $pages],
                'lookups' => $this->lookups($supplierId, $canReadStock),
                'can_read_margin' => $canReadMargin,
                'margin' => $includeMargin ? $this->margin($supplierId, $rows, $params) : null,
            ];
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
    }

    /** @return array{string,list<mixed>} */
    private static function rowsQuery(int $supplierId, DateTimeImmutable $from, DateTimeImmutable $until, ?int $device, ?int $unit, ?int $warehouse): array
    {
        $sales = "SELECT 'sale' AS kind, COALESCE(original.id, q.id) AS receipt_id, i.id AS invoice_id, i.varsymbol AS number,
                          e.sale_payment_at AS paid_at, COALESCE(tender.channel COLLATE utf8mb4_unicode_ci, e.channel) AS channel, COALESCE(tender.amount, e.amount) AS amount,
                          COALESCE(original.device_id, q.device_id, e.device_id) AS device_id,
                          COALESCE(IF(e.device_id <=> COALESCE(original.device_id, q.device_id, e.device_id), e.unit_id, NULL), d.unit_id) AS unit_id
                     FROM payment_events e FORCE INDEX (ix_payment_events_sale_payment)
                     STRAIGHT_JOIN quick_receipts q ON q.supplier_id = e.supplier_id AND q.id = (
                          SELECT receipt.id FROM quick_receipts receipt FORCE INDEX (ix_quick_receipts_payment_event)
                           WHERE receipt.supplier_id = e.supplier_id AND receipt.payment_event_id = e.id
                           ORDER BY receipt.id LIMIT 1
                     )
                     LEFT JOIN quick_receipts original ON original.supplier_id = q.supplier_id AND original.id = q.parent_receipt_id
                     JOIN invoices i ON i.supplier_id = q.supplier_id AND i.id = COALESCE(original.invoice_id, q.invoice_id)
                         AND i.invoice_type = 'invoice' AND i.status = 'paid'
                     LEFT JOIN eet_devices d ON d.supplier_id = e.supplier_id AND d.id = COALESCE(original.device_id, q.device_id, e.device_id)
                     LEFT JOIN pos_receipt_tenders tender ON tender.supplier_id = e.supplier_id AND tender.receipt_id = q.id
                    WHERE e.supplier_id = ? AND e.sale_payment_at >= ? AND e.sale_payment_at < ?
                      AND e.kind IN ('payment', 'intent') AND e.payment_order_status IN ('settled', 'operator_confirmed')
                      AND e.accounting_settlement_status = 'settled' AND e.currency = 'CZK' AND e.amount > 0
                      AND (tender.receipt_id IS NULL OR EXISTS (
                          SELECT 1 FROM pos_receipt_tenders part
                           JOIN payment_events booked ON booked.supplier_id = part.supplier_id AND booked.id = part.payment_event_id
                            AND booked.channel = part.channel COLLATE utf8mb4_unicode_ci AND booked.amount = part.amount AND booked.currency = 'CZK'
                            AND booked.kind = 'payment' AND booked.accounting_settlement_status = 'settled'
                            AND booked.payment_order_status IN ('settled', 'operator_confirmed')
                          WHERE part.supplier_id = tender.supplier_id AND part.receipt_id = tender.receipt_id
                          GROUP BY part.receipt_id HAVING COUNT(*) = 2 AND SUM(part.amount) = i.amount_to_pay
                      ))";

        $returns = "SELECT 'return' AS kind, q.id AS receipt_id, i.id AS invoice_id, i.varsymbol AS number,
                            i.paid_at, r.channel, ABS(i.amount_to_pay) AS amount,
                            q.device_id, COALESCE(IF(original_payment.device_id <=> q.device_id, original_payment.unit_id, NULL), d.unit_id) AS unit_id
                       FROM invoices i FORCE INDEX (ix_invoices_type_paid_date)
                       STRAIGHT_JOIN pos_receipt_returns r ON r.supplier_id = i.supplier_id AND r.credit_note_id = i.id
                       JOIN quick_receipts q ON q.supplier_id = r.supplier_id AND q.id = r.receipt_id
                       LEFT JOIN payment_events original_payment ON original_payment.supplier_id = q.supplier_id
                            AND original_payment.id = q.payment_event_id
                       LEFT JOIN eet_devices d ON d.supplier_id = q.supplier_id AND d.id = q.device_id
                      WHERE i.supplier_id = ? AND i.invoice_type = 'credit_note' AND i.status = 'paid'
                        AND i.paid_at >= ? AND i.paid_at < ? AND i.amount_to_pay < 0";
        $params = [$supplierId, $from->format('Y-m-d'), $until->format('Y-m-d')];
        $sql = 'SELECT rows_by_payment.* FROM (' . $sales . ' UNION ALL ' . $returns . ') rows_by_payment';
        $where = [];
        if ($device === 0) {
            $where[] = 'rows_by_payment.device_id IS NULL';
        } elseif ($device !== null) {
            $where[] = 'rows_by_payment.device_id = ?';
        }
        if ($unit !== null) {
            $where[] = 'rows_by_payment.unit_id = ?';
        }
        if ($warehouse !== null) {
            $where[] = "EXISTS (SELECT 1 FROM stock_documents movement
                WHERE movement.supplier_id = ? AND movement.invoice_id = rows_by_payment.invoice_id
                  AND movement.warehouse_id = ? AND movement.status = 'posted'
                  AND ((rows_by_payment.kind = 'sale' AND movement.origin = 'invoice' AND movement.doc_type = 'issue')
                       OR (rows_by_payment.kind = 'return' AND movement.origin = 'credit_note' AND movement.doc_type = 'receipt')))";
        }
        return [
            $sql . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)),
            [...$params, ...$params, ...($device !== null && $device > 0 ? [$device] : []),
                ...($unit !== null ? [$unit] : []), ...($warehouse !== null ? [$supplierId, $warehouse] : [])],
        ];
    }

    private function channels(string $rows, array $params): array
    {
        return array_map(static fn (array $row): array => ['channel' => $row['channel']] + self::totals($row),
            $this->fetch('SELECT channel, ' . self::TOTALS_SQL . ' FROM (' . $rows . ') report
                GROUP BY channel ORDER BY channel', $params));
    }

    private function stations(string $rows, array $params, int $supplierId): array
    {
        $query = 'SELECT grouped.*, d.name AS device_name, u.name AS unit_name
                    FROM (SELECT device_id, unit_id, ' . self::TOTALS_SQL . ' FROM (' . $rows . ') report
                           GROUP BY device_id, unit_id) grouped
                    LEFT JOIN eet_devices d ON d.supplier_id = ? AND d.id = grouped.device_id
                    LEFT JOIN eet_units u ON u.supplier_id = ? AND u.id = grouped.unit_id
                   ORDER BY u.name, d.name, grouped.unit_id, grouped.device_id';
        return array_map(static fn (array $row): array => self::station($row) + self::totals($row),
            $this->fetch($query, [...$params, $supplierId, $supplierId]));
    }

    private function items(string $rows, array $params, int $supplierId, int $limit, int $offset): array
    {
        $query = "SELECT report.*, d.name AS device_name, u.name AS unit_name
                    FROM (SELECT kind, receipt_id, invoice_id, number, paid_at, device_id, unit_id,
                                 IF(COUNT(DISTINCT channel) > 1, 'split', MAX(channel)) AS channel, SUM(amount) AS amount
                            FROM (" . $rows . ") tender_rows
                           GROUP BY kind, receipt_id, invoice_id, number, paid_at, device_id, unit_id) report
                    LEFT JOIN eet_devices d ON d.supplier_id = ? AND d.id = report.device_id
                    LEFT JOIN eet_units u ON u.supplier_id = ? AND u.id = report.unit_id
                   ORDER BY CAST(report.paid_at AS DATE) DESC, report.invoice_id DESC, report.kind LIMIT " . $limit . ' OFFSET ' . $offset;
        return array_map(static fn (array $row): array => [
            'kind' => $row['kind'],
            'receipt_id' => (int) $row['receipt_id'],
            'invoice_id' => (int) $row['invoice_id'],
            'number' => $row['number'],
            'date' => substr((string) $row['paid_at'], 0, 10),
            'channel' => $row['channel'],
            'amount' => bcadd((string) $row['amount'], '0', 2),
        ] + self::station($row), $this->fetch($query, [...$params, $supplierId, $supplierId]));
    }

    private function lookups(int $supplierId, bool $canReadStock): array
    {
        return [
            'devices' => array_map(static fn (array $d): array => [
                'id' => (int) $d['id'], 'code' => $d['code'], 'name' => $d['name'], 'unit_id' => (int) $d['unit_id'],
            ], $this->fetch('SELECT id, code, name, unit_id FROM eet_devices WHERE supplier_id = ? ORDER BY name, id', [$supplierId])),
            'units' => array_map(static fn (array $u): array => ['id' => (int) $u['id'], 'name' => $u['name']],
                $this->fetch('SELECT id, name FROM eet_units WHERE supplier_id = ? ORDER BY name, id', [$supplierId])),
            'warehouses' => $canReadStock ? array_map(
                static fn (array $warehouse): array => ['id' => (int) $warehouse['id'], 'name' => $warehouse['name']],
                $this->fetch('SELECT id, name FROM warehouses WHERE supplier_id = ? ORDER BY name, id', [$supplierId]),
            ) : [],
        ];
    }

    private function margin(int $supplierId, string $rows, array $params): array
    {
        if ($this->fifo->startDate($supplierId) === null) {
            return ['state' => 'unavailable', 'reason' => 'fifo_disabled', 'summary' => null, 'nonstock_lines' => 0];
        }
        $scope = ' FROM (SELECT DISTINCT invoice_id FROM (' . $rows . ') tender_rows) settlement
            STRAIGHT_JOIN invoices i ON i.supplier_id = ? AND i.id = settlement.invoice_id
            STRAIGHT_JOIN invoice_items ii FORCE INDEX (idx_ii_invoice) ON ii.invoice_id = i.id ';
        $params[] = $supplierId;
        $nonstock = (int) $this->fetch("SELECT COUNT(*) AS line_count {$scope}
            WHERE ii.stock_item_id IS NULL AND ii.item_kind = 'standard' AND ii.total_without_vat <> 0", $params)[0]['line_count'];
        $summary = $this->fifo->summaries($scope
            . ' JOIN stock_items si ON si.supplier_id = i.supplier_id AND si.id = ii.stock_item_id
                LEFT JOIN currencies cur ON cur.id = i.currency_id',
            "ii.item_kind = 'standard' AND ii.stock_item_id IS NOT NULL", $params, 'none', [])['summary'];
        $partial = $nonstock + $summary['partial_lines'] + $summary['unavailable_lines'];
        $state = $summary['complete_lines'] === 0 ? 'unavailable' : ($partial > 0 ? 'partial' : 'complete');
        return [
            'state' => $state,
            'reason' => match ($state) {
                'unavailable' => 'no_costs',
                'partial' => 'partial_costs',
                default => null,
            },
            'summary' => $summary,
            'nonstock_lines' => $nonstock,
        ];
    }

    private static function totals(array $row): array
    {
        if ($row === []) {
            return self::ZERO;
        }
        return [
            'sales_count' => (int) $row['sales_count'],
            'return_count' => (int) $row['return_count'],
            'sales_total' => bcadd((string) $row['sales_total'], '0', 2),
            'returns_total' => bcadd((string) $row['returns_total'], '0', 2),
            'net_total' => bcsub((string) $row['sales_total'], (string) $row['returns_total'], 2),
        ];
    }

    private static function station(array $row): array
    {
        return [
            'device_id' => isset($row['device_id']) ? (int) $row['device_id'] : null,
            'device_name' => $row['device_name'],
            'unit_id' => isset($row['unit_id']) ? (int) $row['unit_id'] : null,
            'unit_name' => $row['unit_name'],
        ];
    }

    private static function date(mixed $value, string $field): DateTimeImmutable
    {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, EetValues::zone())
            : false;
        if ($date === false || $date->format('Y-m-d') !== $value || (int) $date->format('Y') < 1000) {
            throw QuickReceiptException::validation('Zadejte platné datum ve formátu RRRR-MM-DD.', $field);
        }
        return $date;
    }

    private static function integer(mixed $value, string $field, int $min): ?int
    {
        if ($value === null) {
            return null;
        }
        $number = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min]])
            : false;
        if ($number === false) {
            throw QuickReceiptException::validation('Zadejte platnou hodnotu filtru.', $field);
        }
        return $number;
    }

    /** @return list<array<string,mixed>> */
    private function fetch(string $sql, array $params): array
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
