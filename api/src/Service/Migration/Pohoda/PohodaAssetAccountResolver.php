<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

final class PohodaAssetAccountResolver
{
    public const REVIEW_PREFIX = 'Převod z POHODY - ke kontrole: ';
    public const UNDETERMINED_NOTE = 'majetkový účet se z počátečních stavů nepodařilo určit';

    /**
     * Majetkový účet: počáteční stav 01x-03x ve výši vstupní ceny. Shoduje-li se víc účtů,
     * rozhodne analytika shodná s účtem oprávek (022007 ↔ 082007). Vede-li účet víc karet
     * (počáteční stav je jejich součet), určí ho účet oprávek z odpisů karty: majetkový účet
     * se stejnou analytikou, je-li v počátečních stavech a pokryje vstupní cenu.
     *
     * @param array<string,float> $opening
     */
    public static function resolve(array $opening, float $inputPrice, ?string $accumulated): ?string
    {
        $matched = self::matchingOpening($opening, $inputPrice, $accumulated);
        if ($matched !== false || $accumulated === null || preg_match('/^0[78]/', $accumulated) !== 1) {
            return $matched === false ? null : $matched;
        }
        $derived = '0' . ((int) substr($accumulated, 1, 1) - 6) . substr($accumulated, 2);
        return isset($opening[$derived]) && $opening[$derived] + 1.0 >= $inputPrice ? $derived : null;
    }

    /**
     * Majetkový účet karet, které {@see resolve()} neurčí (typicky plně odepsaná karta bez
     * odpisů v roce, takže ani účet oprávek z deníku nemá), ze zbytku počátečních stavů:
     * od počátečního stavu každého účtu se odečtou vstupní ceny karet, které na něm už jsou.
     * Účet se přiřadí jen jednoznačně, pro každou třídu účtů zvlášť (nehmotný 01x, hmotný
     * 02x a 03x): zbytek zůstal na jediném účtu třídy a součet vstupních cen neurčených karet
     * třídy ho přesně pokryje (do 1 Kč). Karta neznámého typu brání odvození u všech karet.
     *
     * @param array<string,float> $opening počáteční stavy 01x-03x (MD)
     * @param list<array{number:string,kind:?string,price:float,account:?string}> $cards karty
     *        zařazené před obdobím (jejich cena je v počátečních stavech), `account` z {@see resolve()}
     * @return array<string,string> číslo karty => majetkový účet
     */
    public static function resolveByRemainder(array $opening, array $cards): array
    {
        $remaining = $opening;
        $unresolved = [];
        foreach ($cards as $card) {
            if ($card['account'] !== null) {
                $remaining[$card['account']] = ($remaining[$card['account']] ?? 0.0) - $card['price'];
                continue;
            }
            if ($card['kind'] === null) {
                return [];
            }
            $unresolved[$card['kind'] === 'intangible' ? '01' : '0[23]'][] = $card;
        }
        $out = [];
        foreach ($unresolved as $class => $group) {
            $candidates = array_keys(array_filter($remaining, static fn (float $amount, string $code): bool =>
                abs($amount) >= 1.0 && preg_match('/^' . $class . '/', $code) === 1, ARRAY_FILTER_USE_BOTH));
            if (count($candidates) !== 1) {
                continue;
            }
            $account = (string) $candidates[0];
            $sum = array_sum(array_column($group, 'price'));
            if ($remaining[$account] <= 0.0 || abs($sum - $remaining[$account]) >= 1.0) {
                continue;
            }
            foreach ($group as $card) {
                $out[$card['number']] = $account;
            }
        }
        return $out;
    }

    /**
     * @param array<string,float> $opening zůstatky ve směru účtu (MD u majetku, Dal u oprávek)
     * @param list<string> $journalAccounts účty ze zápisů přiřazených ke kartě
     */
    public static function resolveAnalytic(string $synthetic, array $opening, array $journalAccounts): ?string
    {
        $prefix = $synthetic . '.';
        if ($journalAccounts !== []) {
            $candidates = array_values(array_unique($journalAccounts));
            return count($candidates) === 1 && str_starts_with($candidates[0], $prefix) ? $candidates[0] : null;
        }
        if (($opening[$synthetic] ?? 0.0) != 0.0) {
            return null;
        }
        $candidates = array_keys(array_filter($opening, static fn (float $balance, string $code): bool =>
            $balance != 0.0 && str_starts_with($code, $prefix), ARRAY_FILTER_USE_BOTH));
        return count($candidates) === 1 && $opening[$candidates[0]] > 0.0 ? $candidates[0] : null;
    }

    /**
     * Účet s počátečním stavem ve výši vstupní ceny; null = víc kandidátů, false = žádný.
     *
     * @param array<string,float> $opening
     */
    private static function matchingOpening(array $opening, float $inputPrice, ?string $accumulated): string|false|null
    {
        // Nejdřív přesná shoda; karta v POHODĚ může mít vstupní cenu zaokrouhlenou na koruny
        // proti haléřovému zůstatku účtu, proto pak shoda do 1 Kč - vždy jen jednoznačná.
        foreach ([0.005, 1.0] as $tolerance) {
            $candidates = array_keys(array_filter($opening, static fn (float $amount): bool => abs($amount - $inputPrice) < $tolerance));
            if (count($candidates) > 1 && $accumulated !== null) {
                $candidates = array_values(array_filter($candidates, static fn (string $code): bool => substr($code, 3) === substr($accumulated, 3)));
            }
            if (count($candidates) === 1) {
                return (string) $candidates[0];
            }
            if ($candidates !== []) {
                return null;
            }
        }
        return false;
    }
}
