<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

/**
 * Jediný zdroj pravdy o rozdělení částečného čerpání zálohy s daňovým dokladem k platbě
 * (DDKP) na skupiny jeho řádků (sazby DPH).
 *
 * Používá ho vydaná strana ({@see \MyInvoice\Service\Invoice\AdvancePartialDrawdown})
 * i přijatá ({@see \MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction::drawdown()}):
 *   - čerpání, které zálohu vyčerpá, bere přesný zbytek základu i částky s DPH každé
 *     skupiny, takže součet odpočtů všech konečných faktur sedí na DDKP bez haléřového driftu,
 *   - menší čerpání se dělí v poměru dosud nevyčerpaných částek skupin (ve zvoleném základu),
 *     poslední skupina dostane rozdíl do zadané částky, druhý údaj se dopočte sazbou.
 *
 * Zbytek skupin počítá volající z uložených odpočtových řádků ostatních faktur, takže
 * haléřové rozdíly z přepočtu řádků (InvoiceMath) se nesčítají, vyrovná je čerpání,
 * které zálohu vyčerpá.
 */
final class AdvanceDrawAllocation
{
    public const BASIS_GROSS = 'gross';
    public const BASIS_NET = 'net';
    public const TOLERANCE = 0.01;

    /**
     * @template K of array-key
     * @param array<K, array{base:float, gross:float, rate:float}> $rest nevyčerpaný zbytek skupin (jen kladné)
     * @param 'gross'|'net' $basis v čem je zadaná `$amount`: s DPH, nebo bez DPH
     * @return array<K, array{base:float, gross:float}> čerpání po skupinách (kladná čísla)
     */
    public static function split(array $rest, float $amount, string $basis = self::BASIS_GROSS): array
    {
        $key = $basis === self::BASIS_NET ? 'base' : 'gross';
        $available = 0.0;
        foreach ($rest as $r) {
            $available += $r[$key];
        }
        $available = round($available, 2);
        if ($rest === [] || $available <= 0.0) {
            return [];
        }
        $out = [];
        if ($amount >= $available - self::TOLERANCE) {
            foreach ($rest as $group => $r) {
                $out[$group] = ['base' => $r['base'], 'gross' => $r['gross']];
            }
            return $out;
        }
        $allocated = 0.0;
        $groups = array_keys($rest);
        $last = end($groups);
        foreach ($rest as $group => $r) {
            $part = $group === $last
                ? round($amount - $allocated, 2)
                : round($amount * $r[$key] / $available, 2);
            $allocated += $part;
            $factor = 1 + $r['rate'] / 100;
            $out[$group] = [
                'base'  => $key === 'base' ? $part : round($part / $factor, 2),
                'gross' => $key === 'gross' ? $part : round($part * $factor, 2),
            ];
        }
        return $out;
    }
}
