<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

/**
 * Uzávěrkový řádek deníku původního systému podle účtů: strana MD nebo Dal na konečném
 * účtu rozvažném (702) nebo účtu zisků a ztrát (710). Jedno pravidlo pro všechny převody
 * deníku (POHODA, Money S3, PREMIER).
 *
 * Převody uzávěrku původního systému nepřebírají: rok uzavře průvodce uzávěrkou MyÚčta
 * proti počátečním stavům dalšího roku a skutečný výsledek hospodaření spočítá z neuzavřené
 * výsledovky. Zdroj řádku (agenda „Konečné stavy", zdroj XZ…) uzávěrku nepozná vždy:
 * uzávěrka zaúčtovaná interním dokladem by se převedla jako ruční zápis, vynulovala by
 * výsledovku a VH pro DPPO by vyšel 0. Proto rozhodují i účty. Ruční uzávěrky už převedené
 * hledá a přeznačuje {@see \MyInvoice\Service\Accounting\Closing\MisclassifiedClosingEntries}.
 *
 * Počáteční účet rozvažný (701) sem nepatří: otevírací zápis převod přebírá.
 */
final class SourceYearEndClosing
{
    /** Syntetické účty uzávěrky v osnově původního systému. */
    public const ACCOUNTS = ['702', '710'];

    /** Účtuje řádek (účty MD a Dal ve tvaru zdroje: `710`, `702000`, `702.100`) na uzávěrkový účet? */
    public static function touches(string ...$accounts): bool
    {
        foreach ($accounts as $account) {
            $digits = preg_replace('/\D/', '', $account) ?? '';
            if (in_array(substr($digits, 0, 3), self::ACCOUNTS, true)) {
                return true;
            }
        }
        return false;
    }
}
