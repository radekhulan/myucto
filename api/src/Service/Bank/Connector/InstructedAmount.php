<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Connector;

/**
 * Původní částka platby v jiné měně, než je měna účtu, z API banky (karta za dolarovou
 * službu z korunového účtu, zahraniční platba). Standard ČBA ji nese
 * v `transactionDetails.amountDetails.instructedAmount.amount` (Česká spořitelna,
 * MONETA, Air Bank), KB+ ADAA v `instructed {value, currency}` přímo u pohybu
 * a Raiffeisenbank plošší `instructedAmount {value, currency}`. Bez ní by se korunová
 * platba cizoměnového dokladu dala jen odhadnout přepočtem kurzem dokladu.
 *
 * Shodnou měnu ani nečitelnou hodnotu nevrací a pohyb kvůli ní nikdy neodmítá:
 * jde o doplňující údaj, ne o částku pohybu.
 */
final class InstructedAmount
{
    /**
     * @param array<array-key,mixed> ...$containers objekty, ve kterých banka údaj může nést (detail pohybu, pohyb)
     * @return array{original_amount?: float, original_currency?: string}
     */
    public static function from(string $accountCurrency, bool $debit, array ...$containers): array
    {
        foreach ($containers as $container) {
            foreach ([
                $container['amountDetails']['instructedAmount']['amount'] ?? null,
                $container['amountDetails']['instructedAmount'] ?? null,
                $container['instructedAmount']['amount'] ?? null,
                $container['instructedAmount'] ?? null,
                $container['instructed'] ?? null,
            ] as $candidate) {
                $original = self::amount($candidate, $accountCurrency, $debit);
                if ($original !== null) {
                    return $original;
                }
            }
        }
        return [];
    }

    /** @return array{original_amount: float, original_currency: string}|null */
    private static function amount(mixed $candidate, string $accountCurrency, bool $debit): ?array
    {
        if (!is_array($candidate)) {
            return null;
        }
        $code = $candidate['currency'] ?? null;
        $value = $candidate['value'] ?? null;
        if (!is_string($code) || preg_match('/^[A-Z]{3}$/D', $code) !== 1 || $code === strtoupper($accountCurrency)) {
            return null;
        }
        if (is_float($value)) {
            $value = number_format($value, 2, '.', '');
        }
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        if (preg_match('/^-?(\d{1,11})(?:\.(\d{1,2})0*)?$/D', trim((string) $value), $match) !== 1) {
            return null;
        }
        $cents = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
        if ($cents < 1) {
            return null;
        }
        return ['original_amount' => ($debit ? -$cents : $cents) / 100, 'original_currency' => $code];
    }
}
