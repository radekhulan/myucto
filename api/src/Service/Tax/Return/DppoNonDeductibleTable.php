<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Tabulka A přílohy č. 1 II. oddílu: rozdělení nákladů z ř. 40 podle účtových skupin účtové
 * třídy 5 (věta `VetaU`, nejvýš 12 řádků; součet nese `VetaE kc_dpp_a12`).
 *
 * Skupiny z účetnictví dodává {@see DppoReturnDataProvider} (`non_deductible_groups`,
 * `disposal_increase_groups`). Ruční položka na ř. 40 účtovou skupinu nemá, proto má vlastní
 * řádek se svým textem. Řádky se zaokrouhlují průběžným součtem, aby jejich úhrn dal přesně
 * ř. 40: EPO obě částky porovnává.
 *
 * Čistá třída bez databáze.
 */
final class DppoNonDeductibleTable
{
    public const MAX_ROWS = 12;
    private const NAME_LENGTH = 60;
    private const OTHER = 'Ostatní ruční úpravy';

    private const GROUPS = [
        '50' => 'Spotřebované nákupy',
        '51' => 'Služby',
        '52' => 'Osobní náklady',
        '53' => 'Daně a poplatky',
        '54' => 'Jiné provozní náklady',
        '55' => 'Odpisy, rezervy a opravné položky v provozní oblasti',
        '56' => 'Finanční náklady',
        '57' => 'Rezervy a opravné položky ve finanční oblasti',
        '58' => 'Změna stavu zásob vlastní činnosti a aktivace',
    ];

    /**
     * @param array<string,mixed> $data podklady z DppoReturnDataProvider
     * @param float $travelAddback PHM vrácené při paušálu na dopravu (§ 24 odst. 2 písm. zt)
     * @param list<array{text:string,amount:float}> $manualItems ruční položky zařazené na ř. 40
     * @return list<array{name:string,amount:float}>|null null = podklady rozpad nenesou
     */
    public static function build(array $data, float $travelAddback, array $manualItems, float $line40): ?array
    {
        if (!is_array($data['non_deductible_groups'] ?? null)) {
            return null;
        }
        $groups = [];
        $add = static function (int|string $group, float $amount) use (&$groups): void {
            $groups[(string) $group] = round(($groups[(string) $group] ?? 0.0) + $amount, 2);
        };
        foreach ([$data['non_deductible_groups'], (array) ($data['disposal_increase_groups'] ?? [])] as $source) {
            foreach ($source as $group => $amount) {
                $add($group, (float) $amount);
            }
        }
        $add('54', (float) ($data['disposal_nondeductible_residual'] ?? 0));
        $add('56', max(0.0, (float) ($data['securities_cost_excess'] ?? 0)));
        ksort($groups, SORT_STRING);

        $rows = [];
        foreach ($groups as $group => $amount) {
            if ($amount !== 0.0) {
                $rows[] = ['name' => self::groupName((string) $group), 'amount' => $amount];
            }
        }
        if ($travelAddback > 0.0) {
            $rows[] = ['name' => self::groupName('50') . ' (PHM při paušálu na dopravu)', 'amount' => $travelAddback];
        }
        foreach ($manualItems as $item) {
            $text = trim($item['text']);
            $rows[] = ['name' => $text !== '' ? $text : self::OTHER, 'amount' => $item['amount']];
        }
        return self::round($rows, $line40);
    }

    /** Neziskové přiznání: posouzení nákladů účtovou skupinu nenese, ř. 40 je jeden řádek. */
    public static function nonprofit(float $line40): array
    {
        return self::round([['name' => 'Náklady neuznané podle posouzení (§ 18a, § 24, § 25)', 'amount' => $line40]], $line40);
    }

    /**
     * @param list<array{name:string,amount:float}> $rows
     * @return list<array{name:string,amount:float}>
     */
    private static function round(array $rows, float $line40): array
    {
        if (count($rows) > self::MAX_ROWS) {
            $rest = array_splice($rows, self::MAX_ROWS - 1);
            $rows[] = ['name' => self::OTHER, 'amount' => round(array_sum(array_column($rest, 'amount')), 2)];
        }
        $out = [];
        $sum = 0.0;
        $reported = 0.0;
        $last = count($rows) - 1;
        foreach ($rows as $i => $row) {
            $sum = round($sum + $row['amount'], 2);
            $amount = ($i === $last ? $line40 : TaxFormAmount::kc($sum)) - $reported;
            $reported += $amount;
            if ($amount !== 0.0) {
                $out[] = ['name' => mb_substr($row['name'], 0, self::NAME_LENGTH), 'amount' => $amount];
            }
        }
        return $out;
    }

    private static function groupName(string $group): string
    {
        return $group . ' ' . (self::GROUPS[$group] ?? 'Náklady');
    }
}
