<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/** Uznatelná dotace zdroje bez databáze (#403). Vše v haléřích. */
final class FundingClaimMath
{
    /**
     * Uznatelná dotace = nejnižší z přiznané částky, podílu na nákladech akce a nákladů hrazených ze zdroje (po limitech položek rozpočtu). Podíl se počítá
     * přesným zlomkem a zaokrouhluje dolů na haléře. `decided_by` vypisuje všechny částky, které výsledek určily.
     *
     * @return array{cents:int,share_cents:?int,decided_by:list<string>}
     */
    public static function eligible(int $budget, ?string $percent, ?int $actionBudget, ?int $action, int $claimed): array
    {
        $action = max(0, $action ?? 0);
        $share = match (true) {
            $percent !== null => self::percentOf($action, $percent),
            $actionBudget !== null => (int) bcdiv(bcmul((string) $budget, (string) $action, 0), (string) $actionBudget, 0),
            default => null,
        };
        $limits = array_filter(['granted' => $budget, 'share' => $share, 'funded' => max(0, $claimed)], static fn(?int $cents): bool => $cents !== null);
        $cents = min($limits);
        return ['cents' => $cents, 'share_cents' => $share, 'decided_by' => array_keys($limits, $cents, true)];
    }

    /**
     * Hrazeno po limitech položek rozpočtu: z každé položky nejvýš její limit, náklady mimo položky celé. Záporný součet
     * položky se započte celý. Limit v procentech se počítá z přiznané dotace na haléře dolů; jsou-li oba, platí nižší.
     *
     * @param list<array{title:string,account_prefixes:list<string>,limit_cents:?int,limit_percent:?string}> $items
     * @param array<int|string,int> $accounts hrazeno ze zdroje podle čísla účtu
     * @return array{limited_cents:int,outside_cents:int,items:list<array{title:string,account_prefixes:list<string>,limit_cents:int,claimed_cents:int,counted_cents:int,remaining_cents:int,over_cents:int}>}
     */
    public static function items(int $budget, array $items, array $accounts): array
    {
        $claimed = array_fill_keys(array_keys($items), 0);
        $outside = 0;
        foreach ($accounts as $code => $cents) {
            $item = self::itemOf((string) $code, $items);
            if ($item === null) $outside += $cents;
            else $claimed[$item] += $cents;
        }
        $rows = [];
        foreach ($items as $i => $item) {
            $limit = min(array_filter([$item['limit_cents'], $item['limit_percent'] === null ? null : self::percentOf($budget, $item['limit_percent'])], static fn(?int $cents): bool => $cents !== null));
            $rows[] = ['title' => $item['title'], 'account_prefixes' => $item['account_prefixes'], 'limit_cents' => $limit, 'claimed_cents' => $claimed[$i], 'counted_cents' => min($limit, $claimed[$i]),
                'remaining_cents' => min($limit, max(0, $limit - $claimed[$i])), 'over_cents' => max(0, $claimed[$i] - $limit)];
        }
        return ['limited_cents' => array_sum(array_column($rows, 'counted_cents')) + $outside, 'outside_cents' => $outside, 'items' => $rows];
    }

    /** Položka rozpočtu, které účet patří: rozhoduje nejdelší začátek čísla účtu. @param list<array{account_prefixes:list<string>}> $items */
    public static function itemOf(string $code, array $items): ?int
    {
        $found = null;
        $length = 0;
        foreach ($items as $i => $item) foreach ($item['account_prefixes'] as $prefix) {
            if (strlen($prefix) > $length && self::matchesPrefix($code, $prefix)) [$found, $length] = [$i, strlen($prefix)];
        }
        return $found;
    }

    /** Účet začíná daným číslem. Velikost písmen analytiky nerozhoduje, stejně jako v osnově (kód účtu je v ní bez rozlišení jedinečný). */
    public static function matchesPrefix(string $code, string $prefix): bool
    {
        return strncasecmp($code, $prefix, strlen($prefix)) === 0;
    }

    private static function percentOf(int $cents, string $percent): int
    {
        return (int) bcdiv(bcmul((string) $cents, $percent, 4), '100', 0);
    }

    /** Uznatelná částka zdroje závisí na nákladech akce. @param array<string,mixed> $source */
    public static function needsAction(array $source): bool
    {
        return $source['max_share_percent'] !== null || $source['action_budget_cents'] !== null;
    }
}
