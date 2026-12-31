<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Service\Payment\CzechBankAccountValidator;
use MyInvoice\Service\Payment\IbanValidator;

/**
 * Bankovní údaje vlastního účtu (tabulka `currencies`): kontrola vstupu před uložením
 * a zahraniční kód banky pro doklady.
 *
 * `bank_code` nese český čtyřmístný kód banky, nebo u zahraničního účtu národní kód
 * (britský sort code, americký routing number). Výpisy, registr vlastních účtů a
 * párování pracují jen s českým kódem; rozlišuje ho
 * {@see AccountNumberNormalizer::canonicalBankCode()}, zahraniční kód tam nevstupuje.
 */
final class CurrencyBankAccountFields
{
    /**
     * Šířky sloupců. Kód banky omezuje `payment_orders.payer_bank_code` (10), kam se
     * kód účtu plátce přenáší; delší text by v DB skončil chybou místo validace.
     */
    private const MAX_LENGTH = ['account_number' => 30, 'bank_code' => 10, 'bank_name' => 120, 'iban' => 34, 'bic' => 11];

    private const LABELS = [
        'account_number' => 'Číslo účtu', 'bank_code' => 'Kód banky', 'bank_name' => 'Název banky',
        'iban' => 'IBAN', 'bic' => 'BIC (SWIFT)',
    ];

    /**
     * Chyby vstupu podle pole. Kontroluje jen pole, která požadavek posílá.
     *
     * IBAN a BIC jsou identifikátory účtu na dokladech, QR platbách a příkazech: nezkracují
     * se, ověří se tvar (IBAN i kontrolní číslice mod 97) po odstranění mezer, ve kterém se
     * i uloží ({@see normalizedField()}).
     *
     * `$stored` nese uložené hodnoty upravovaného účtu: pole, které se oproti nim nemění,
     * se nekontroluje, aby údaj zadaný dřív bez kontroly nebránil uložení jiné změny.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $stored
     * @return array<string,list<string>>
     */
    public static function validationErrors(array $body, array $stored = []): array
    {
        $errors = [];
        $validator = new IbanValidator();
        foreach (array_keys(self::MAX_LENGTH) as $field) {
            if (!array_key_exists($field, $body) || $body[$field] === null) continue;
            if (!is_scalar($body[$field])) {
                $errors[$field] = [sprintf('%s: neplatná hodnota.', self::LABELS[$field])];
                continue;
            }
            $value = self::normalizedField($field, $body[$field]);
            if ($value === null) continue;
            if (array_key_exists($field, $stored) && is_scalar($stored[$field])
                && self::normalizedField($field, $stored[$field]) === $value) continue;
            if ($field === 'iban' && !$validator->isValid($value)) {
                $errors[$field] = ['IBAN není platný. Zkontrolujte kód země, kontrolní číslice a délku (nejvýše 34 znaků, např. CZ65 0800 0000 1920 0014 5399).'];
            } elseif ($field === 'bic' && !$validator->isValidBic($value)) {
                $errors[$field] = ['BIC (SWIFT) má 8 nebo 11 znaků: 4 písmena banky, 2 písmena země, 2 znaky lokality a případně 3 znaky pobočky (např. GIBACZPX).'];
            } elseif (mb_strlen($value) > self::MAX_LENGTH[$field]) {
                $errors[$field] = [sprintf('%s může mít nejvýše %d znaků.', self::LABELS[$field], self::MAX_LENGTH[$field])];
            } elseif ($field === 'bank_code' && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9 -]*[A-Za-z0-9])?$/D', $value) !== 1) {
                $errors[$field] = ['Kód banky může obsahovat jen písmena, číslice, mezery a pomlčky (např. 0800 nebo sort code 60-84-64).'];
            }
        }
        if (!isset($errors['account_number']) && self::hasInvalidDomesticNumber($body, $stored)) {
            $errors['account_number'] = ['Číslo účtu nesouhlasí s kontrolním součtem, některá číslice je nejspíš špatně. Opište ho přesně z internetového bankovnictví nebo z výpisu.'];
        }
        return $errors;
    }

    /**
     * Tuzemské číslo účtu, které neprojde kontrolou modulo 11. Banka by ho v příkazu odmítla
     * a mzdy takový účet jako plátce nenabídnou. Účet v zahraničí (podle IBANu) se nekontroluje.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $stored
     */
    private static function hasInvalidDomesticNumber(array $body, array $stored): bool
    {
        $current = static function (string $field) use ($body, $stored): ?string {
            $value = array_key_exists($field, $body) ? $body[$field] : ($stored[$field] ?? null);
            return is_scalar($value) ? self::normalizedField($field, $value) : null;
        };
        $previous = static fn (string $field): ?string
            => is_scalar($stored[$field] ?? null) ? self::normalizedField($field, $stored[$field]) : null;
        $number = $current('account_number');
        $code = $current('bank_code');
        if ($number === null || $code === null || preg_match('/^\d{4}$/D', $code) !== 1) return false;
        if ($stored !== [] && $number === $previous('account_number') && $code === $previous('bank_code')) return false;
        $iban = $current('iban');
        if ($iban !== null && !in_array(substr($iban, 0, 2), ['CZ', 'SK'], true)) return false;
        $compact = (string) preg_replace('/\s+/', '', $number);
        if (preg_match('/^(?:0*(\d{1,6})-)?0*(\d{2,10})$/D', $compact, $m) !== 1) return false;
        try {
            (new CzechBankAccountValidator())->parse(($m[1] !== '' ? $m[1] . '-' : '') . $m[2] . '/' . $code);
            return false;
        } catch (\InvalidArgumentException) {
            return true;
        }
    }

    /** Hodnota k uložení: oříznutý text, prázdný jako NULL. */
    public static function normalized(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /** Hodnota pole k uložení: IBAN a BIC bez mezer velkými písmeny, ostatní jako {@see normalized()}. */
    public static function normalizedField(string $field, mixed $value): ?string
    {
        $value = self::normalized($value);
        if ($value !== null && in_array($field, ['iban', 'bic'], true)) {
            return strtoupper((string) preg_replace('/\s+/', '', $value));
        }
        return $value;
    }

    /**
     * IBAN pro tisk po čtveřicích (CZ65 0800 0000 …); ukládá se a do QR platby jde bez mezer.
     * Hodnota, která tvarem není IBAN (starší záznam s domácím číslem účtu), se tiskne beze změny.
     */
    public static function displayIban(?string $iban): ?string
    {
        if ($iban === null || trim($iban) === '') {
            return $iban;
        }
        $compact = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D', $compact) !== 1) {
            return trim($iban);
        }
        return trim(chunk_split($compact, 4, ' '));
    }

    /**
     * Zahraniční kód banky pro doklad: `label` je `sort_code` nebo `bank_code`.
     * Zadaný kód, který není český, má přednost; bez něj se britský sort code
     * vezme z IBANu (`GBkk BANK SSSSSS AAAAAAAA`). Český kód vrací null, ten
     * doklad tiskne jako `číslo účtu / kód`.
     *
     * @return array{label:'sort_code'|'bank_code', value:string}|null
     */
    public static function foreignBankCode(?string $bankCode, ?string $iban): ?array
    {
        $code = trim((string) $bankCode);
        $ibanSortCode = self::ukSortCode($iban);
        if ($code !== '') {
            if (AccountNumberNormalizer::canonicalBankCode($code) !== null) return null;
            $digits = (string) preg_replace('/\D/', '', $code);
            if (preg_match('/^\d{2}[ -]?\d{2}[ -]?\d{2}$/D', $code) === 1 && ($ibanSortCode !== null || trim((string) $iban) === '')) {
                return ['label' => 'sort_code', 'value' => substr($digits, 0, 2) . '-' . substr($digits, 2, 2) . '-' . substr($digits, 4, 2)];
            }
            return ['label' => 'bank_code', 'value' => $code];
        }
        return $ibanSortCode !== null ? ['label' => 'sort_code', 'value' => $ibanSortCode] : null;
    }

    /** Sort code z britského IBANu ve tvaru `60-84-64`, jinak null. */
    public static function ukSortCode(?string $iban): ?string
    {
        $compact = strtoupper((string) preg_replace('/\s+/', '', (string) $iban));
        if (preg_match('/^GB\d{2}[A-Z]{4}(\d{2})(\d{2})(\d{2})\d{8}$/D', $compact, $m) !== 1) return null;
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }
}
