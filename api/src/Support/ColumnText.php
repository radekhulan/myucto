<?php

declare(strict_types=1);

namespace MyInvoice\Support;

/**
 * Text z cizího zdroje (import, AI vytěžení, bankovní výpis, e-mail, registr) zkrácený na šířku
 * textového sloupce, aby zápis nekončil chybou databáze 1406 (`Data too long for column`).
 *
 * Délka se počítá ve znacích jako u `VARCHAR(n)` v utf8mb4, ne v bajtech. Zkrácený text končí „…“,
 * aby bylo v aplikaci vidět, že není celý. Prázdný text (po trim) vrací null.
 *
 * Nepoužívat na hodnoty, které zkrátit nejde, protože by změnily význam (variabilní symbol, IBAN,
 * IČO, číslo dokladu použité k párování): takovou hodnotu je potřeba ověřit a odmítnout nebo
 * vynechat, ne zkrátit. Ruční zadání ve formuláři patří validovat v akci (422).
 */
final class ColumnText
{
    public static function fit(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) <= $limit) {
            return $value;
        }
        return rtrim(mb_substr($value, 0, max(1, $limit - 1))) . '…';
    }
}
