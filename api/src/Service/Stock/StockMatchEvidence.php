<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class StockMatchEvidence
{
    public static function partner(PDO $pdo, int $supplierId, int $lineId, ?int $vendor, ?string $evidence, bool $isReturn): ?string
    {
        $evidence = trim((string) $evidence);
        if (mb_strlen($evidence) > 500) {
            throw new StockException('invalid_document', 'Podklad k dodavateli smí mít nejvýše 500 znaků.', 422);
        }
        $matches = $isReturn ? 'stock_return_matches' : 'stock_purchase_matches';
        $active = $isReturn ? 'reversed_on' : 'reversed_at';
        $statement = $pdo->prepare("SELECT m.id FROM {$matches} m
            JOIN purchase_invoice_items i ON i.id = m.purchase_invoice_item_id
            JOIN purchase_invoices p ON p.supplier_id = m.supplier_id AND p.id = i.purchase_invoice_id
            WHERE m.supplier_id = ? AND m.stock_document_line_id = ? AND m.{$active} IS NULL
              AND NOT (COALESCE(m.vendor_id, p.vendor_id) <=> ?) LIMIT 1 FOR UPDATE");
        $statement->execute([$supplierId, $lineId, $vendor]);
        if ($statement->fetchColumn() !== false && mb_strlen($evidence) < 10) {
            throw new StockException('stock_match_vendor_conflict', 'Na řádku už je jiný dodavatel. Rozdělte řádek, nebo doložte společné převzetí a důvod výjimky (10 až 500 znaků).', 409);
        }
        return $evidence === '' ? null : $evidence;
    }

    public static function earliest(PDO $pdo, int $supplierId, int $itemId, int $lineId): string
    {
        $query = $pdo->prepare("SELECT MAX(effective_on) FROM (
            SELECT COALESCE(reversed_on, DATE(reversed_at), match_date) AS effective_on FROM stock_purchase_matches
             WHERE supplier_id = ? AND purchase_invoice_item_id = ?
            UNION ALL
            SELECT COALESCE(reversed_on, DATE(reversed_at), match_date) FROM stock_purchase_matches
             WHERE supplier_id = ? AND stock_document_line_id = ?
        ) events");
        $query->execute([$supplierId, $itemId, $supplierId, $lineId]);
        return (string) $query->fetchColumn();
    }
}
