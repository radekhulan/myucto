<?php

declare(strict_types=1);

namespace MyInvoice\Service\Stock;

use PDO;

final class SalesOrderInvoiceOrigin
{
    /** @param array<int,string> $keysByOrderIndex */
    public static function writeGeneratedKeys(PDO $pdo, int $invoiceId, array $keysByOrderIndex): void
    {
        if ($keysByOrderIndex === []) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT id, order_index FROM invoice_items WHERE invoice_id = ? AND item_kind = 'standard'",
        );
        $stmt->execute([$invoiceId]);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($keysByOrderIndex[(int) $row['order_index']])) {
                $keys[(int) $row['id']] = $keysByOrderIndex[(int) $row['order_index']];
            }
        }
        self::writeKeys($pdo, $invoiceId, $keys);
    }

    /** @param array<int,string> $keysByItemId */
    public static function writeKeys(PDO $pdo, int $invoiceId, array $keysByItemId): void
    {
        if ($keysByItemId === []) {
            return;
        }
        $keys = [];
        foreach ($keysByItemId as $id => $uuid) {
            $keys[] = ['id' => $id, 'uuid' => $uuid];
        }
        $stmt = $pdo->prepare(
            "UPDATE invoice_items ii
               JOIN JSON_TABLE(?, '$[*]' COLUMNS(
                   item_id BIGINT PATH '$.id', line_uuid VARCHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci PATH '$.uuid'
               )) AS origins ON origins.item_id = ii.id
                SET ii.sales_order_line_uuid = origins.line_uuid
              WHERE ii.invoice_id = ? AND ii.item_kind = 'standard'",
        );
        $stmt->execute([json_encode($keys, JSON_THROW_ON_ERROR), $invoiceId]);
    }

    /** @param array<int,array<string,mixed>> $storedLines */
    public static function matchingKey(array $item, array $storedLines): ?string
    {
        $old = $storedLines[(int) ($item['id'] ?? 0)] ?? null;
        if (!isset($old['sales_order_line_uuid'])
            || (int) ($item['stock_item_id'] ?? 0) !== (int) $old['card']
            || (int) ($item['warehouse_id'] ?? 0) !== (int) $old['warehouse_id']
            || (string) ($item['unit'] ?? '') !== $old['unit']
            || number_format((float) ($item['quantity'] ?? 0), 3, '.', '') !== (string) $old['quantity']) {
            return null;
        }
        return (string) $old['sales_order_line_uuid'];
    }
}
