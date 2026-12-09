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
    /**
     * Jen účty párované s doklady (faktury, zálohy, ostatní pohledávky a závazky).
     * Zúčtování se zaměstnanci (331), institucemi (336) a ostatní závazky mimo agendu
     * (365, 366, 378, 379) zůstávají pro pravidla: firma bez mezd v MyÚčtu nemá s čím
     * párovat a výplaty a odvody jsou jedny z nejčastějších ručních zápisů v bance.
     */
    public const PREFIXES = ['311', '314', '315', '321', '324', '325'];

    public static function isSaldo(?string $accountCode): bool
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $accountCode) ?? '';
        return strlen($digits) >= 3 && in_array(substr($digits, 0, 3), self::PREFIXES, true);
    }
}
