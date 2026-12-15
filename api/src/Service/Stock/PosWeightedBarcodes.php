<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\StockItemRepository;
use MyInvoice\Support\Pagination;
use PDO;
use PDOException;

final class PosWeightedBarcodes
{
    private const WEIGHT_FACTORS = [
        [0, 5, 1, 6, 2, 7, 3, 8, 4, 9],
        [0, 2, 4, 6, 8, 9, 1, 3, 5, 7],
        [0, 5, 9, 4, 8, 3, 7, 2, 6, 1],
    ];
    private const WEIGHT_DIGIT = [0, 9, 7, 5, 3, 1, 8, 6, 4, 2];

    private const ELIGIBLE = "si.is_active = 1 AND si.lifecycle_status = 'ready'
        AND si.is_stocked = 1 AND si.tracking_mode = 'none' AND si.item_type <> 'service'
        AND si.unit IN ('kg', 'g') AND ps.stock_item_id IS NULL";

    public function __construct(
        private readonly Connection $db,
        private readonly StockItemRepository $items,
    ) {}

    public function list(int $supplierId, int $page): array
    {
        $limit = 20;
        $count = $this->db->pdo()->prepare('SELECT COUNT(*) FROM pos_weighted_barcodes WHERE supplier_id = ?');
        $count->execute([$supplierId]);
        $total = (int) $count->fetchColumn();
        $page = max(1, min($page, (int) ceil($total / $limit)));
        $offset = ($page - 1) * $limit;
        $stmt = $this->db->pdo()->prepare(
            'SELECT w.prefix, w.plu, w.verify_weight_digit, si.sku, si.name, si.unit,
                (' . self::ELIGIBLE . ') AS eligible
             FROM pos_weighted_barcodes w
             JOIN stock_items si ON si.supplier_id = w.supplier_id AND si.id = w.stock_item_id
             LEFT JOIN product_sets ps ON ps.supplier_id = si.supplier_id AND ps.stock_item_id = si.id
             WHERE w.supplier_id = ? ORDER BY w.prefix, w.plu LIMIT ' . $limit . ' OFFSET ' . $offset,
        );
        $stmt->execute([$supplierId]);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($data as &$row) {
            $row['verify_weight_digit'] = (bool) $row['verify_weight_digit'];
            $row['eligible'] = (bool) $row['eligible'];
        }
        unset($row);
        return Pagination::envelope($data, $total, $page, $limit);
    }

    public function add(int $supplierId, mixed $prefix, mixed $plu, mixed $sku, mixed $verify): void
    {
        self::validateKey($prefix, $plu);
        if (!is_string($sku) || trim($sku) === '' || mb_strlen($sku) > 50 || !is_bool($verify)) {
            throw new StockException('pos_weighted_item_invalid', 'Zvolte aktivní skladovou kartu s jednotkou kg nebo g.');
        }
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO pos_weighted_barcodes (supplier_id, prefix, plu, stock_item_id, verify_weight_digit)
             SELECT si.supplier_id, ?, ?, si.id, ?
             FROM stock_items si
             LEFT JOIN product_sets ps ON ps.supplier_id = si.supplier_id AND ps.stock_item_id = si.id
             WHERE si.supplier_id = ? AND si.sku = ? AND ' . self::ELIGIBLE,
        );
        try {
            $stmt->execute([$prefix, $plu, (int) $verify, $supplierId, trim($sku)]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
            throw new StockException('pos_weighted_mapping_exists', 'Tato předpona a PLU už mají přiřazenou kartu.', 409);
        }
        if ($stmt->rowCount() !== 1) {
            throw new StockException('pos_weighted_item_invalid', 'Zvolte aktivní skladovou kartu s jednotkou kg nebo g.');
        }
    }

    public function remove(int $supplierId, string $prefix, string $plu): void
    {
        self::validateKey($prefix, $plu);
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM pos_weighted_barcodes WHERE supplier_id = ? AND prefix = ? AND plu = ?',
        );
        $stmt->execute([$supplierId, $prefix, $plu]);
    }

    public function match(int $supplierId, string $code): ?array
    {
        if (!preg_match('/\A(28|29)([0-9]{4})([0-9])([0-9]{5})([0-9])\z/', $code, $parts)) {
            return null;
        }
        [, $prefix, $plu, $inner, $grams, $external] = $parts;
        $stmt = $this->db->pdo()->prepare(
            'SELECT w.stock_item_id, w.verify_weight_digit, (' . self::ELIGIBLE . ') AS eligible
             FROM pos_weighted_barcodes w
             JOIN stock_items si ON si.supplier_id = w.supplier_id AND si.id = w.stock_item_id
             LEFT JOIN product_sets ps ON ps.supplier_id = si.supplier_id AND ps.stock_item_id = si.id
             WHERE w.supplier_id = ? AND w.prefix = ? AND w.plu = ?',
        );
        $stmt->execute([$supplierId, $prefix, $plu]);
        $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($mapping === false) {
            return null;
        }
        $requiredInner = $mapping['verify_weight_digit'] ? self::weightDigit($grams) : 0;
        if ((int) $grams === 0 || (int) $external !== self::eanDigit($code) || (int) $inner !== $requiredInner) {
            throw new StockException('pos_weighted_barcode_invalid', 'Vážený kód obsahuje neplatný údaj o hmotnosti nebo kontrolní číslici.');
        }
        $item = $mapping['eligible'] ? $this->items->searchRowById($supplierId, (int) $mapping['stock_item_id']) : null;
        if ($item === null || !$item['is_stocked'] || $item['tracking_mode'] !== 'none'
            || $item['item_type'] === 'service' || !in_array(strtolower($item['unit']), ['g', 'kg'], true)) {
            throw new StockException('pos_weighted_item_invalid', 'Zvolte aktivní skladovou kartu s jednotkou kg nebo g.');
        }

        $item['matched_tracking'] = null;
        $item['scan_quantity'] = strtolower($item['unit']) === 'kg'
            ? intdiv((int) $grams, 1000) . '.' . substr($grams, -3)
            : (string) (int) $grams;
        return $item;
    }

    private static function validateKey(mixed $prefix, mixed $plu): void
    {
        if (!in_array($prefix, ['28', '29'], true) || !is_string($plu) || !preg_match('/\A[0-9]{4}\z/', $plu)) {
            throw new StockException('pos_weighted_key_invalid', 'Zadejte předponu 28 nebo 29 a čtyřmístné PLU.');
        }
    }

    private static function weightDigit(string $grams): int
    {
        $systems = [0, 1, 2, 0, 1];
        $sum = 0;
        foreach ($systems as $index => $factor) {
            $sum += self::WEIGHT_FACTORS[$factor][(int) $grams[$index]];
        }
        return self::WEIGHT_DIGIT[(10 - $sum % 10) % 10];
    }

    private static function eanDigit(string $code): int
    {
        $sum = 0;
        for ($index = 0; $index < 12; ++$index) {
            $sum += (int) $code[$index] * ($index % 2 === 0 ? 1 : 3);
        }
        return (10 - $sum % 10) % 10;
    }
}
