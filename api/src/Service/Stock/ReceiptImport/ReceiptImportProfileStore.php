<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock\ReceiptImport;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Uložené profily mapování příjmu dodávky ze souboru (per firma). Profil může být výchozí
 * pro dodavatele: u další dodávky téhož dodavatele ho průvodce předvybere. Výchozí profil
 * dodavatele je nejvýše jeden; uložení nového výchozího zruší příznak u ostatních.
 */
final class ReceiptImportProfileStore
{
    private const COLUMNS = 'p.id, p.name, p.vendor_id, p.is_vendor_default, p.version, p.config_json, p.updated_at, c.company_name AS vendor_name';

    public function __construct(private readonly Connection $db) {}

    /** @return list<array<string,mixed>> */
    public function list(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . '
              FROM stock_receipt_import_profiles p
         LEFT JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
             WHERE p.supplier_id = ? ORDER BY p.name, p.id');
        $stmt->execute([$supplierId]);
        return array_map(self::cast(...), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<string,mixed> */
    public function get(int $supplierId, int $id): array
    {
        return $this->find($supplierId, $id)
            ?? throw new ReceiptImportException('profile_not_found', 'Profil importu nenalezen.', 404);
    }

    /** Výchozí profil dodavatele, nebo null. */
    public function defaultForVendor(int $supplierId, int $vendorId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . '
              FROM stock_receipt_import_profiles p
         LEFT JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
             WHERE p.supplier_id = ? AND p.vendor_id = ? AND p.is_vendor_default = 1
             ORDER BY p.id LIMIT 1');
        $stmt->execute([$supplierId, $vendorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::cast($row);
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public function save(int $supplierId, ?int $id, ?int $version, string $name, ?int $vendorId, bool $vendorDefault, array $config): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 150) {
            throw new ReceiptImportException('profile_invalid', 'Název profilu je povinný (nejvýše 150 znaků).');
        }
        if ($id !== null && ($version ?? 0) < 1) {
            throw new ReceiptImportException('profile_invalid', 'Úprava profilu vyžaduje verzi.');
        }
        if ($vendorDefault && $vendorId === null) {
            throw new ReceiptImportException('profile_invalid', 'Výchozí profil musí mít vybraného dodavatele.');
        }
        $config = ReceiptImportProfile::normalize($config);
        $json = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        try {
            if ($vendorId !== null) {
                $stmt = $pdo->prepare('SELECT id FROM clients WHERE supplier_id = ? AND id = ?');
                $stmt->execute([$supplierId, $vendorId]);
                if ($stmt->fetchColumn() === false) {
                    throw new ReceiptImportException('vendor_not_found', 'Dodavatel nenalezen.', 422);
                }
            }
            $stmt = $pdo->prepare('SELECT id FROM stock_receipt_import_profiles WHERE supplier_id = ? AND name = ? AND id <> ?');
            $stmt->execute([$supplierId, $name, $id ?? 0]);
            if ($stmt->fetchColumn() !== false) {
                throw new ReceiptImportException('profile_name_taken', 'Profil se stejným názvem už existuje.', 409);
            }
            if ($id === null) {
                $pdo->prepare('INSERT INTO stock_receipt_import_profiles (supplier_id, name, vendor_id, is_vendor_default, config_json)
                    VALUES (?, ?, ?, ?, ?)')->execute([$supplierId, $name, $vendorId, (int) $vendorDefault, $json]);
                $id = (int) $pdo->lastInsertId();
            } else {
                $stmt = $pdo->prepare('UPDATE stock_receipt_import_profiles
                    SET name = ?, vendor_id = ?, is_vendor_default = ?, config_json = ?, version = version + 1
                    WHERE supplier_id = ? AND id = ? AND version = ?');
                $stmt->execute([$name, $vendorId, (int) $vendorDefault, $json, $supplierId, $id, $version]);
                if ($stmt->rowCount() !== 1) {
                    $this->get($supplierId, $id);
                    throw new ReceiptImportException('profile_version_conflict', 'Profil importu mezitím změnil někdo jiný. Načtěte ho znovu.', 409);
                }
            }
            if ($vendorDefault) {
                $pdo->prepare('UPDATE stock_receipt_import_profiles SET is_vendor_default = 0
                    WHERE supplier_id = ? AND vendor_id = ? AND is_vendor_default = 1 AND id <> ?')
                    ->execute([$supplierId, $vendorId, $id]);
            }
            $saved = $this->get($supplierId, $id);
            if ($owns) {
                $pdo->commit();
            }
            return $saved;
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function delete(int $supplierId, int $id): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM stock_receipt_import_profiles WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new ReceiptImportException('profile_not_found', 'Profil importu nenalezen.', 404);
        }
    }

    private function find(int $supplierId, int $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ' . self::COLUMNS . '
              FROM stock_receipt_import_profiles p
         LEFT JOIN clients c ON c.id = p.vendor_id AND c.supplier_id = p.supplier_id
             WHERE p.supplier_id = ? AND p.id = ?');
        $stmt->execute([$supplierId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::cast($row);
    }

    /** @param array<string,mixed> $row */
    private static function cast(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'vendor_id' => $row['vendor_id'] !== null ? (int) $row['vendor_id'] : null,
            'vendor_name' => $row['vendor_name'] !== null ? (string) $row['vendor_name'] : null,
            'is_vendor_default' => (bool) $row['is_vendor_default'],
            'version' => (int) $row['version'],
            'config' => json_decode((string) $row['config_json'], true, 32, JSON_THROW_ON_ERROR),
            'updated_at' => (string) $row['updated_at'],
        ];
    }
}
