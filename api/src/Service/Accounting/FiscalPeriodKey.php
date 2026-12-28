<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Označení účetního období (`fiscal_year`). Obvykle je to rok. Když v jednom účetním roce začínají dvě období (změna
 * kalendářního roku na hospodářský, vstup do likvidace), nese druhé a další kód roku s pořadím: 2026/2 = 20262.
 *
 * Kód je v databázi i v adresách obyčejné číslo a zůstává v rámci firmy jedinečný. Není to ale rok: kalendářní rok dává
 * {@see year()}, pořadí v čase {@see ordinal()} (20262 patří mezi 2026 a 2027) a text pro uživatele {@see label()}.
 */
final class FiscalPeriodKey
{
    public const MAX_PART = 9;
    private const MAX_YEAR = 9999;

    public static function of(int $year, int $part): int
    {
        if ($part < 1 || $part > self::MAX_PART) {
            throw new \InvalidArgumentException('Pořadí období v roce musí být 1 až ' . self::MAX_PART . '.');
        }
        return $part === 1 ? $year : $year * 10 + $part;
    }

    /** Druhé nebo další období téhož roku. */
    public static function isPart(int $key): bool
    {
        return $key > self::MAX_YEAR;
    }

    public static function year(int $key): int
    {
        return self::isPart($key) ? intdiv($key, 10) : $key;
    }

    public static function part(int $key): int
    {
        return self::isPart($key) ? $key % 10 : 1;
    }

    /** Číslo, podle kterého jdou označení řadit a porovnávat v čase. */
    public static function ordinal(int $key): int
    {
        return self::isPart($key) ? $key : $key * 10;
    }

    public static function fromOrdinal(int $ordinal): int
    {
        return $ordinal % 10 === 0 ? intdiv($ordinal, 10) : $ordinal;
    }

    public static function compare(int $a, int $b): int
    {
        return self::ordinal($a) <=> self::ordinal($b);
    }

    public static function label(int|string $key): string
    {
        $key = (int) $key;
        return self::isPart($key) ? self::year($key) . '/' . self::part($key) : (string) $key;
    }

    /** Označení s platným tvarem: rok v mezích, nebo rok v mezích s pořadím 2 až 9. */
    public static function isValid(int $key, int $minYear, int $maxYear): bool
    {
        $year = self::year($key);
        return $year >= $minYear && $year <= $maxYear && (!self::isPart($key) || self::part($key) >= 2);
    }

    /** {@see year()} jako SQL výraz nad sloupcem. */
    public static function sqlYear(string $column): string
    {
        return "IF($column > " . self::MAX_YEAR . ", $column DIV 10, $column)";
    }

    /** {@see ordinal()} jako SQL výraz nad sloupcem nebo parametrem. */
    public static function sqlOrdinal(string $expression): string
    {
        return "CASE WHEN $expression > " . self::MAX_YEAR . " THEN $expression ELSE $expression * 10 END";
    }
}
