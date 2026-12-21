<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class StockLedgerReader
{
    public const WAREHOUSE_MOVEMENT_SQL = "(d.doc_type <> 'transfer' OR d.warehouse_to_id <> d.warehouse_id)";

    public function __construct(private readonly Connection $db) {}

    public function pairs(int $supplierId, string $date, ?int $warehouseId = null, ?int $categoryId = null): array
    {
        $cte = '';
        $lines = 'stock_document_lines l';
        $params = [];
        if ($categoryId !== null) {
            $cte = 'WITH category_items AS (' . StockValuationCategory::itemIdsSql() . ') ';
            $lines = 'category_items ci STRAIGHT_JOIN stock_document_lines l ON l.stock_item_id = ci.id';
            $params = [$supplierId, $categoryId];
        }
        $warehouseMovement = self::WAREHOUSE_MOVEMENT_SQL;
        $stmt = $this->db->pdo()->prepare($cte . "SELECT DISTINCT warehouse_id, stock_item_id FROM (
            SELECT d.warehouse_id, l.stock_item_id FROM {$lines}
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.doc_date <= ? AND d.status IN ('posted','reversed')
              AND {$warehouseMovement}
            UNION ALL
            SELECT d.warehouse_to_id AS warehouse_id, l.stock_item_id FROM {$lines}
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.doc_date <= ? AND d.status IN ('posted','reversed') AND d.doc_type = 'transfer'
              AND {$warehouseMovement}
        ) legs" . ($warehouseId !== null ? ' WHERE warehouse_id = ?' : '') . ' ORDER BY stock_item_id, warehouse_id');
        array_push($params, $supplierId, $date, $supplierId, $date);
        if ($warehouseId !== null) {
            $params[] = $warehouseId;
        }
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Sloupce řádku knihy společné všem čtení (průběh {@see StockLedgerReplay} čte právě tyto).
     * `$warehouseExpr` je sklad, jehož stav řádek mění (parametr nebo sloupec): u převodky je
     * to pohyb ven ze zdrojového skladu, jinak dovnitř.
     */
    private static function lineColumns(string $warehouseExpr): string
    {
        return "l.id AS line_id, l.document_id, d.doc_type, d.status, l.doc_date,
            l.ledger_booked_at AS booked_at, l.line_no, l.qty, l.unit_cost, l.value_total, l.extra_cost,
            COALESCE(l.doc_date >= s.stock_fifo_accounting_from, 0) AS uses_book_fifo,
            CASE WHEN d.doc_type = 'receipt' THEN 1 WHEN d.doc_type = 'issue' THEN -1 WHEN d.warehouse_id = {$warehouseExpr} THEN -1 ELSE 1 END AS direction,
            EXISTS(SELECT 1 FROM stock_documents o WHERE o.supplier_id = d.supplier_id AND o.reversal_document_id = d.id) AS is_reversal";
    }

    /**
     * Řádky knihy dávky karet (všechny sklady, nebo jen `$warehouseId`) do data `$date`, seřazené
     * podle karty, skladu a pořadí v knize. Volající zajistí, že dávka je malá (součet pohybů karet
     * zná předem), výsledek se drží v paměti celý. Sklad řádku je ve sloupci `wh`, karta v `item_id`.
     *
     * @param list<int> $itemIds
     * @return list<array<string,mixed>>
     */
    public function linesForItems(int $supplierId, array $itemIds, string $date, ?int $warehouseId = null): array
    {
        if ($itemIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $itemIds));
        $legA = $warehouseId !== null ? ' AND d.warehouse_id = ?' : '';
        $legB = $warehouseId !== null ? ' AND d.warehouse_to_id = ?' : '';
        $params = [$supplierId, $date];
        if ($warehouseId !== null) {
            $params[] = $warehouseId;
        }
        array_push($params, $supplierId, $date);
        if ($warehouseId !== null) {
            $params[] = $warehouseId;
        }
        $warehouseMovement = self::WAREHOUSE_MOVEMENT_SQL;
        array_push($params, $supplierId, $date);
        if ($warehouseId !== null) {
            $params[] = $warehouseId;
        }
        $datedWarehouse = $warehouseId !== null ? ' AND p.warehouse_id = ?' : '';
        $stmt = $this->db->pdo()->prepare("SELECT * FROM (
            SELECT l.stock_item_id AS item_id, d.warehouse_id AS wh, " . self::lineColumns('d.warehouse_id') . "
            FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            JOIN supplier s ON s.id = l.supplier_id
            WHERE l.supplier_id = ? AND l.doc_date <= ? AND d.status IN ('posted','reversed') AND l.stock_item_id IN ({$in}){$legA}
              AND {$warehouseMovement}
            UNION ALL
            SELECT l.stock_item_id, d.warehouse_to_id, " . self::lineColumns('d.warehouse_to_id') . "
            FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            JOIN supplier s ON s.id = l.supplier_id
            WHERE l.supplier_id = ? AND l.doc_date <= ? AND d.status IN ('posted','reversed') AND d.doc_type = 'transfer' AND l.stock_item_id IN ({$in}){$legB}
              AND {$warehouseMovement}
            UNION ALL
            SELECT p.stock_item_id, p.warehouse_id, " . self::datedColumns() . "
            FROM stock_dated_cost_parts p
            JOIN stock_dated_cost_adjustments a ON a.supplier_id = p.supplier_id AND a.id = p.adjustment_id
            WHERE p.supplier_id = ? AND p.entry_date <= ? AND p.stock_item_id IN ({$in}) AND p.amount <> 0{$datedWarehouse}
            GROUP BY p.stock_item_id, p.warehouse_id, p.adjustment_id, p.source_line_id, p.entry_date, a.booked_at
            HAVING SUM(p.amount) <> 0
        ) x ORDER BY item_id, wh, doc_date, booked_at, document_id, line_no, line_id");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function page(int $supplierId, int $warehouseId, int $itemId, string $date, ?string $afterDate = null, ?array $cursor = null, int $limit = 2000): array
    {
        $limit = max(1, min(10000, $limit));
        $where = '';
        $params = [$warehouseId, $supplierId, $itemId, $date, $warehouseId, $warehouseId];
        if ($afterDate !== null) {
            $where .= ' AND l.doc_date > ?';
            $params[] = $afterDate;
        }
        if ($cursor !== null) {
            $columns = ['l.doc_date', 'l.ledger_booked_at', 'l.document_id', 'l.line_no', 'l.id'];
            $branches = [];
            foreach ($columns as $index => $column) {
                $terms = [];
                for ($prefix = 0; $prefix < $index; $prefix++) {
                    $terms[] = $columns[$prefix] . ' = ?';
                    $params[] = $cursor[$prefix];
                }
                $terms[] = $column . ' > ?';
                $params[] = $cursor[$index];
                $branches[] = '(' . implode(' AND ', $terms) . ')';
            }
            $where .= ' AND (' . implode(' OR ', $branches) . ')';
        }
        $warehouseMovement = self::WAREHOUSE_MOVEMENT_SQL;
        $stmt = $this->db->pdo()->prepare("SELECT " . self::lineColumns('?') . ",
            si.sku, si.name
            FROM stock_document_lines l FORCE INDEX (idx_sdl_valuation_cursor)
            STRAIGHT_JOIN stock_documents d FORCE INDEX (PRIMARY) ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            STRAIGHT_JOIN stock_items si ON si.id = l.stock_item_id AND si.supplier_id = l.supplier_id
            STRAIGHT_JOIN supplier s ON s.id = l.supplier_id
            WHERE l.supplier_id = ? AND l.stock_item_id = ? AND l.doc_date <= ? AND d.status IN ('posted','reversed')
            AND (d.warehouse_id = ? OR (d.doc_type = 'transfer' AND d.warehouse_to_id = ?))
            AND {$warehouseMovement}
            {$where} ORDER BY l.doc_date, l.ledger_booked_at, l.document_id, l.line_no, l.id LIMIT {$limit}");
        $stmt->execute($params);
        $physical = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $datedParams = [$supplierId, $itemId, $warehouseId, $date];
        $datedWhere = '';
        if ($afterDate !== null) {
            $datedWhere .= ' AND p.entry_date > ?';
            $datedParams[] = $afterDate;
        }
        if ($cursor !== null) {
            $datedWhere .= ' AND p.entry_date >= ? AND (p.entry_date, a.booked_at, -CAST(p.adjustment_id AS SIGNED), 0, p.source_line_id) > (?, ?, ?, ?, ?)';
            array_push($datedParams, $cursor[0], ...$cursor);
        }
        $dated = $this->db->pdo()->prepare("SELECT " . self::datedColumns() . ", si.sku, si.name
            FROM stock_dated_cost_parts p
            JOIN stock_dated_cost_adjustments a ON a.supplier_id = p.supplier_id AND a.id = p.adjustment_id
            JOIN stock_items si ON si.supplier_id = p.supplier_id AND si.id = p.stock_item_id
            WHERE p.supplier_id = ? AND p.stock_item_id = ? AND p.warehouse_id = ? AND p.entry_date <= ? AND p.amount <> 0
            {$datedWhere} GROUP BY p.stock_item_id, p.warehouse_id, p.adjustment_id, p.source_line_id, p.entry_date, a.booked_at, si.sku, si.name
            HAVING SUM(p.amount) <> 0
            ORDER BY doc_date, booked_at, document_id, line_no, line_id LIMIT {$limit}");
        $dated->execute($datedParams);
        $adjustments = $dated->fetchAll(PDO::FETCH_ASSOC);
        if ($adjustments === []) {
            return $physical;
        }
        $rows = [...$physical, ...$adjustments];
        usort($rows, static fn (array $a, array $b): int => self::cursor($a) <=> self::cursor($b));
        return array_slice($rows, 0, $limit);
    }

    public function tryReadValuationRows(int $supplierId, array $rows, string $date, int $limit): ?array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if (!$row['started'] && $row['base_date'] !== $date) {
                $pairs[] = [$row['stock_item_id'], $row['warehouse_id'], $row['base_date']];
            }
        }
        if ($pairs === []) {
            return [];
        }
        $limit = max(1, min(2000, $limit));
        $input = json_encode($pairs, JSON_THROW_ON_ERROR);
        $pairTable = "JSON_TABLE(?, '$[*]' COLUMNS (
            item_id BIGINT UNSIGNED PATH '$[0]', warehouse_id BIGINT UNSIGNED PATH '$[1]', base_date DATE PATH '$[2]'
        )) r";
        $warehouseMovement = self::WAREHOUSE_MOVEMENT_SQL;
        $pdo = $this->db->pdo();
        $physical = $pdo->prepare("SELECT r.item_id, r.warehouse_id, " . self::lineColumns('r.warehouse_id') . "
            FROM {$pairTable}
            STRAIGHT_JOIN stock_document_lines l FORCE INDEX (idx_sdl_valuation_cursor)
                ON l.supplier_id = ? AND l.stock_item_id = r.item_id
            STRAIGHT_JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            STRAIGHT_JOIN stock_items si ON si.id = l.stock_item_id AND si.supplier_id = l.supplier_id
            STRAIGHT_JOIN supplier s ON s.id = l.supplier_id
            WHERE l.doc_date <= ? AND (r.base_date IS NULL OR l.doc_date > r.base_date)
              AND d.status IN ('posted','reversed') AND {$warehouseMovement}
              AND (d.warehouse_id = r.warehouse_id OR (d.doc_type = 'transfer' AND d.warehouse_to_id = r.warehouse_id))
            LIMIT {$limit}");
        $physical->execute([$input, $supplierId, $date]);
        $lines = $physical->fetchAll(PDO::FETCH_ASSOC);
        $remaining = $limit - count($lines);
        if ($remaining === 0) {
            return null;
        }
        $dated = $pdo->prepare("SELECT r.item_id, r.warehouse_id, " . self::datedColumns() . "
            FROM {$pairTable}
            STRAIGHT_JOIN stock_dated_cost_parts p
                ON p.supplier_id = ? AND p.stock_item_id = r.item_id AND p.warehouse_id = r.warehouse_id
            STRAIGHT_JOIN stock_dated_cost_adjustments a ON a.supplier_id = p.supplier_id AND a.id = p.adjustment_id
            STRAIGHT_JOIN stock_items si ON si.supplier_id = p.supplier_id AND si.id = p.stock_item_id
            WHERE p.entry_date <= ? AND (r.base_date IS NULL OR p.entry_date > r.base_date) AND p.amount <> 0
            GROUP BY r.item_id, r.warehouse_id, p.adjustment_id, p.source_line_id, p.entry_date, a.booked_at
            HAVING SUM(p.amount) <> 0 LIMIT {$remaining}");
        $dated->execute([$input, $supplierId, $date]);
        $adjustments = $dated->fetchAll(PDO::FETCH_ASSOC);
        if (count($adjustments) === $remaining) {
            return null;
        }

        $grouped = [];
        foreach ([...$lines, ...$adjustments] as $line) {
            $grouped[$line['item_id']][$line['warehouse_id']][] = $line;
        }
        foreach ($grouped as &$warehouses) {
            foreach ($warehouses as &$movements) {
                usort($movements, static fn (array $a, array $b): int => self::cursor($a) <=> self::cursor($b));
            }
        }
        return $grouped;
    }

    private static function datedColumns(): string
    {
        return "p.source_line_id AS line_id, -CAST(p.adjustment_id AS SIGNED) AS document_id, 'valuation_adjustment' AS doc_type,
            'posted' AS status, p.entry_date AS doc_date, a.booked_at, 0 AS line_no, '0.000' AS qty, '0.000000' AS unit_cost,
            SUM(p.amount) AS value_total, '0.00' AS extra_cost, 0 AS uses_book_fifo, 1 AS direction, 0 AS is_reversal";
    }

    public function stream(int $supplierId, int $warehouseId, int $itemId, string $date, ?string $afterDate = null): \Generator
    {
        $cursor = null;
        do {
            $rows = $this->page($supplierId, $warehouseId, $itemId, $date, $afterDate, $cursor);
            foreach ($rows as $row) {
                yield $row;
            }
            if ($rows !== []) {
                $cursor = self::cursor($rows[array_key_last($rows)]);
            }
        } while (count($rows) === 2000);
    }

    public function affectedDates(int $supplierId, int $warehouseId, int $itemId, string $fromDate): array
    {
        $warehouseMovement = self::WAREHOUSE_MOVEMENT_SQL;
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT l.doc_date FROM stock_document_lines l
            JOIN stock_documents d ON d.id = l.document_id AND d.supplier_id = l.supplier_id
            WHERE l.supplier_id = ? AND l.stock_item_id = ? AND l.doc_date >= ? AND d.status IN ('posted','reversed')
            AND (d.warehouse_id = ? OR (d.doc_type = 'transfer' AND d.warehouse_to_id = ?))
            AND {$warehouseMovement}
            UNION SELECT p.entry_date AS doc_date FROM stock_dated_cost_parts p
             WHERE p.supplier_id = ? AND p.stock_item_id = ? AND p.entry_date >= ? AND p.warehouse_id = ? AND p.amount <> 0");
        $stmt->execute([$supplierId, $itemId, $fromDate, $warehouseId, $warehouseId, $supplierId, $itemId, $fromDate, $warehouseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function cursor(array $line): array
    {
        return [$line['doc_date'], $line['booked_at'], (int) $line['document_id'], (int) $line['line_no'], (int) $line['line_id']];
    }
}
