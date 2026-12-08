<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/**
 * Rozložení dvousloupcového bloku údajů dokladu (Vystaveno, Splatnost, Var. symbol, …).
 *
 * Každý sloupec si drží své položky v pořadí. Celkem N vyplněných položek zabere
 * ceil(N / 2) řádků: přebytek delšího sloupce se přesune na konec kratšího, takže
 * žádný řádek nemá prázdnou půlku (kromě posledního při lichém počtu). Prázdné položky
 * (bez hodnoty) se vynechají. Popisek a hodnota zůstávají pohromadě.
 *
 * Sdílí šablona faktury (twig funkce `meta_rows`).
 */
final class MetaGridLayout
{
    /**
     * @param list<array{label:string,value:?string,mono?:bool}|null> $left
     * @param list<array{label:string,value:?string,mono?:bool}|null> $right
     * @return list<array{0:?array{label:string,value:string,mono:bool},1:?array{label:string,value:string,mono:bool}}>
     */
    public static function rows(array $left, array $right): array
    {
        $left = self::filled($left);
        $right = self::filled($right);

        $total = count($left) + count($right);
        if ($total === 0) {
            return [];
        }
        $rowCount = intdiv($total + 1, 2);

        $keptLeft = array_slice($left, 0, $rowCount);
        $keptRight = array_slice($right, 0, $rowCount);
        $overflowLeft = array_slice($left, $rowCount);
        $overflowRight = array_slice($right, $rowCount);
        $left = array_merge($keptLeft, $overflowRight);
        $right = array_merge($keptRight, $overflowLeft);

        $rows = [];
        for ($i = 0; $i < $rowCount; $i++) {
            $rows[] = [$left[$i] ?? null, $right[$i] ?? null];
        }
        $last = $rowCount - 1;
        if ($rows[$last][0] === null) {
            $rows[$last] = [$rows[$last][1], null];
        }
        return $rows;
    }

    /**
     * @param list<array<string,mixed>|null> $items
     * @return list<array{label:string,value:string,mono:bool}>
     */
    private static function filled(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $value = $item['value'] ?? null;
            if ($value === null || trim((string) $value) === '') {
                continue;
            }
            $out[] = [
                'label' => (string) ($item['label'] ?? ''),
                'value' => (string) $value,
                'mono' => (bool) ($item['mono'] ?? false),
            ];
        }
        return $out;
    }
}
