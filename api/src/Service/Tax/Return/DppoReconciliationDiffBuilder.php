<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoClassificationBridge;

/**
 * Diff „náš výpočet vs. podané přiznání" (Featura A, `private/REAL_data_followup_UX.md` §A).
 * Čistá, testovatelná třída bez DB — vstup jsou řádky z {@see DppoReturnCalculator::compute()}
 * (`lines`) a struktura z {@see DppoEpoXmlParser::parse()}, výstup je řádek-po-řádku srovnání
 * pro FE tabulku s drill-downem (zelené/červené řádky).
 *
 * Tolerance 1 Kč (zaokrouhlovací šum mezi haléřovým vnitřním výpočtem a celokorunovým EPO XML).
 * Řádky, které EPO XML nemá vyplněné vůbec, se berou jako 0 (shodná konvence jako
 * {@see DppoXmlBuilder}: nulové atributy se v podání nevyplňují).
 */
final class DppoReconciliationDiffBuilder
{
    private const TOLERANCE = 1.0;

    /** Ř. 220 — základ daně před odečty (ř. 200 − ř. 201 − ř. 210). */
    private const LINE_BASE_AFTER_PARTNERS = 220;

    /** Ř. 330 — daň z obecného základu po zápočtu ({@see DppoXmlBuilder::controlTaxLine330()}). */
    private const LINE_CONTROL_TAX = 330;

    /**
     * Řádky podaného přiznání k porovnání: řádky II. oddílu z parseru a ř. 220 a 330, které
     * parser vede mezi ostatními atributy (`kc_ii_220`, `kc_ii320_330`), protože do podání
     * je builder píše mimo {@see DppoXmlBuilder::LINE_ATTR}.
     *
     * @param array<string,mixed> $parsed výstup {@see DppoEpoXmlParser::parse()}
     * @return array<int,float>
     */
    public static function filedLines(array $parsed): array
    {
        $lines = (array) ($parsed['lines'] ?? []);
        if (isset($parsed['extra']['kc_ii_220']['value'])) {
            $lines[self::LINE_BASE_AFTER_PARTNERS] = (float) $parsed['extra']['kc_ii_220']['value'];
        }
        if (isset($parsed['extra']['kc_ii320_330']['value'])) {
            $lines[self::LINE_CONTROL_TAX] = (float) $parsed['extra']['kc_ii320_330']['value'];
        }
        return $lines;
    }

    /**
     * Podané přiznání neziskovky nese zápornou částku, kterou výpočet převádí na ř. 62 (vyloučené příjmy) nebo 162 (neuznané
     * náklady z ř. 40): rozdíl na těchto řádcích je jen přesun, bez vysvětlení by vypadal jako chyba. Nesedí-li částky, změnilo se i něco jiného a nehlásí se nic.
     *
     * @param array<string,mixed> $result výstup {@see DppoReturnCalculator::compute()}
     * @param list<array<string,mixed>> $rows řádky z {@see build()}
     */
    public static function movedNegativeLinesNotice(array $result, array $rows): ?string
    {
        if (!isset($result['nonprofit'])) {
            return null;
        }
        $filed = array_column($rows, 'filed_value', 'line');
        $ours = array_column($rows, 'our_value', 'line');
        $moved = array_filter(array_intersect_key($filed, NonprofitDppoClassificationBridge::NEGATIVE_TEXTS),
            static fn (float $value, int $line): bool => $value < 0.0 && $ours[$line] === 0.0, ARRAY_FILTER_USE_BOTH);
        $cost = ($filed[40] ?? 0.0) < 0.0 && $ours[40] === 0.0 ? -$filed[40] : 0.0;
        if ($moved === [] && $cost === 0.0) return null;

        $previousCents = $totalCents = 0;
        $expected = [];
        foreach ($result['nonprofit']['bridge']['line62_items'] ?? [] as $item) {
            $line = $item['line'];
            $cents = $item['amount_cents'];
            $totalCents += $cents;
            if ($item['text'] === (NonprofitDppoClassificationBridge::REVERSAL_TEXTS[$line] ?? null)) {
                $previousCents += $cents;
            } elseif (TaxFormAmount::kc($cents / 100) > 0) {
                $expected[$line] = -TaxFormAmount::kc($cents / 100);
            }
        }
        ksort($expected);
        if ($expected !== $moved || TaxFormAmount::kc($previousCents / 100) !== ($filed[62] ?? 0.0)
            || TaxFormAmount::kc($totalCents / 100) !== ($ours[62] ?? 0.0)
            || TaxFormAmount::kc(($result['nonprofit']['bridge']['line_cents'][162] ?? 0) / 100) !== $cost
            || ($ours[162] ?? 0.0) - ($filed[162] ?? 0.0) !== $cost) {
            return null;
        }
        if ((isset($ours[70]) && $ours[70] - $filed[70] !== ($ours[62] ?? 0.0) - ($filed[62] ?? 0.0) + $cost)
            || (isset($ours[170]) && $ours[170] - $filed[170] !== $cost - array_sum($moved))) {
            return null;
        }
        $lines = [...($cost > 0.0 ? [40] : []), ...array_keys($moved)];
        $target = $moved === [] ? '162' : ($cost > 0.0 ? '62, z ř. 40 na ř. 162,' : '62');
        return 'Podané přiznání má zápornou částku na ř. ' . implode(', ', $lines) . '. Aplikace takovou částku uvádí na ř. ' . $target
            . ' se zvláštní přílohou, rozdíl na těchto řádcích a v součtech na ř. 70 a 170 proto vzniká přesunem mezi řádky.';
    }

    /**
     * @param list<array{line:int,code:string,label:string,value:float,source:string}> $ourLines
     * @param array<int,float> $filedLines číslo řádku → hodnota z podaného XML
     * @return array{
     *   rows: list<array{line:int,code:string,label:string,our_value:float,filed_value:float,
     *     diff:float,match:bool,filed_present:bool}>,
     *   matched: int, mismatched: int, max_abs_diff: float, max_abs_diff_line: ?int,
     * }
     */
    /**
     * Tabulka B přílohy č. 1 II. oddílu (odpisy): hodnoty výpočtu ({@see DppoXmlBuilder::tableBValues()})
     * proti atributům VetaF podaného přiznání. Řádky jsou čísla řádků tabulky B; atribut,
     * který výpočet nezná, se ukáže s vlastním jménem.
     *
     * @param array<string,int> $ours  atribut VetaF → Kč
     * @param array<string,int> $filed atribut VetaF → Kč
     * @return array<string,mixed> stejný tvar jako {@see build()}
     */
    public function buildTableB(array $ours, array $filed): array
    {
        $attrs = array_unique(array_merge(array_keys($ours), array_keys($filed)));
        $order = array_flip(array_keys(DppoXmlBuilder::TABLE_B_ROWS));
        usort($attrs, static fn (string $a, string $b): int => [$order[$a] ?? 99, $a] <=> [$order[$b] ?? 99, $b]);
        $ourLines = [];
        $filedLines = [];
        foreach ($attrs as $i => $attr) {
            // Neznámý atribut dostane číslo za řádky tabulky, aby se nesrazil s jiným řádkem.
            $line = DppoXmlBuilder::TABLE_B_ROWS[$attr] ?? 100 + $i;
            $ourLines[] = ['line' => $line, 'code' => (string) (DppoXmlBuilder::TABLE_B_ROWS[$attr] ?? $attr),
                'label' => DppoXmlBuilder::TABLE_B_LABELS[$attr] ?? $attr, 'value' => (float) ($ours[$attr] ?? 0)];
            if (array_key_exists($attr, $filed)) {
                $filedLines[$line] = (float) $filed[$attr];
            }
        }
        return $this->build($ourLines, $filedLines);
    }

    public function build(array $ourLines, array $filedLines): array
    {
        $rows = [];
        $matched = 0;
        $mismatched = 0;
        $maxAbsDiff = 0.0;
        $maxAbsDiffLine = null;

        // Ř. 220 vypisuje výpočet jen s náplní ř. 201 nebo 210; podání ho nese vždy. Dopočítá se
        // stejně, jak ho píše DppoXmlBuilder.
        $ours = array_map('intval', array_column($ourLines, 'line'));
        if (array_key_exists(self::LINE_BASE_AFTER_PARTNERS, $filedLines) && !in_array(self::LINE_BASE_AFTER_PARTNERS, $ours, true)) {
            $byLine = array_column($ourLines, 'value', 'line');
            $ourLines[] = [
                'line' => self::LINE_BASE_AFTER_PARTNERS,
                'code' => (string) self::LINE_BASE_AFTER_PARTNERS,
                'label' => TaxReturnLineCatalog::PO[self::LINE_BASE_AFTER_PARTNERS] ?? 'ř. 220',
                'value' => round(DppoXmlBuilder::line220(array_map('floatval', $byLine)), 2),
            ];
            $ours[] = self::LINE_BASE_AFTER_PARTNERS;
        }

        // Ř. 330 výpočet do řádků nedává; dopočítá se stejně, jak ho píše DppoXmlBuilder,
        // a porovná se, když ho podání nese (stejně jako ř. 220 výše).
        if (array_key_exists(self::LINE_CONTROL_TAX, $filedLines) && !in_array(self::LINE_CONTROL_TAX, $ours, true)) {
            $byLine = array_map('floatval', array_column($ourLines, 'value', 'line'));
            $ourLines[] = [
                'line' => self::LINE_CONTROL_TAX,
                'code' => (string) self::LINE_CONTROL_TAX,
                'label' => TaxReturnLineCatalog::PO[self::LINE_CONTROL_TAX] ?? 'ř. 330',
                'value' => (float) (DppoXmlBuilder::controlTaxLine330($byLine) ?? 0),
            ];
            $ours[] = self::LINE_CONTROL_TAX;
        }

        // Řádek, který náš výpočet nevykazuje (řádky ručních položek s explicitním řádkem
        // jsou ve výpisu jen nenulové), ale podání ho má, se porovná proti nule.
        foreach ($filedLines as $line => $value) {
            if (!in_array((int) $line, $ours, true) && round((float) $value, 2) !== 0.0) {
                $ourLines[] = ['line' => (int) $line, 'code' => (string) $line, 'label' => TaxReturnLineCatalog::PO[(int) $line] ?? 'ř. ' . $line, 'value' => 0.0];
            }
        }
        usort($ourLines, static fn (array $a, array $b): int => (int) $a['line'] <=> (int) $b['line']);

        foreach ($ourLines as $l) {
            $line = (int) $l['line'];
            $our = round((float) $l['value'], 2);
            $present = array_key_exists($line, $filedLines);
            $filed = $present ? round($filedLines[$line], 2) : 0.0;
            $diff = round($our - $filed, 2);
            $isMatch = abs($diff) <= self::TOLERANCE;

            if ($isMatch) {
                $matched++;
            } else {
                $mismatched++;
            }
            if (abs($diff) > $maxAbsDiff) {
                $maxAbsDiff = abs($diff);
                $maxAbsDiffLine = $line;
            }

            $rows[] = [
                'line' => $line,
                'code' => (string) $l['code'],
                'label' => (string) $l['label'],
                'our_value' => $our,
                'filed_value' => $filed,
                'diff' => $diff,
                'match' => $isMatch,
                'filed_present' => $present,
            ];
        }

        return [
            'rows' => $rows,
            'matched' => $matched,
            'mismatched' => $mismatched,
            'max_abs_diff' => $maxAbsDiff,
            'max_abs_diff_line' => $maxAbsDiffLine,
        ];
    }
}
