<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

/**
 * Původní částka platby v cizí měně, kterou banka uvádí jen v textu pohybu
 * (karta za dolarovou službu z korunového účtu). Strukturovaně ji posílá jen část
 * zdrojů (API ČS `instructedAmount`, Creditas `originalAmount`, avíza). Výpis GPC,
 * Fio API i starší importy ji mají jen v popisu, a bez ní se korunová platba
 * cizoměnového dokladu dá jen odhadnout přepočtem kurzem dokladu.
 *
 * Rozpoznává jen ověřené formáty, raději nic než špatnou částku:
 *   - Česká spořitelna (karta): `… USD 5.81 d.přep.22.11.2026 5.81 kurz USD 22.896`,
 *   - Fio banka (karta): `Nákup: …, dne 25.9.2026, částka 5.50 EUR`.
 *
 * Znaménko převezme od částky pohybu. Měnu účtu ani nečitelnou hodnotu nevrací.
 */
final class OriginalAmountText
{
    /** Předvýběr kandidátů v SQL (MariaDB REGEXP), rozhoduje {@see fromDescription()}. */
    public const SQL_PREFILTER = '([A-Z]{3}[[:space:]]+[0-9]+[.][0-9]{2}[[:space:]]+d[.]p|částka [0-9]+([.][0-9]{1,2})? [A-Z]{3})';

    private const PATTERNS = [
        '/(?:^|\s)(?<currency>[A-Z]{3})\s+(?<amount>\d{1,9}\.\d{2})\s+d\.přep\.\s*\d{1,2}\.\d{1,2}\.\d{4}\s+(?<again>\d{1,9}\.\d{2})\s+kurz\s+(?<currency2>[A-Z]{3})\s/u',
        '/,\s*dne\s+\d{1,2}\.\d{1,2}\.\d{4},\s*částka\s+(?<amount>\d{1,9}(?:\.\d{1,2})?)\s+(?<currency>[A-Z]{3})\s*$/u',
    ];

    /**
     * @return array{original_amount: float, original_currency: string}|null
     */
    public static function fromDescription(?string $text, ?string $accountCurrency, float $signedAmount): ?array
    {
        if ($text === null || $text === '' || $signedAmount == 0.0) {
            return null;
        }
        $accountCurrency = strtoupper(trim((string) $accountCurrency));
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text, $m) !== 1) {
                continue;
            }
            $currency = $m['currency'];
            if (isset($m['currency2']) && ($m['currency2'] !== $currency || $m['again'] !== $m['amount'])) {
                return null;
            }
            if ($accountCurrency === '' || $currency === $accountCurrency) {
                return null;
            }
            $value = round((float) $m['amount'], 2);
            if ($value < 0.005) {
                return null;
            }
            return ['original_amount' => $signedAmount < 0 ? -$value : $value, 'original_currency' => $currency];
        }
        return null;
    }
}
