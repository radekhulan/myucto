<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class StockDirectConsumption
{
    public static function permitted(PDO $pdo, int $supplier, int $item, string $date): bool
    {
        if (!StockAccountingMethod::isA($pdo, $supplier, $date, $pdo->inTransaction())
            || !StockAccountingFeatures::enabled($pdo, $supplier, 'consumption')) {
            return false;
        }
        $query = $pdo->prepare("SELECT r.id FROM stock_direct_consumption_rules r
            JOIN stock_items i ON i.id=r.stock_item_id AND i.supplier_id=r.supplier_id AND i.item_type='material'
            WHERE r.supplier_id=? AND r.stock_item_id=? AND ? BETWEEN r.starts_on AND r.ends_on"
            . ($pdo->inTransaction() ? ' LOCK IN SHARE MODE' : ''));
        $query->execute([$supplier, $item, $date]);
        return $query->fetchColumn() !== false;
    }

    public static function guardReceipt(PDO $pdo, int $supplier, array $items): void
    {
        $items = array_values(array_filter(array_map('intval', $items)));
        if ($items === []) return;
        $marks = implode(',', array_fill(0, count($items), '?'));
        $query = $pdo->prepare("SELECT l.id FROM purchase_invoice_items l JOIN purchase_invoices p ON p.id=l.purchase_invoice_id
            WHERE p.supplier_id=? AND l.id IN ($marks) AND l.stock_direct_consumption=1"
            . ($pdo->inTransaction() ? ' LOCK IN SHARE MODE' : ''));
        $query->execute([$supplier, ...$items]);
        if ($query->fetchColumn() !== false) {
            throw new StockException('stock_direct_consumption_receipt', 'Položka je určená k přímé spotřebě bez příjemky.', 409);
        }
    }
}
