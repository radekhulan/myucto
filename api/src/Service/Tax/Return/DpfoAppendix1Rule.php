<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Kdy přiznání DPFO (DPFDP7) obsahuje Přílohu č. 1 (§ 7 ZDP): VetaT, Vetac, VetaU,
 * VetaC/VetaE, VetaB.priloha1 a VetaO.kc_zd7.
 *
 * Pokyny k DAP (25 5405/1, úvod): „nemáte-li věcnou náplň pro celé přílohy (1 až 3),
 * k DAP je nepřikládejte". Poplatník bez příjmů i výdajů § 7 (typicky paušalista, který
 * v roce nic nefakturoval) Přílohu č. 1 nepřikládá a ř. 37 zůstává prázdný. Zkušební EPO
 * 20. 12. 2026 takovou přílohu s nulami odmítlo kritickými chybami („Je účtováno dle §7
 * a nejsou vyplněny údaje v části B Přílohy č.1", „jsou uplatněny výdaje procentem
 * z příjmů, a přesto není u hlavní činnosti v 2. oddílu části B uvedena výše příjmů/výdajů"
 * a nesouhlasné součty části B), protože VetaT s `vyd7proc` tvrdí činnost, kterou
 * tabulka B nedokládá.
 *
 * Věcnou náplní je cokoli, co by se v příloze objevilo jako nenulový údaj: příjmy, výdaje,
 * rozdíl či výsledek hospodaření, úpravy podle § 5 a § 23 a u daňové evidence s dokončenou
 * uzávěrkou nenulová tabulka majetku a dluhů podle § 7b. FO s účetnictvím přílohu nese
 * vždy (výkazy, roční úhrn čistého obratu).
 *
 * Sdílí ho XML builder i předpodací validátor, aby validátor nevyžadoval činnosti a NACE
 * pro přílohu, která se do podání nedostane, a naopak.
 */
final class DpfoAppendix1Rule
{
    /** @param array<string,mixed> $s7 klíč `s7` výstupu {@see DpfoReturnCalculator::compute()} */
    public static function hasContent(array $s7): bool
    {
        if (($s7['accounting_mode'] ?? '') === 'double_entry') {
            return true;
        }
        foreach (['income', 'expenses', 'before_adjustments', 'base', 'increase', 'decrease'] as $key) {
            if (round((float) ($s7[$key] ?? 0), 2) !== 0.0) {
                return true;
            }
        }
        $closing = is_array($s7['closing'] ?? null) ? $s7['closing'] : null;
        if ($closing !== null && ($closing['status'] ?? '') === 'final'
            && DpfoTaxEvidenceRule::declaresTaxEvidence((string) ($s7['accounting_mode'] ?? ''), (string) ($s7['expense_mode'] ?? ''))) {
            foreach (['opening_balances', 'closing_balances'] as $side) {
                foreach ((array) ($closing[$side] ?? []) as $value) {
                    if (is_numeric($value) && round((float) $value, 2) !== 0.0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
