<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

/**
 * Rozloží řádky sloupcového pohledu ({@see StatementAccountColumns}) na dvě samostatné strany:
 * aktiva a pasiva, náklady a výnosy. Nic nepočítá, jen přeskupí hodnoty, které už řádky nesou,
 * takže tisk pod sebou i vedle sebe ukazuje totéž co obrazovka a XLSX.
 * Obdoba `web/src/utils/statementSides.ts`.
 */
final class StatementAccountSides
{
    /** Skupiny pod mezisoučtem činností: do VH před zdaněním nepatří. */
    private const EXTRA_SECTIONS = ['tax', 'transfer'];

    private const AMOUNTS = ['ps', 'month', 'ytd', 'ks'];

    /**
     * Skupiny v pořadí výkazu: rozvaha má jednu skupinu bez klíče, výsledovka skupinu za každou
     * činnost. `activities` je mezisoučet všech činností. Strana ho ukazuje, jen když pod ním má
     * ještě účty daně nebo převodu podílu (`*_extra`), jinak by jen opakoval konečný součet.
     *
     * @param array<string,mixed> $part `columns.balance` nebo `columns.profit_loss`
     * @return array{
     *   groups: list<array{key:?string, left:list<array<string,mixed>>, right:list<array<string,mixed>>, left_total:?array<string,float>, right_total:?array<string,float>}>,
     *   left_total: array<string,float>, right_total: array<string,float>,
     *   result: ?array<string,float>, with_result: ?array<string,float>,
     *   results: list<array{key:string, amounts:array<string,float>}>,
     *   left_extra: list<string>, right_extra: list<string>
     * }
     */
    public static function split(array $part): array
    {
        $groups = [];
        $results = [];
        $result = null;
        $withResult = null;
        foreach ($part['lines'] as $line) {
            switch ($line['kind']) {
                case 'section':
                    $groups[] = self::emptyGroup((string) $line['key']);
                    break;
                case 'cells':
                    if ($groups === []) {
                        $groups[] = self::emptyGroup(null);
                    }
                    $last = array_key_last($groups);
                    foreach (['left', 'right'] as $side) {
                        if ($line[$side] !== null) {
                            $groups[$last][$side][] = $line[$side];
                        }
                    }
                    break;
                case 'total':
                    if ($line['key'] === 'section') {
                        $last = array_key_last($groups);
                        $groups[$last]['left_total'] = $line['left'];
                        $groups[$last]['right_total'] = $line['right'];
                    } elseif ($line['key'] === 'activities') {
                        $groups[] = ['left_total' => $line['left'], 'right_total' => $line['right']] + self::emptyGroup('activities');
                    } elseif ($line['key'] === 'balance_with_result') {
                        $withResult = $line['right'];
                    }
                    break;
                case 'result':
                    if ($line['key'] === 'profit_row') {
                        $result = $line['amounts'];
                    }
                    $results[] = ['key' => (string) $line['key'], 'amounts' => $line['amounts']];
                    break;
            }
        }

        $extra = ['left' => [], 'right' => []];
        foreach ($groups as $group) {
            foreach (['left', 'right'] as $side) {
                if (in_array($group['key'], self::EXTRA_SECTIONS, true) && $group[$side] !== []) {
                    $extra[$side][] = (string) $group['key'];
                }
            }
        }

        return [
            'groups'      => $groups,
            'left_total'  => $part['left_total'],
            'right_total' => $part['right_total'],
            'result'      => $result,
            'with_result' => $withResult,
            'results'     => $results,
            'left_extra'  => $extra['left'],
            'right_extra' => $extra['right'],
        ];
    }

    /**
     * Nejdelší vytištěná částka každého sloupce přes obě strany i součty. Tisk podle ní dělí šířku,
     * aby na názvy účtů zbylo co nejvíc místa a částky se přitom nelámaly.
     *
     * @param array<string,mixed> $part
     * @param callable(float):string $format
     * @return array{ps:string, month:string, ytd:string, ks:string}
     */
    public static function widestAmounts(array $part, callable $format): array
    {
        $widest = array_fill_keys(self::AMOUNTS, '');
        $rows = [$part['left_total'], $part['right_total']];
        foreach ($part['lines'] as $line) {
            foreach (['left', 'right', 'amounts'] as $side) {
                if (isset($line[$side])) {
                    $rows[] = $line[$side];
                }
            }
        }
        foreach ($rows as $row) {
            foreach (self::AMOUNTS as $key) {
                $text = $format((float) $row[$key]);
                if (strlen($text) > strlen($widest[$key])) {
                    $widest[$key] = $text;
                }
            }
        }
        return $widest;
    }

    /** @return array{key:?string, left:list<array<string,mixed>>, right:list<array<string,mixed>>, left_total:null, right_total:null} */
    private static function emptyGroup(?string $key): array
    {
        return ['key' => $key, 'left' => [], 'right' => [], 'left_total' => null, 'right_total' => null];
    }
}
