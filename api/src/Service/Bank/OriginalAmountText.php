<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

/**
 * Původní částka platby v cizí měně, kterou banka uvádí jen v textu pohybu
 * (karta za dolarovou službu z korunového účtu, zahraniční platba). Strukturovaně ji
 * posílá jen část zdrojů (API ČS a MONETA `instructedAmount`, Creditas `originalAmount`,
 * Fio „Upřesnění", avíza). Výpisy GPC a PDF ji mají jen v popisu, a bez ní se korunová
 * platba cizoměnového dokladu dá jen odhadnout přepočtem kurzem dokladu.
 *
 * Rozpoznává jen formáty ověřené na skutečných výpisech, raději nic než špatnou částku:
 *   - Česká spořitelna, karta (API, GPC i PDF):
 *     `USD 5.81 d.přep.22.11.2026 … 5.81 kurz USD 22.896` (obě částky se musí shodovat),
 *   - Fio banka, karta: `…, dne 25.9.2026, částka 5.50 EUR`,
 *   - ČSOB, karta (GPC i PDF): `Částka: 21.78 EUR 10.10.2026`,
 *   - Raiffeisenbank, zahraniční platba (GPC): `3 150,00 EUR,KURZ: 25,186`,
 *     (PDF): `64EUR/SHA//SK97…`,
 *   - Komerční banka, karta (PDF): `orig. 120.62 USD` nebo `původní částka: 4,00 EUR`.
 *     KB „zúčt. částka" je měna zúčtování karetního schématu, ne původní částka
 *     (pražský obchod za 1 089 Kč má „zúčt. 44,56 EUR"), proto se nebere.
 *
 * Znaménko převezme od částky pohybu. Měnu účtu ani nečitelnou hodnotu nevrací.
 */
final class OriginalAmountText
{
    /** Předvýběr kandidátů v SQL (MariaDB REGEXP), rozhoduje {@see fromDescription()}. */
    public const SQL_PREFILTER = '([A-Z]{3}[[:space:]]+[0-9]+[.][0-9]{2}[[:space:]]+d[.]p'
        . '|částka [0-9]+([.][0-9]{1,2})? [A-Z]{3}'
        . '|Částka:[[:space:]]+[0-9]+[.][0-9]{2}[[:space:]]+[A-Z]{3}'
        . '|[0-9],[0-9]{2} [A-Z]{3},KURZ:'
        . '|[0-9][A-Z]{3}/(SHA|OUR|BEN)/'
        . '|orig[.][[:space:]]+[0-9]'
        . '|původní částka:)';

    private const AMOUNT = '(?<amount>\d{1,3}(?:[ .,\x{00A0}]\d{3})*(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)';

    /** @return list<string> */
    private static function patterns(): array
    {
        $amount = self::AMOUNT;
        return [
            // Česká spořitelna: měna a částka před „d.přep.", tatáž částka znovu před „kurz MĚNA".
            '/(?:^|\s)(?<currency>[A-Z]{3})\s+(?<amount>\d{1,9}\.\d{2})\s+d\.přep\.\s*\d{1,2}\.\d{1,2}\.\d{4}[\s\S]*?(?:^|\s|\|)(?<again>\d{1,9}\.\d{2})\s+kurz\s+(?<currency2>[A-Z]{3})(?:\s|$)/mu',
            // Fio banka.
            '/,\s*dne\s+\d{1,2}\.\d{1,2}\.\d{4},\s*částka\s+(?<amount>\d{1,9}(?:\.\d{1,2})?)\s+(?<currency>[A-Z]{3})\s*$/mu',
            // ČSOB karta.
            '/(?:^|\s|\|)Částka:\s+(?<amount>\d{1,9}\.\d{2})\s+(?<currency>[A-Z]{3})\s+\d{1,2}\.\d{1,2}\.\d{4}/mu',
            // Raiffeisenbank zahraniční platba v GPC.
            '/(?:^|\s|\|)' . $amount . '\s(?<currency>[A-Z]{3}),KURZ:\s*\d/mu',
            // Raiffeisenbank zahraniční platba v PDF (poplatkový kód SHA/OUR/BEN).
            '/(?:^|\s|\|)(?<amount>\d{1,9}(?:[.,]\d{1,2})?)(?<currency>[A-Z]{3})\/(?:SHA|OUR|BEN)\//mu',
            // Komerční banka karta.
            '/(?:^|\s|\|)(?:orig\.|původní částka:)\s*' . $amount . '\s+(?<currency>[A-Z]{3})(?:\s|\||$)/mu',
        ];
    }

    /**
     * @return array{original_amount: float, original_currency: string}|null
     */
    public static function fromDescription(?string $text, ?string $accountCurrency, float $signedAmount): ?array
    {
        if ($text === null || $text === '' || $signedAmount == 0.0) {
            return null;
        }
        $accountCurrency = strtoupper(trim((string) $accountCurrency));
        foreach (self::patterns() as $pattern) {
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
            $value = self::number($m['amount']);
            if ($value === null || $value < 0.005) {
                return null;
            }
            return ['original_amount' => $signedAmount < 0 ? -$value : $value, 'original_currency' => $currency];
        }
        return null;
    }

    /**
     * Částka s desetinnou čárkou i tečkou a s oddělovači tisíců (mezera, tečka, čárka).
     * Desetinným oddělovačem je poslední tečka nebo čárka, za kterou jsou nejvýš dvě číslice.
     */
    private static function number(string $raw): ?float
    {
        $raw = preg_replace('/[\s\x{00A0}]/u', '', $raw) ?? '';
        if (preg_match('/^(?<int>[\d.,]*?)(?:[.,](?<dec>\d{1,2}))?$/D', $raw, $m) !== 1) {
            return null;
        }
        $int = str_replace(['.', ','], '', $m['int']);
        if ($int === '' || preg_match('/^\d{1,11}$/D', $int) !== 1) {
            return null;
        }
        return round((float) ($int . '.' . str_pad($m['dec'] ?? '', 2, '0')), 2);
    }
}
