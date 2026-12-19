<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Dříve použité popisy položek vystavených dokladů firmy pro našeptávač v editoru
 * (volba `supplier.invoice_item_description_suggest`, migrace 2480).
 *
 * Hledá se jen v posledních RECENT_INVOICES dokladech firmy: index `idx_inv_supplier`
 * je vybere bez procházení celé tabulky a dotaz `LIKE '%…%'` pak běží nad řádky
 * několika stovek dokladů, ne nad miliony řádků. Firma, která stejné položky fakturuje
 * pořád, je v nich najde. Nejnovější použití je první; popisy lišící se jen velikostí
 * písmen se slučují a nabídne se znění posledního použití.
 */
final class InvoiceItemDescriptionRepository
{
    public const RECENT_INVOICES = 500;
    public const MAX_LIMIT = 20;
    public const MIN_QUERY_LENGTH = 2;
    public const MAX_QUERY_LENGTH = 100;

    public function __construct(private readonly Connection $db) {}

    /** @return list<string> */
    public function suggest(int $supplierId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($supplierId <= 0 || mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return [];
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $stmt = $this->db->pdo()->prepare(
            'WITH recent AS (
                 SELECT id FROM invoices WHERE supplier_id = ? ORDER BY id DESC LIMIT ' . self::RECENT_INVOICES . '
             ), hits AS (
                 SELECT ii.id, ii.description,
                        ROW_NUMBER() OVER (PARTITION BY ii.description ORDER BY ii.id DESC) AS rn
                   FROM recent r
                   JOIN invoice_items ii ON ii.invoice_id = r.id
                  WHERE ii.item_kind = \'standard\' AND ii.description LIKE ?
             )
             SELECT description FROM hits WHERE rn = 1 ORDER BY id DESC LIMIT ' . $limit
        );
        $stmt->execute([$supplierId, '%' . addcslashes(mb_substr($query, 0, self::MAX_QUERY_LENGTH), '%_\\') . '%']);
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
