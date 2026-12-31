<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/** Výpočty nároků zdrojů bez databáze (#403): přenos záporného účtu, rozdělení na řádky a uznatelná dotace. Vše v haléřích. */
final class FundingClaimMath
{
    /**
     * Záporná částka účtu sníží ostatní účty téhož dokladu v pořadí, ve kterém přijdou (podle čísla účtu). Je-li záporný celý
     * doklad, zůstane s `$keepNegative` záporný, jinak je nula: oprava smí snížit svůj doklad nejvýš na nulu.
     *
     * @param array<int,int> $amounts účet => částka @return array<int,int>
     */
    public static function transfer(array $amounts, bool $keepNegative): array
    {
        $total = array_sum($amounts);
        if ($total <= 0 && !$keepNegative) return array_map(static fn(): int => 0, $amounts);
        // Znaménko, které doklad má; opačné částky se do něj rozpustí.
        $sign = $total < 0 ? -1 : 1;
        $rest = 0;
        foreach ($amounts as $amount) if ($amount * $sign < 0) $rest += abs($amount);
        foreach ($amounts as $account => $amount) {
            $size = max(0, $amount * $sign);
            $taken = min($size, $rest);
            $rest -= $taken;
            $amounts[$account] = ($size - $taken) * $sign;
        }
        return $amounts;
    }

    /** Sníží kladné částky v daném pořadí tak, aby součet nepřesáhl strop. @param array<int,int> $amounts @return array<int,int> */
    public static function cap(array $amounts, int $cap): array
    {
        $over = array_sum($amounts) - max(0, $cap);
        foreach ($amounts as $account => $amount) {
            if ($over <= 0) break;
            $taken = min(max(0, $amount), $over);
            $amounts[$account] = $amount - $taken;
            $over -= $taken;
        }
        return $amounts;
    }

    /**
     * Rozdělí nároky zdrojů na řádky jednoho účtu dokladu. Nejdřív každý zdroj v pořadí podle id dostane řádky s vlastním dílem
     * a zbytek doplní z volných řádků; co se nevešlo kvůli pořadí, uvolní přesun jiného zdroje na jeho další povolený řádek.
     * Nerozdělené tak zůstane jen skutečné přečerpání.
     *
     * @param array<int,int> $claims zdroj => částka
     * @param array<int,array<int,int>> $own zdroj => povolený řádek => vlastní díl (0 = řádek smí použít, díl na něm nemá)
     * @param array<int,int> $free řádek => volná částka
     * @param array<int,string> $groupOf řádek => skupina oprav
     * @param array<string,int> $caps skupina => kolik nákladu skupiny jde ještě financovat
     * @return array{assigned:array<int,array<int,int>>,unplaced:array<int,int>,free:array<int,int>,caps:array<string,int>}
     */
    public static function distribute(array $claims, array $own, array $free, array $groupOf, array $caps): array
    {
        $assigned = $unplaced = [];
        foreach ($claims as $source => $claim) {
            $assigned[$source] = [];
            foreach ([true, false] as $ownShare) {
                foreach ($own[$source] ?? [] as $line => $share) {
                    $take = min($claim, $free[$line], $caps[$groupOf[$line]], $ownShare ? max(0, $share) : PHP_INT_MAX);
                    if ($take <= 0) continue;
                    self::put($assigned, $free, $caps, $groupOf, $source, $line, $take);
                    $claim -= $take;
                }
            }
            $unplaced[$source] = $claim;
        }
        foreach ($unplaced as $source => $rest) {
            while ($rest > 0 && ($path = self::path($source, $own, $assigned, $free, $groupOf, $caps)) !== null) {
                $amount = min($rest, $path['amount']);
                foreach ($path['moves'] as [$mover, $line, $sign]) self::put($assigned, $free, $caps, $groupOf, $mover, $line, $sign * $amount);
                $rest -= $amount;
            }
            $unplaced[$source] = $rest;
        }
        foreach ($assigned as &$lines) {
            $lines = array_filter($lines);
            ksort($lines);
        }
        unset($lines);
        return ['assigned' => $assigned, 'unplaced' => $unplaced, 'free' => $free, 'caps' => $caps];
    }

    private static function put(array &$assigned, array &$free, array &$caps, array $groupOf, int $source, int $line, int $amount): void
    {
        $assigned[$source][$line] = ($assigned[$source][$line] ?? 0) + $amount;
        $free[$line] -= $amount;
        $caps[$groupOf[$line]] -= $amount;
    }

    /**
     * Nejkratší řetěz přesunů, který zdroji uvolní místo: [zdroj, řádek, +1 přidat | -1 ubrat].
     *
     * @return ?array{amount:int,moves:list<array{0:int,1:int,2:int}>}
     */
    private static function path(int $source, array $own, array $assigned, array $free, array $groupOf, array $caps): ?array
    {
        $queue = [[$source, [], PHP_INT_MAX]];
        $seen = [$source => true];
        while ($queue !== []) {
            [$at, $moves, $amount] = array_shift($queue);
            foreach (array_keys($own[$at] ?? []) as $line) {
                $group = $groupOf[$line];
                if ($free[$line] > 0 && $caps[$group] > 0) return ['amount' => min($amount, $free[$line], $caps[$group]), 'moves' => [...$moves, [$at, $line, 1]]];
                // Plný řádek uvolní ten, kdo na něm je; plnou skupinu kdokoli na kterémkoli jejím řádku.
                foreach ($assigned as $other => $lines) {
                    if (isset($seen[$other])) continue;
                    foreach ($lines as $taken => $size) {
                        if ($size <= 0 || ($taken !== $line && ($free[$line] <= 0 || $groupOf[$taken] !== $group))) continue;
                        $seen[$other] = true;
                        $step = $taken === $line ? $size : min($size, $free[$line]);
                        $queue[] = [$other, [...$moves, [$at, $line, 1], [$other, $taken, -1]], min($amount, $step)];
                        break;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Uznatelná dotace = nejnižší z přiznané částky, podílu na nákladech akce a nákladů hrazených ze zdroje. Podíl se počítá
     * přesným zlomkem a zaokrouhluje dolů na haléře. `decided_by` vypisuje všechny částky, které výsledek určily.
     *
     * @return array{cents:int,share_cents:?int,decided_by:list<string>}
     */
    public static function eligible(int $budget, ?string $percent, ?int $actionBudget, int $action, int $claimed): array
    {
        $action = max(0, $action);
        $share = match (true) {
            $percent !== null => (int) bcdiv(bcmul((string) $action, $percent, 4), '100', 0),
            $actionBudget !== null => (int) bcdiv(bcmul((string) $budget, (string) $action, 0), (string) $actionBudget, 0),
            default => null,
        };
        $limits = array_filter(['granted' => $budget, 'share' => $share, 'funded' => max(0, $claimed)], static fn(?int $cents): bool => $cents !== null);
        $cents = min($limits);
        return ['cents' => $cents, 'share_cents' => $share, 'decided_by' => array_keys($limits, $cents, true)];
    }
}
