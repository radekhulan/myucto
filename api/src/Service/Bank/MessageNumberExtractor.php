<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

/**
 * Číslo pro variabilní symbol ze zprávy pro příjemce bankovního pohybu.
 *
 * Zpráva zahraniční platby často začíná datem kurzu („Kurz ze dne 03.11.2026") a číslo
 * faktury je až za ním. Data, časy a částky s desetinnou částí se proto přeskakují,
 * jinak by se jako symbol vzal den z data. Maska výběr zúží na pevnou podobu čísla
 * dokladu: `?` je jedna číslice, `*` libovolný počet číslic, ostatní znaky jsou
 * číslice, které musí sedět (`2026?????` je devítimístné číslo začínající 2026).
 */
final class MessageNumberExtractor
{
    public const MASK_MAX = 20;

    private const NOISE = [
        '/(?<!\d)\d{1,2}\h?[.\/]\h?\d{1,2}\h?[.\/]\h?\d{2,4}(?!\d)/u',
        '/(?<!\d)\d{1,2}\.\h?\d{1,2}\.(?!\h?\d)/u',
        '/(?<!\d)\d{4}-\d{1,2}-\d{1,2}(?!\d)/u',
        '/(?<!\d)\d{1,2}:\d{2}(?::\d{2})?(?!\d)/u',
        '/(?<!\d)\d{1,3}(?:[\h.]\d{3})+[.,]\d{1,2}(?!\d)/u',
        '/(?<!\d)\d+[.,]\d{1,2}(?![\d.,])/u',
    ];

    public static function isValidMask(string $mask): bool
    {
        return $mask !== '' && mb_strlen($mask) <= self::MASK_MAX
            && preg_match('/^[0-9?*]+$/D', $mask) === 1
            && preg_match('/[?*]/', $mask) === 1;
    }

    public static function extract(string $message, ?string $mask = null): string
    {
        $text = (string) preg_replace(self::NOISE, ' ', $message);
        if (preg_match_all('/(?<!\d)\d{1,10}(?!\d)/', $text, $matches) < 1) return '';
        $pattern = $mask === null || $mask === '' ? null : self::maskRegex($mask);
        foreach ($matches[0] as $number) {
            if ($pattern === null ? strlen($number) >= 2 : preg_match($pattern, $number) === 1) return $number;
        }
        return '';
    }

    private static function maskRegex(string $mask): string
    {
        return '/^' . strtr($mask, ['?' => '\d', '*' => '\d*']) . '$/D';
    }
}
