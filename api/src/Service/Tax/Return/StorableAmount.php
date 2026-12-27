<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Jediné místo, které rozhoduje, zda jde částku přiznání nebo zálohy uložit beze změny. Prázdná hodnota je nula,
 * zápornou, nečíselnou a příliš vysokou volající odmítne místo tichého přepsání.
 */
final class StorableAmount
{
    /** Horní mez částky přiznání (kc_ii* XSD má totalDigits=14). */
    public const MAX_RETURN = 1_000_000_000_000.0;
    /** Zálohy a ztráty se ukládají do DECIMAL(14,2), mez přiznání by se do sloupce nevešla. */
    public const MAX_COLUMN = 999_999_999_999.99;

    public const NOT_NUMBER = 'Částku zadejte jako číslo bez mezer, desetinná místa oddělte tečkou.';
    public const TOO_LARGE = 'Částka je příliš vysoká, nejvyšší možná je 1 000 000 000 000 Kč.';
    public const NEGATIVE = 'Částku zadejte kladně, nebo nulu.';
    public const LOSS_TOO_LARGE = 'Částka je příliš vysoká, nejvyšší možná je 999 999 999 999 Kč.';
    public const ADVANCE_TOO_LARGE = 'Záloha je příliš vysoká, nejvyšší možná je 999 999 999 999,99 Kč.';

    public static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /** Důvod, proč částku přiznání nejde uložit beze změny. S `$negative` null smí být záporná. */
    public static function error(mixed $amount, ?string $negative = self::NEGATIVE, string $notNumber = self::NOT_NUMBER, string $tooLarge = self::TOO_LARGE, float $max = self::MAX_RETURN): ?string
    {
        if (self::isBlank($amount)) {
            return null;
        }
        if (!is_numeric($amount)) {
            return $notNumber;
        }
        $rounded = round((float) $amount, 2);
        return match (true) {
            $rounded < 0.0 && $negative !== null => $negative,
            abs($rounded) > $max => $tooLarge,
            default => null,
        };
    }

    /** Totéž pro částku zálohy. Nula platí: správce daně může povolit výjimku z povinnosti zálohovat (§ 174 odst. 5 DŘ). */
    public static function advanceError(mixed $amount): ?string
    {
        return self::error($amount, tooLarge: self::ADVANCE_TOO_LARGE, max: self::MAX_COLUMN);
    }
}
