<?php

declare(strict_types=1);

namespace MyInvoice\Service\Invoice;

/**
 * Kdy smí odpočty záloh § 37a na konečné faktuře převýšit její plnění (vyúčtování
 * s přeplatkem, typicky roční vyúčtování energií odečítající všechny měsíční zálohy).
 *
 * Zaúčtování zúčtuje každou čerpanou zálohu jejím základem (324 MD / 311 D). Převýší-li
 * odpočty plnění, zůstane na pohledávce 311 faktury přeplatek (dal) k vrácení odběrateli.
 * Jednoznačné je to jen tehdy, když faktura každou čerpanou zálohu dočerpá celou: zbytek
 * zálohy po čerpání všech faktur je nulový a záloha je tím vyúčtovaná. Čerpá-li faktura
 * některou zálohu jen zčásti, část zálohy by zůstala na účtu zálohy a zároveň by se
 * odběrateli vracel přeplatek; takové vyúčtování se odmítá (čerpání i zaúčtování).
 *
 * Volá ho čerpání záloh ({@see AdvancePartialDrawdown}) i zaúčtování
 * ({@see \MyInvoice\Service\Accounting\PostingService}), každé se svou tolerancí haléřů.
 */
final class AdvanceOverpaymentPolicy
{
    /**
     * Převyšují odpočty záloh (s DPH, kladně) plnění faktury (s DPH)?
     */
    public static function exceedsSupply(float $supplyGross, float $deductionGross, float $tolerance): bool
    {
        return round($deductionGross, 2) > round($supplyGross, 2) + $tolerance;
    }

    /**
     * Smí faktura s takovými odpočty skončit přeplatkem?
     *
     * @param float $supplyGross    plnění faktury s DPH (řádky mimo odpočty záloh)
     * @param float $deductionGross Σ odpočtů všech záloh na faktuře s DPH (kladně)
     * @param iterable<float> $remainingAfter zbytek každé čerpané zálohy po čerpání všech
     *                              nestornovaných faktur včetně této (s DPH)
     */
    public static function allows(float $supplyGross, float $deductionGross, iterable $remainingAfter, float $tolerance): bool
    {
        if (!self::exceedsSupply($supplyGross, $deductionGross, $tolerance)) {
            return true;
        }
        foreach ($remainingAfter as $remaining) {
            if (round((float) $remaining, 2) > $tolerance) {
                return false;
            }
        }
        return true;
    }

    /** Text odmítnutí pro čerpání záloh (částky s DPH v měně dokladu). */
    public static function rejectionMessage(float $deductionGross, float $supplyGross): string
    {
        return sprintf(
            'Odpočty záloh (%.2f s DPH) by převýšily plnění faktury (%.2f s DPH). Vyúčtování může skončit přeplatkem, '
                . 'jen když faktura čerpá každou zálohu celou (celý její zbytek). Odečtěte zálohy celé, nebo nejvýš plnění faktury.',
            round($deductionGross, 2),
            round($supplyGross, 2),
        );
    }
}
