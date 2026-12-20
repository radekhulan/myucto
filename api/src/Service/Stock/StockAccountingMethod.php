<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use PDO;

final class StockAccountingMethod
{
    public static function isA(PDO $pdo, int $supplierId, string $date, bool $currentRead = false): bool
    {
        $lock = $currentRead ? ' LOCK IN SHARE MODE' : '';
        $stmt = $pdo->prepare(
            "SELECT m.method FROM stock_accounting_methods m
               JOIN supplier s ON s.id = m.supplier_id AND s.stock_enabled = 1 AND s.accounting_mode = 'double_entry'
              WHERE m.starts_on <= ? AND m.supplier_id = ? ORDER BY m.starts_on DESC LIMIT 1{$lock}"
        );
        $stmt->execute([$date, $supplierId]);
        if ($stmt->fetchColumn() !== 'A') {
            return false;
        }
        $framework = $pdo->prepare(AccountingFrameworkRepository::forDateSql() . $lock);
        $framework->execute([$supplierId, $date]);
        return ($framework->fetchColumn() ?: AccountingFrameworkService::CZ_500) === AccountingFrameworkService::CZ_500;
    }
}
