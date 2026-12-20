<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax;

use MyInvoice\Service\Payroll\AnnualSettlement\AnnualPreschoolCreditStatute;

/**
 * Sleva na studenta a sleva za umístění dítěte v přiznání DPFO a v odhadech daně OSVČ
 * (zákon č. 180/2026 Sb., od zdaňovacího období 2027). Jediné místo výpočtu pro
 * {@see Return\DpfoReturnCalculator} (přiznání i odhad daně v daňové evidenci)
 * a {@see DpfoCalculator} (daňový optimalizátor). Zákonná pravidla sdílí s ročním
 * zúčtováním mezd: částku slevy na studenta z mzdového rulesetu
 * ({@see TaxConstants::studentCreditAnnual()}), účinnost a zaokrouhlení slevy za umístění
 * dítěte z {@see AnnualPreschoolCreditStatute}.
 *
 * Obě slevy patří mezi slevy podle § 35ba (odst. 1 písm. f) a g)): snižují daň nejvýš do
 * její výše a uplatní se před daňovým zvýhodněním na děti (§ 35c odst. 2).
 */
final class StudentPreschoolTaxCredits
{
    /**
     * Sleva na studenta (§ 35bc ZDP): dvanáctina roční částky za každý měsíc, na jehož
     * počátku poplatník splňoval podmínky (§ 35ba odst. 3) — soustavná příprava na budoucí
     * povolání do 26 let, prezenční doktorské studium do 28 let. Měsíce posoudí účetní.
     * Daňový nerezident ji neuplatní (§ 35ba odst. 2 písm. f) nejmenuje).
     */
    public static function student(int $year, int $months, bool $taxResident = true): float
    {
        $annual = TaxConstants::studentCreditAnnual($year);
        $months = max(0, min(12, $months));
        if ($annual === null || $months === 0 || !$taxResident) {
            return 0.0;
        }

        return (float) intdiv($annual * $months, 12);
    }

    /**
     * Sleva za umístění dítěte (§ 35bd ZDP): výdaje prokazatelně vynaložené za umístění
     * vyživovaného dítěte v předškolním zařízení, za každé dítě nejvýše minimální mzda
     * účinná k 1. dni zdaňovacího období (§ 35bd odst. 1, § 21g odst. 1; konstanta
     * `minimum_wage`). Na celé koruny dolů, stejně jako v ročním zúčtování.
     *
     * Strop počítá s tím, že dítě žije v jediné společně hospodařící domácnosti a slevu
     * za něj neuplatňuje jiný poplatník (§ 35bd odst. 2 a 3) — podíl stropu při sdílené
     * péči profil neeviduje, výpočet na to upozorní voláním {@see hasPreschoolClaims()}.
     *
     * @param list<array<string,mixed>> $children děti z daňového profilu (`preschool_expenses`)
     * @param array<string,mixed>       $c        roční konstanty (`minimum_wage`)
     */
    public static function preschool(int $year, array $children, array $c): float
    {
        if (!AnnualPreschoolCreditStatute::isEffective($year)) {
            return 0.0;
        }
        $capMinor = (int) round((float) ($c['minimum_wage'] ?? 0) * 100);
        if ($capMinor <= 0) {
            return 0.0;
        }
        $total = 0;
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $expensesMinor = (int) round(max(0.0, (float) ($child['preschool_expenses'] ?? 0)) * 100);
            $total += AnnualPreschoolCreditStatute::floorToCrowns(min($expensesMinor, $capMinor));
        }

        return $total / 100;
    }

    /** @param list<array<string,mixed>> $children */
    public static function hasPreschoolClaims(array $children): bool
    {
        foreach ($children as $child) {
            if (is_array($child) && (float) ($child['preschool_expenses'] ?? 0) > 0.0) {
                return true;
            }
        }
        return false;
    }
}
