<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

/**
 * Normalizace výstupu čtečky podkladů J6 pro zlaté fixtury: id řádků, zápisů a dalších záznamů nahradí pořadím prvního
 * výskytu, aby šel výstup porovnat napříč běhy nad stejnými syntetickými daty.
 */
final class J6GoldenNormalizer
{
    /** Id (klíče `id`, `*_id`, `*_ids`, číselné klíče map a řetězce `druh:číslo`) nahradí pořadím prvního výskytu podle druhu. */
    public static function normalize(array $value): array
    {
        $ids = [];
        $walk = static function (mixed $node, string $kind) use (&$walk, &$ids): mixed {
            // Řádky a zápisy mají jedno číslování napříč klíči (`line:N`, `line_id`, `lineId`, `*_line_id`), aby se
            // poznalo, když čtečka do různých polí dá jiný řádek.
            $map = static function (string $kind, int|string $id) use (&$ids): int {
                $space = strtolower($kind);
                if (!str_contains($space, '#key')) {
                    if (str_contains($space, 'line')) $space = 'line';
                    elseif (str_contains($space, 'entry')) $space = 'entry';
                }
                return $ids[$space][$id] ??= count($ids[$space] ?? []) + 1;
            };
            if (is_array($node)) {
                $list = array_is_list($node);
                $out = [];
                foreach ($node as $key => $item) {
                    // Mapa `dimensions` (projekce alokace) nese id hodnot dimenzí podle typu.
                    $childKind = $list ? $kind : ($kind === 'dimensions' ? 'dimension_value_id' : (string) $key);
                    $outKey = !$list && is_int($key) ? '#' . $map($kind . '#key', $key) : $key;
                    $out[$outKey] = $walk($item, $childKind);
                }
                return $out;
            }
            $idKey = $kind === 'id' || str_ends_with($kind, '_id') || str_ends_with($kind, '_ids') || $kind === 'entryId' || $kind === 'lineId';
            if (is_int($node) && $idKey) return '#' . $map($kind, $node);
            if (is_string($node) && preg_match('/^([a-z_]+):(\d+)$/', $node, $m)) return $m[1] . ':#' . $map($m[1], $m[2]);
            return $node;
        };
        return $walk($value, '');
    }
}
