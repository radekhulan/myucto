<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Posting;

final class PayrollPostingProportion
{
    /**
     * @template TKey of array-key
     * @param non-empty-array<TKey,int> $weights
     * @return array<TKey,int>
     */
    public static function split(int $amount, array $weights): array
    {
        $negative = $amount < 0;
        if ($amount === PHP_INT_MIN) {
            throw new \OverflowException('Účetní částka přesahuje celočíselný rozsah.');
        }
        $absolute = abs($amount);
        $totalWeight = 0;
        foreach ($weights as $weight) {
            if ($weight <= 0) {
                throw new \DomainException('Část pracovního vztahu nemá kladnou váhu.');
            }
            if ($weight > PHP_INT_MAX - $totalWeight) {
                throw new \OverflowException('Součet vah přesahuje celočíselný rozsah.');
            }
            $totalWeight += $weight;
        }
        $shares = [];
        $remainders = [];
        $allocated = 0;
        foreach ($weights as $index => $weight) {
            if ($absolute > intdiv(PHP_INT_MAX, $weight)) {
                [$share, $remainder] = bcdivmod(bcmul((string) $absolute, (string) $weight, 0), (string) $totalWeight, 0);
                $shares[$index] = (int) $share;
                $remainders[$index] = (int) $remainder;
            } else {
                $product = $absolute * $weight;
                $shares[$index] = intdiv($product, $totalWeight);
                $remainders[$index] = $product % $totalWeight;
            }
            $allocated += $shares[$index];
        }
        $order = array_keys($weights);
        $priority = array_flip($order);
        usort($order, static fn (int|string $left, int|string $right): int =>
            ($remainders[$right] <=> $remainders[$left]) ?: ($priority[$left] <=> $priority[$right]));
        for ($i = 0, $rest = $absolute - $allocated; $i < $rest; $i++) {
            $shares[$order[$i]]++;
        }

        return $negative
            ? array_map(static fn (int $share): int => -$share, $shares)
            : $shares;
    }
}
