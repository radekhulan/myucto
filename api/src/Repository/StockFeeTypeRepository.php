<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Repository pro stock_fee_types — číselník poplatků (autorský/recyklační/WEEE)
 * (Epic ESHOP). Per tenant (supplier_id); UNIQUE (supplier_id, code).
 * vat_rate_id určuje DPH režim poplatku (FK vat_rates).
 *
 * is_recycling_fee zapíná řádek recyklačního příspěvku na vydané faktuře (2408,
 * {@see \MyInvoice\Service\Invoice\RecyclingFeeLines}); rate_basis říká, jestli je
 * sazba na kartě za kus, nebo za kg hmotnosti karty.
 */
final class StockFeeTypeRepository
{
    private const COLUMNS = 'id, supplier_id, code, name, vat_rate_id, is_recycling_fee, rate_basis, collective_category, archived';

    public function __construct(private readonly Connection $db) {}

    public function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM stock_fee_types WHERE supplier_id = ? AND id = ?'
        );
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::cast($row);
    }

    public function findByCode(int $supplierId, string $code): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM stock_fee_types WHERE supplier_id = ? AND code = ?'
        );
        $stmt->execute([$supplierId, $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::cast($row);
    }

    /** @return list<array<string,mixed>> */
    public function listForSupplier(int $supplierId, bool $activeOnly = false): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM stock_fee_types WHERE supplier_id = ?';
        if ($activeOnly) {
            $sql .= ' AND archived = 0';
        }
        $sql .= ' ORDER BY name ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([$supplierId]);
        return array_map([self::class, 'cast'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @param array{code:string, name:string, vat_rate_id?:?int, is_recycling_fee?:bool, rate_basis?:string, collective_category?:?string, archived?:bool} $data
     */
    public function insert(int $supplierId, array $data): int
    {
        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO stock_fee_types (supplier_id, code, name, vat_rate_id, is_recycling_fee, rate_basis, collective_category, archived)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $supplierId,
            (string) $data['code'],
            (string) $data['name'],
            isset($data['vat_rate_id']) ? (int) $data['vat_rate_id'] : null,
            (int) ($data['is_recycling_fee'] ?? false),
            self::rateBasis($data['rate_basis'] ?? null),
            self::category($data['collective_category'] ?? null),
            (int) ($data['archived'] ?? false),
        ]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array{code:string, name:string, vat_rate_id?:?int, is_recycling_fee?:bool, rate_basis?:string, collective_category?:?string, archived?:bool} $data
     */
    public function update(int $supplierId, int $id, array $data): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE stock_fee_types SET code = ?, name = ?, vat_rate_id = ?, is_recycling_fee = ?, rate_basis = ?,
                    collective_category = ?, archived = ?
              WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([
            (string) $data['code'],
            (string) $data['name'],
            isset($data['vat_rate_id']) ? (int) $data['vat_rate_id'] : null,
            (int) ($data['is_recycling_fee'] ?? false),
            self::rateBasis($data['rate_basis'] ?? null),
            self::category($data['collective_category'] ?? null),
            (int) ($data['archived'] ?? false),
            $id,
            $supplierId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Používá poplatek aspoň jedna karta, nebo řádek faktury? (blokuje hard delete)
     * Řádek faktury nese typ kvůli souhrnu příspěvků za období, smazání by ho osiřelo.
     */
    public function isReferenced(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT EXISTS (
                SELECT 1 FROM stock_item_fees WHERE supplier_id = ? AND fee_type_id = ?
             ) OR EXISTS (
                SELECT 1 FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                 WHERE ii.fee_type_id = ? AND i.supplier_id = ?
             )'
        );
        $stmt->execute([$supplierId, $id, $id, $supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public function delete(int $supplierId, int $id): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM stock_fee_types WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<string,mixed> */
    private static function cast(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['supplier_id'] = (int) $r['supplier_id'];
        $r['vat_rate_id'] = $r['vat_rate_id'] !== null ? (int) $r['vat_rate_id'] : null;
        $r['is_recycling_fee'] = (bool) $r['is_recycling_fee'];
        $r['rate_basis'] = (string) $r['rate_basis'];
        $r['archived'] = (bool) $r['archived'];
        return $r;
    }

    private static function rateBasis(mixed $value): string
    {
        return $value === 'kg' ? 'kg' : 'piece';
    }

    private static function category(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : mb_substr($value, 0, 60);
    }
}
