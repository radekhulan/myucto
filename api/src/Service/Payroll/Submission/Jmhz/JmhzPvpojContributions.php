<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

final class JmhzPvpojContributions
{
    public const EMPLOYER_BASES = [
        'zakladZamestnavateleA' => '10023',
        'zakladZamestnavateleB' => '10025',
        'zakladZamestnavateleC' => '10483',
    ];

    // Pořadí položek podle XSD obou verzí.
    public const XML_ATTRIBUTES = [
        'zakladZamestnavateleA' => self::EMPLOYER_BASES['zakladZamestnavateleA'],
        'pojistneZamestnavateleA' => '10024',
        'zakladZamestnavateleB' => self::EMPLOYER_BASES['zakladZamestnavateleB'],
        'pojistneZamestnavateleB' => '10026',
        'zakladZamestnavateleC' => self::EMPLOYER_BASES['zakladZamestnavateleC'],
        'pojistneZamestnavateleC' => '10484',
        'pojistneZamestnavateleCelkem' => '10027',
        'pojistneZamestnance' => '10028',
        'pojistneCelkem' => '10029',
    ];

    /**
     * Zmrazená data obsahují jen použité kategorie. V XML vykazujeme i nuly
     * za ostatní kategorie, které kontrola 162 vyžaduje při nulovém úhrnu.
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    public static function withUnusedEmployerBases(array $values): array
    {
        if (array_intersect_key($values, self::EMPLOYER_BASES) === []) {
            return $values;
        }

        return $values + array_fill_keys(array_keys(self::EMPLOYER_BASES), 0);
    }
}
