<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/**
 * Tisk recyklačního příspěvku na faktuře (zákon č. 542/2020 Sb., § 73).
 *
 * Řádek příspěvku dostane pod popis rozpis sazby (za kus, nebo hmotnost × sazba za kg)
 * a u dokladu v cizí měně původní sazbu v Kč s kurzem. Pod položky se tiskne souhrn
 * „Recyklační příspěvky celkem" po typech. Doklad bez řádku příspěvku se nemění.
 */
final class RecyclingFeePdfPresenter
{
    /**
     * Doplní řádkům příspěvku `tracking_lines` (stejný šedý řádek pod popisem jako
     * sériová čísla).
     *
     * @param list<array<string,mixed>>|array<int,mixed> $items
     * @return array<int,mixed>
     */
    public static function withRateLines(array $items, string $locale, string $currency): array
    {
        $en = $locale === 'en';
        foreach ($items as $i => $item) {
            if (!is_array($item) || (int) ($item['fee_type_id'] ?? 0) <= 0 || !is_numeric($item['fee_rate'] ?? null)) {
                continue;
            }
            $feeCurrency = (string) ($item['fee_rate_currency'] ?? '') ?: 'CZK';
            $rate = self::num((float) $item['fee_rate'], 2, $en);
            $unit = $en ? 'pc' : 'ks';
            if (($item['fee_rate_basis'] ?? null) === 'kg' && is_numeric($item['fee_weight_kg'] ?? null)) {
                $line = ($en ? 'Rate: ' : 'Sazba: ') . self::num((float) $item['fee_weight_kg'], 3, $en, true) . "\u{00A0}kg × "
                    . $rate . "\u{00A0}" . $feeCurrency . '/kg';
            } else {
                $line = ($en ? 'Rate: ' : 'Sazba: ') . $rate . "\u{00A0}" . $feeCurrency . '/' . $unit;
            }
            $fx = is_numeric($item['fee_exchange_rate'] ?? null) ? (float) $item['fee_exchange_rate'] : 0.0;
            if ($fx > 0 && $feeCurrency !== $currency) {
                $line .= ($en ? ', exchange rate ' : ', kurz ') . self::rate($fx, $en) . "\u{00A0}"
                    . ($feeCurrency === 'CZK' ? 'CZK/' . $currency : ($currency === 'CZK' ? 'CZK/' . $feeCurrency : $currency . '/' . $feeCurrency));
            }
            $lines = is_array($item['tracking_lines'] ?? null) ? $item['tracking_lines'] : [];
            $lines[] = $line;
            $items[$i]['tracking_lines'] = $lines;
        }
        return $items;
    }

    /**
     * Souhrn příspěvků po typech. Částky v měně dokladu bez DPH; u cizí měny i v Kč
     * (původní sazba v Kč × množství, jinak přepočet kurzem dokladu).
     *
     * @param array<int,mixed> $items
     * @return array{rows: list<array<string,mixed>>, total: float, total_czk: ?float, currency: string}|null
     */
    public static function summary(array $items, string $currency, ?float $exchangeRate): ?array
    {
        $foreign = $currency !== 'CZK';
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item) || (int) ($item['fee_type_id'] ?? 0) <= 0) {
                continue;
            }
            $typeId = (int) $item['fee_type_id'];
            $name = trim((string) ($item['fee_type_name'] ?? '')) ?: trim((string) ($item['description'] ?? ''));
            $rows[$typeId] ??= ['name' => $name, 'category' => $item['fee_collective_category'] ?? null, 'quantity' => 0.0, 'amount' => 0.0, 'amount_czk' => 0.0];
            $qty = (float) ($item['quantity'] ?? 0);
            $amount = (float) ($item['total_without_vat'] ?? 0);
            $rows[$typeId]['quantity'] += $qty;
            $rows[$typeId]['amount'] += $amount;
            if ($foreign) {
                $czk = null;
                if (($item['fee_rate_currency'] ?? null) === 'CZK' && is_numeric($item['fee_rate'] ?? null)) {
                    $perUnit = (float) $item['fee_rate'];
                    if (($item['fee_rate_basis'] ?? null) === 'kg') {
                        $perUnit *= (float) ($item['fee_weight_kg'] ?? 0);
                    }
                    $czk = $qty * $perUnit;
                } elseif ($exchangeRate !== null && $exchangeRate > 0) {
                    $czk = $amount * $exchangeRate;
                }
                $rows[$typeId]['amount_czk'] += round((float) $czk, 2);
            }
        }
        if ($rows === []) {
            return null;
        }
        $rows = array_values(array_map(static fn (array $r): array => [
            'name'       => $r['name'],
            'category'   => $r['category'],
            'quantity'   => round($r['quantity'], 4),
            'amount'     => round($r['amount'], 2),
            'amount_czk' => $foreign ? round($r['amount_czk'], 2) : null,
        ], $rows));
        return [
            'rows'      => $rows,
            'total'     => round(array_sum(array_column($rows, 'amount')), 2),
            'total_czk' => $foreign ? round(array_sum(array_column($rows, 'amount_czk')), 2) : null,
            'currency'  => $currency,
        ];
    }

    /** Kurz jako ve zbytku dokladu: aspoň 3 desetinná místa, víc jen když je kurz má. */
    private static function rate(float $value, bool $en): string
    {
        $sep = $en ? '.' : ',';
        $s = self::num($value, 6, $en);
        [$int, $dec] = explode($sep, $s) + [1 => ''];
        return $int . $sep . str_pad(rtrim(substr($dec, 3), '0') !== '' ? rtrim($dec, '0') : substr($dec, 0, 3), 3, '0');
    }

    private static function num(float $value, int $maxDecimals, bool $en, bool $trim = false): string
    {
        $s = number_format($value, $maxDecimals, $en ? '.' : ',', $en ? ',' : "\u{00A0}");
        if ($trim && str_contains($s, $en ? '.' : ',')) {
            $s = rtrim(rtrim($s, '0'), $en ? '.' : ',');
        }
        return $s;
    }
}
