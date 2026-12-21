<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class StockAccountingTaxSettings
{
    private const BASELINE = '1000-01-01';

    public static function flagSql(string $supplier, string $date): string
    {
        return "COALESCE((SELECT f.enabled FROM stock_accounting_tax_settings f
                WHERE f.supplier_id=$supplier AND f.starts_on<=$date ORDER BY f.starts_on DESC LIMIT 1),
            (SELECT tax_company.stock_a_tax FROM supplier tax_company WHERE tax_company.id=$supplier))";
    }

    public static function appliesSql(string $supplier, string $date): string
    {
        return '(' . self::flagSql($supplier, $date) . " = 1
            AND (SELECT m.method FROM stock_accounting_methods m WHERE m.supplier_id=$supplier
                AND m.starts_on<=$date ORDER BY m.starts_on DESC LIMIT 1) = 'A'
            AND EXISTS (SELECT 1 FROM supplier tax_company WHERE tax_company.id=$supplier
                AND tax_company.stock_enabled=1 AND tax_company.accounting_enabled=1 AND tax_company.accounting_mode='double_entry'))";
    }

    public static function enabledForDate(PDO $pdo, int $supplierId, string $date): bool
    {
        $stmt = $pdo->prepare('SELECT ' . self::appliesSql('s.id', '?') . ' FROM supplier s WHERE s.id=?');
        $stmt->execute([$date, $date, $supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function hasAccess(PDO $pdo, int $supplierId): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM supplier s WHERE s.id=? AND s.stock_enabled=1 AND s.accounting_enabled=1
            AND s.accounting_mode='double_entry' AND (EXISTS (
                SELECT 1 FROM stock_accounting_tax_settings f WHERE f.supplier_id=s.id AND f.enabled=1)
                OR (s.stock_a_tax=1 AND NOT EXISTS (SELECT 1 FROM stock_accounting_tax_settings f WHERE f.supplier_id=s.id)))");
        $stmt->execute([$supplierId]);
        return (bool) $stmt->fetchColumn();
    }

    public static function history(PDO $pdo, int $supplierId, bool $currentRead = false): array
    {
        $stmt = $pdo->prepare('SELECT starts_on, enabled FROM stock_accounting_tax_settings WHERE supplier_id=? ORDER BY starts_on'
            . ($currentRead ? ' FOR UPDATE' : ''));
        $stmt->execute([$supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function flagAt(array $history, bool $baseline, string $date): bool
    {
        $row = array_find(array_reverse($history), static fn (array $row): bool => $row['starts_on'] <= $date);
        return $row === null ? $baseline : (bool) $row['enabled'];
    }

    public static function save(PDO $pdo, int $supplierId, string $date, bool $enabled): void
    {
        $pdo->prepare('INSERT IGNORE INTO stock_accounting_tax_settings (supplier_id,starts_on,enabled)
            SELECT id,?,stock_a_tax FROM supplier WHERE id=?')->execute([self::BASELINE, $supplierId]);
        $previous = $pdo->prepare('SELECT enabled FROM stock_accounting_tax_settings WHERE supplier_id=? AND starts_on<? ORDER BY starts_on DESC LIMIT 1');
        $previous->execute([$supplierId, $date]);
        if ((bool) $previous->fetchColumn() === $enabled) {
            $pdo->prepare('DELETE FROM stock_accounting_tax_settings WHERE supplier_id=? AND starts_on=?')->execute([$supplierId, $date]);
            return;
        }
        $pdo->prepare('INSERT INTO stock_accounting_tax_settings (supplier_id,starts_on,enabled) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)')->execute([$supplierId, $date, (int) $enabled]);
    }
}
