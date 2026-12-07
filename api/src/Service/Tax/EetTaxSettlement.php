<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

/**
 * Daňové dopady evidence tržeb od zdaňovacího období 2027 (zákon č. 180/2026 Sb.,
 * část druhá, novela ZDP). Jediné místo výpočtu pro DPFO i odhady, sazby jsou
 * v {@see TaxConstants::salesEvidenceCreditTerms()} a {@see TaxConstants::eetOffTerms()}.
 */
final class EetTaxSettlement
{
    /**
     * Sleva na evidenci tržeb podle § 35be odst. 1 ZDP: 5 000 Kč, nebo kladný rozdíl
     * 15 % dílčího základu daně ze samostatné činnosti a základní slevy na poplatníka,
     * je-li nižší, jinak 0 Kč.
     *
     * Uplatní ji jen daňový rezident: § 35ba odst. 2 ji nerezidentovi nepřiznává
     * (výčet b) až e) a g)). Jen v prvním zdaňovacím období, ve kterém poplatník
     * zaevidoval povinně evidovanou tržbu (§ 35be odst. 2); tržby evidované podle
     * zákona č. 112/2016 Sb. se nepočítají (přechodné ustanovení zák. č. 180/2026 Sb.).
     * Tuto podmínku posoudí účetní, výpočet ji dostává jako vstup.
     */
    public static function salesEvidenceCredit(
        int $year,
        float $section7PartialBase,
        float $basicTaxpayerCredit,
        bool $firstRecordingPeriod,
        bool $taxResident,
    ): float {
        $terms = TaxConstants::salesEvidenceCreditTerms($year);
        if ($terms === null || !$firstRecordingPeriod || !$taxResident) {
            return 0.0;
        }
        $difference = $terms['section7_base_rate'] * max(0.0, $section7PartialBase) - $basicTaxpayerCredit;
        if ($difference <= 0.0) {
            return 0.0;
        }

        return min((float) $terms['max_credit'], round($difference, 2));
    }

    /**
     * Přirážka v řádném daňovém přiznání podle § 16ab odst. 4 až 6 ZDP: poplatník,
     * který byl část roku přihlášen k přirážce a jeho daň se nerovná paušální dani,
     * doplatí počet měsíců přihlášení × přirážku. Nejdřív se započte proti daňovému
     * bonusu (odst. 5), jeho nekrytý zbytek je daň (odst. 6).
     *
     * @return array{tax:float,bonus:float,surcharge:float}
     */
    public static function applySurcharge(int $year, float $tax, float $bonus, int $surchargeMonths): array
    {
        if ($surchargeMonths < 0 || $surchargeMonths > 12) {
            throw new \InvalidArgumentException('Počet měsíců přihlášení k přirážce musí být 0 až 12.');
        }
        $terms = TaxConstants::eetOffTerms($year);
        if ($surchargeMonths > 0 && $terms === null) {
            throw new \InvalidArgumentException('Pro rok ' . $year . ' není přirážka podle § 2b ZDP známá.');
        }
        $surcharge = $surchargeMonths === 0 ? 0.0 : (float) ($terms['monthly_surcharge'] * $surchargeMonths);
        $tax = max(0.0, $tax);
        $bonus = max(0.0, $bonus);
        if ($surcharge === 0.0) {
            return ['tax' => $tax, 'bonus' => $bonus, 'surcharge' => 0.0];
        }
        if ($bonus <= 0.0) {
            return ['tax' => $tax + $surcharge, 'bonus' => 0.0, 'surcharge' => $surcharge];
        }
        if ($bonus >= $surcharge) {
            return ['tax' => $tax, 'bonus' => $bonus - $surcharge, 'surcharge' => $surcharge];
        }

        return ['tax' => $tax + $surcharge - $bonus, 'bonus' => 0.0, 'surcharge' => $surcharge];
    }
}
