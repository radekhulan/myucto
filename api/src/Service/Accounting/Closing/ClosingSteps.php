<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Closing;

use MyInvoice\Service\Accounting\AccountingFrameworkService;

/**
 * Kroky průvodce uzávěrkou na jednom místě: které existují, v jakém pořadí jdou
 * a co s kterým jde udělat. Služba, akce API i převody z jiných systémů berou seznamy
 * odsud, aby se nerozešly (dřív měl každý vlastní kopii a pořadí 504 platilo jen v průvodci).
 */
final class ClosingSteps
{
    // `deferred_tax` následuje AŽ po `income_tax`: odložená daň stojí na rozdílech, které
    // jsou známé teprve po zaúčtování odpisů a po vyčíslení splatné daně.
    // `partner_share` (v.o.s. a k.s.) jde až za všemi kroky, které mění výsledek hospodaření.
    public const ALL = ['precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax', 'stock', 'partner_share', 'close_books', 'open_next'];

    /** Kroky, které spouští akce `run` (uzavření knih a otevření roku mají vlastní akce). */
    public const RUNNABLE = ['precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax', 'stock', 'partner_share'];

    public const REVERTIBLE = self::ALL;

    /** Kroky, které jde ručně potvrdit jako provedené nebo přeskočit. */
    public const CONFIRMABLE = ['depreciation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax'];

    /** Kroky s asistovanými zápisy (dohady, časové rozlišení, opravné položky). */
    public const ASSIST = ['estimates', 'deferrals', 'provisions'];

    /**
     * Pořadí kroků průvodce. U neziskové organizace (504) jde krok Zásoby před daň: zápis
     * zásob mění náklady 5xx, ze kterých vychází daňové posouzení a z něj DPPO, takže daň
     * spočítaná před zásobami by se po kroku Zásoby musela opravovat (#401). U ostatních
     * firem zůstává zavedené pořadí; výpočet DPPO tam nezaúčtované zásoby promítne
     * projekcí uzávěrky. Frontend přebírá pořadí ze stavu (`step_order`).
     *
     * Odložená daň (ČÚS 003) je u ostatních firem VOLITELNÝ krok hned po splatné dani:
     * § 59 vyhlášky 500/2002 Sb. ji ukládá jen účetním jednotkám s povinným auditem
     * (a konsolidačním celkům), ostatní o ní účtují dobrovolně. Proto ji uzavření knih
     * nevyžaduje ({@see ClosingService::preCloseStepKeys()} ji nezná).
     *
     * Převod podílu na výsledku hospodaření společníkům (`partner_share`) mají jen veřejná
     * obchodní a komanditní společnost ({@see PartnerProfitShare}). Jde těsně před uzavření
     * knih: převádí konečný výsledek po dani z příjmů (k.s. ji platí ze své části), odložené
     * dani i zásobách. Ostatním firmám se krok v průvodci nenabízí.
     *
     * @return list<string>
     */
    public static function order(?string $framework, bool $partnership = false): array
    {
        $order = $framework === AccountingFrameworkService::CZ_504
            ? ['precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'stock', 'income_tax', 'deferred_tax', 'close_books', 'open_next']
            : ['precheck', 'depreciation', 'fx_revaluation', 'estimates', 'deferrals', 'provisions', 'income_tax', 'deferred_tax', 'stock', 'close_books', 'open_next'];
        if ($partnership) {
            array_splice($order, (int) array_search('close_books', $order, true), 0, ['partner_share']);
        }
        return $order;
    }
}
