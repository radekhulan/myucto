<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Účty saldokonta (pohledávky a závazky párované s doklady). Pohyb na nich je úhrada
 * konkrétního dokladu a patří do párování, ne do bankovního pravidla: pravidlo by
 * úhradu zaúčtovalo bez vazby na fakturu a saldo by se nikdy nevyrovnalo.
 *
 * Porovnává se syntetika (první tři číslice), takže analytiky jako 311.000 nebo
 * 321.200 projdou stejnou kontrolou jako holý účet.
 */
final class SaldoAccounts
{
    public const PREFIXES = ['311', '321', '314', '324', '325', '315', '331', '336', '365', '366', '378', '379'];

    public static function isSaldo(?string $accountCode): bool
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $accountCode) ?? '';
        return strlen($digits) >= 3 && in_array(substr($digits, 0, 3), self::PREFIXES, true);
    }
}
