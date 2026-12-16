<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

/**
 * Číslo dokladu dodavatele (`purchase_invoices.vendor_invoice_number`, NOT NULL VARCHAR(50))
 * převzaté z cizího zdroje (ISDOC, AI vytěžení, iDoklad, Fakturoid). Bez kontrolních znaků,
 * prázdné dostane náhradu podle zdroje a delší se zkrátí ve znacích: řez v bajtech rozdělil
 * vícebajtový znak a zápis končil chybou databáze 1366 (Incorrect string value).
 */
final class ImportedVendorNumber
{
    /** Šířka `purchase_invoices.vendor_invoice_number` (db/schema.snapshot.json). */
    public const MAX_LENGTH = 50;

    public static function sanitize(string $number, string $fallback): string
    {
        $number = trim($number);
        if ($number === '') {
            $number = $fallback;
        }
        $number = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $number);
        return mb_strlen($number) > self::MAX_LENGTH ? mb_substr($number, 0, self::MAX_LENGTH) : $number;
    }
}
