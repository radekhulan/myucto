<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Support\ColumnText;

/**
 * Měrná jednotka řádku dokladu převzatého z cizího zdroje (ISDOC, POHODA XML, iDoklad,
 * Fakturoid). Zdroj délku jednotky nehlídá (ISDOC `unitCode`, POHODA `inv:unit` i API
 * vracejí volný text), sloupec `unit` řádků vydaných i přijatých dokladů je ale
 * `VARCHAR(20)`. Delší text se zkrátí, místo aby zápis dokladu skončil chybou databáze.
 */
final class ImportedItemUnit
{
    /** Šířka `invoice_items.unit` i `purchase_invoice_items.unit` (db/schema.snapshot.json). */
    public const MAX_LENGTH = 20;

    /** @param string $fallback jednotka pro prázdnou hodnotu (výchozí „ks") */
    public static function fit(mixed $unit, string $fallback = 'ks'): string
    {
        return ColumnText::fit(is_scalar($unit) ? (string) $unit : null, self::MAX_LENGTH) ?? $fallback;
    }
}
