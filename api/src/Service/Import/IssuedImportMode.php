<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

/**
 * Režim převzetí VYDANÝCH dokladů z cizího souboru (Pohoda XML / ISDOC).
 *
 * `auto` je dosavadní chování: import doklad dorovná na to, co z dat vychází (daň
 * dopočítá ze sazby, odběratele doplní z karty nebo z ARES podle IČO, neznámou zemi
 * odběratele vede jako tuzemsko).
 *
 * `strict` převezme doklad přesně podle původní evidence a na neshody upozorní:
 *   - položka se sazbou, ale s nulovou daní v souboru zůstane bez daně (nedopočítává se);
 *   - odběratel se nespáruje podle IČO s kartou ani s ARES, když jeho jméno, DIČ nebo
 *     zemi doklad vyvrací — převezme se tak, jak ho nese doklad;
 *   - chybějící zemi odběratele doplní prefix jeho DIČ místo výchozí ČR.
 * Jinak se oba režimy neliší: sazby, OSS, duplicity i číselné řady jdou stejnou cestou.
 *
 * Výchozí hodnota pro volání BEZ parametru je `auto`, aby se nezměnil výsledek API
 * klientům, importu Shoptetu ani jobům založeným před zavedením volby. Rozhraní importu
 * posílá režim vždy výslovně.
 */
final class IssuedImportMode
{
    public const AUTO = 'auto';
    public const STRICT = 'strict';

    public static function normalize(mixed $value): string
    {
        return $value === self::STRICT ? self::STRICT : self::AUTO;
    }

    public static function isValid(mixed $value): bool
    {
        return $value === self::AUTO || $value === self::STRICT;
    }
}
