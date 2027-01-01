<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/**
 * Rozdělení uznatelné dotace zdroje na řádky nákladů pro převzetí do J6 (#403), bez databáze a v haléřích.
 *
 * Které z hrazených nákladů dotace kryje, když na všechny nestačí, zákon neříká. Poměrné dělení je volba programu: nezávisí na
 * pořadí dokladů a přednost před ním má vyúčtování poskytovateli.
 */
final class FundingShare
{
    /**
     * Poměrné dělení částky podle vah: haléře dolů, zbylé po jednom dílům s největším zbytkem, při shodě dříve uvedenému.
     * Díl svou váhu nikdy nepřesáhne. Null = částka se do vah nevejde.
     *
     * @template K of array-key
     * @param array<K,int> $weights nezáporné váhy v pořadí, které rozhoduje shodu @return ?array<K,int>
     */
    public static function split(int $cents, array $weights): ?array
    {
        if ($cents < 0 || array_any($weights, static fn(int $weight): bool => $weight < 0)) throw new \InvalidArgumentException('Dělená částka a váhy nesmějí být záporné.');
        $total = (string) array_sum($weights);
        if (bccomp((string) $cents, $total, 0) > 0) return null;
        if ($cents === 0) return array_map(static fn(): int => 0, $weights);
        $out = $rest = [];
        foreach ($weights as $key => $weight) {
            // Součin dvou částek v haléřích se do celého čísla vejít nemusí.
            $product = bcmul((string) $cents, (string) $weight, 0);
            $out[$key] = (int) bcdiv($product, $total, 0);
            $rest[$key] = bcmod($product, $total, 0);
        }
        // Řazení je stabilní, shodu proto rozhodne pořadí vah.
        uasort($rest, static fn(string $a, string $b): int => bccomp($b, $a, 0));
        foreach (array_slice(array_keys($rest), 0, $cents - array_sum($out)) as $key) ++$out[$key];
        return $out;
    }

    /**
     * Nárok zdroje na jednom dokladu podle účtů: záporný účet (dobropis zaúčtovaný jinam než faktura) sníží poměrně kladné účty
     * téhož dokladu. Doklad, který je záporný celý, žádnou váhu nemá; zdroji už snížil uznatelnou dotaci.
     *
     * @param array<int|string,int> $accounts účet => nárok se znaménkem @return array<int|string,int> jen kladné účty
     */
    public static function net(array $accounts): array
    {
        $positive = array_filter($accounts, static fn(int $cents): bool => $cents > 0);
        ksort($positive);
        return array_filter(self::split(max(0, array_sum($accounts)), $positive) ?? throw new \LogicException('Čistý nárok dokladu převyšuje jeho kladné účty.'));
    }

    /**
     * Částka zdroje na řádky: nejdřív na položky rozpočtu a náklady mimo ně (váha = nárok položky, nejvýš její limit), pak v položce
     * na řádky. Null = částka se do limitů a nároků nevejde, zdroj se převzít nedá.
     *
     * @param list<int> $limits limity položek rozpočtu v pořadí položek
     * @param array<int,array{item:?int,cents:int}> $lines řádek nákladu => položka rozpočtu (null = mimo položky) a nárok zdroje
     * @return ?array<int,int> řádek nákladu => částka
     */
    public static function lines(int $cents, array $limits, array $lines): ?array
    {
        ksort($lines);
        $groups = array_fill(0, count($limits) + 1, []);
        foreach ($lines as $line => ['item' => $item, 'cents' => $claim]) $groups[$item ?? count($limits)][$line] = $claim;
        $weights = array_map(array_sum(...), $groups);
        foreach ($limits as $item => $limit) $weights[$item] = min($limit, $weights[$item]);
        $shares = self::split($cents, $weights);
        if ($shares === null) return null;
        $out = [];
        foreach ($groups as $item => $group) $out += self::split($shares[$item], $group) ?? throw new \LogicException('Díl položky převyšuje její nároky.');
        ksort($out);
        return $out;
    }
}
