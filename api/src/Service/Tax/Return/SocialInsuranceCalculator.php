<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Sociální (důchodové) pojištění OSVČ + dobrovolné nemocenské — Epic DP (issue #18).
 *
 * ČISTÁ třída. Vyměřovací základ = max(social_assessment_pct × daňový základ §7,
 * roční minimum hlavní/vedlejší). Vedlejší činnost pod rozhodnou částkou →
 * pojistné 0 (bez povinné účasti na důchodovém pojištění). Pojistné = VZ × 29,2 %.
 * Nová měsíční záloha (oddíl F přehledu, ř. 35–36) = ⌈⌈daňový základ × 55 % / měsíce
 * výkonu⌉ × sazba⌉ v mezích minima a maxima ROKU, NA KTERÝ SE ZÁLOHA PLATÍ. Nemocenské (dobrovolné):
 * měsíční pojistné = max(min. VZ, zvolený VZ) × 2,7 % — informativní, do doplatku
 * přehledu nevstupuje.
 */
final class SocialInsuranceCalculator
{
    /**
     * @param array<string,mixed> $c                 konstanty roku přehledu
     * @param array<string,mixed>|null $advanceConstants konstanty roku, na který se platí nová
     *                                                    záloha (rok přehledu + 1); null = $c
     * @return array{
     *   assessment_base:float, min_base:float, insurance:float,
     *   advances_paid:float, balance_due:float, monthly_advance:float,
     *   monthly_advance_base:float, monthly_advance_minimum:float, monthly_sickness_premium:float,
     *   participates:bool, is_secondary:bool,
     *   sickness:array{insured:bool,monthly_base:float,monthly_premium:float,annual:float},
     *   note:string
     * }
     */
    public function compute(
        float $taxBase7,
        bool $isSecondary,
        float $advancesPaid,
        bool $sicknessInsured,
        ?int $sicknessMonthlyBase,
        array $c,
        array $months = [],
        ?array $advanceConstants = null,
    ): array {
        $rate = (float) ($c['social_rate'] ?? 0.292);
        $assessmentPct = (float) ($c['social_assessment_pct'] ?? 0.55);
        $minMain = (float) ($c['social_min_base_main'] ?? 0);
        $minSecondary = (float) ($c['social_min_base_secondary'] ?? 0);
        $maxBase = (float) ($c['social_max_base'] ?? PHP_INT_MAX);
        $threshold = (float) ($c['social_secondary_participation_threshold'] ?? 0);

        $activeMonths = 12;
        $mainMonths = $isSecondary ? 0 : 12;
        $secondaryMonths = $isSecondary ? 12 : 0;
        if ($months !== []) {
            $mainMonths = count(array_filter($months, static fn (array $m): bool => ($m['activity_status'] ?? '') === 'main'));
            $secondaryMonths = count(array_filter($months, static fn (array $m): bool => ($m['activity_status'] ?? '') === 'secondary'));
            $activeMonths = $mainMonths + $secondaryMonths;
            $isSecondary = $mainMonths === 0 && $secondaryMonths > 0;
        }
        $minBase = round($minMain / 12 * $mainMonths + $minSecondary / 12 * $secondaryMonths, 2);
        $participates = true;
        $note = '';

        // Rozhodná částka při výkonu jen část roku: snižuje se o ⌈rozhodná částka / 12⌉ za každý
        // měsíc bez výkonu (tabulka ČSSZ „OSVC26 Rozhodné částky": 117 521 − 9 794 za měsíc,
        // pro 6 měsíců 58 757 Kč; stejně OSVC25: 111 736 − 9 312). Prostá dvanáctina
        // (117 521 / 12 × 6 = 58 760,50) dávala o pár korun vyšší hranici.
        $effectiveThreshold = $secondaryMonths > 0 && $mainMonths === 0
            ? max(0.0, $threshold - (12 - $secondaryMonths) * $this->ceilKc($threshold / 12))
            : $threshold;
        if ($activeMonths === 0) {
            $participates = false;
            $assessmentBase = 0.0;
            $insurance = 0.0;
            $note = 'Samostatná výdělečná činnost nebyla v žádném měsíci aktivní.';
        } elseif ($isSecondary && $taxBase7 < $effectiveThreshold) {
            // Vedlejší SVČ pod rozhodnou částkou → bez povinné účasti (pojistné 0).
            $participates = false;
            $assessmentBase = 0.0;
            $insurance = 0.0;
            $note = 'Vedlejší činnost: daňový základ §7 (' . number_format($taxBase7, 0, ',', ' ')
                . ' Kč) nedosáhl rozhodné částky ' . number_format($effectiveThreshold, 0, ',', ' ')
                . ' Kč — povinné důchodové pojištění se neplatí.';
        } else {
            // Zaokrouhlení na celé Kč nahoru (§ 5c z. 589/1992 Sb.) — STEJNÁ derivace jako
            // CsszPrehledXmlBuilder (jeden zdroj pravdy, aby PDF přehled = podávané ČSSZ XML):
            // VZ z celokorunového daňového základu §7, vyměřovací i minimální VZ ceil, pojistné ceil.
            $pri = round($taxBase7);
            $vvz = $this->ceilKc($pri * $assessmentPct); // vypočtený VZ
            $mvz = $this->ceilKc($minBase);              // minimální VZ
            $assessmentBase = min(max($vvz, $mvz), $maxBase); // určený VZ se zákonným stropem
            $insurance = $this->ceilKc($assessmentBase * $rate);
        }

        $balanceDue = round($insurance - max(0.0, $advancesPaid), 2);

        // Nová měsíční záloha, oddíl F přehledu (Zadání pro programátory OSVC26, ř. 35–36):
        // ř. 35 měsíční VZ = ⌈ř. 20 × 55 % / ř. 21⌉ (daňový základ / měsíce výkonu), nejméně
        // minimální a nejvýše maximální měsíční VZ ROKU, NA KTERÝ SE ZÁLOHA PLATÍ (přehled 2026:
        // 18 083 Kč hlavní / 5 683 Kč vedlejší / max. 206 652 Kč = konstanty 2027);
        // ř. 36 záloha = ⌈ř. 35 × 29,2 %⌉ (min. 5 281 Kč / 1 660 Kč, max. 60 343 Kč).
        // Dřív se brala pojistné/12 s minimem roku přehledu (5 005 Kč), takže nová záloha
        // vycházela pod zákonným minimem a při výkonu jen část roku byla poloviční.
        $adv = $advanceConstants ?? $c;
        $advRate = (float) ($adv['social_rate'] ?? $rate);
        $advMinYear = (float) ($adv[$isSecondary ? 'social_min_base_secondary' : 'social_min_base_main'] ?? 0);
        $advMinMonthlyBase = $this->ceilKc($advMinYear / 12);
        $advMaxMonthlyBase = isset($adv['social_max_base']) ? $this->ceilKc((float) $adv['social_max_base'] / 12) : PHP_INT_MAX;
        $monthlyAdvanceBase = 0.0;
        $minMonthlyAdvance = 0.0;
        $monthlyAdvance = 0.0;
        if ($participates && $activeMonths > 0) {
            $monthlyAdvanceBase = (float) min(
                max($this->ceilKc(round($taxBase7) * $assessmentPct / $activeMonths), $advMinMonthlyBase),
                $advMaxMonthlyBase,
            );
            $minMonthlyAdvance = $this->ceilKc($advMinMonthlyBase * $advRate);
            $monthlyAdvance = $this->ceilKc($monthlyAdvanceBase * $advRate);
        }

        // ř. 37 oddílu F: měsíční pojistné na nemocenské pojištění na příští rok (Zadání pro
        // programátory OSVC26): ⌈⌈ř. 28 / ř. 22⌉ × 2,7 %⌉, nejméně ze zákonného minima měsíčního
        // VZ roku zálohy (2027: 10 000 Kč → 270 Kč), nejvýše z dvanáctiny stropu VZ roku přehledu
        // (2026: 2 350 416 / 12 → 5 289 Kč). Výkon SVČ méně než ve 4 měsících nebo nulový ř. 22 → 0.
        // ř. 31 = ř. 28, protože VZ ze zaměstnání (ř. 29) přehled neuvádí. Bez účasti na důchodovém
        // pojištění (vedlejší SVČ pod rozhodnou částkou) se OSVČ nemocensky pojistit nemůže → 0.
        $monthlySicknessPremium = 0.0;
        if ($participates && $activeMonths >= 4 && $assessmentBase > 0.0) {
            $sRate = (float) ($adv['sickness_rate'] ?? $c['sickness_rate'] ?? 0.027);
            $sMin = $this->ceilKc((float) ($adv['sickness_min_monthly_base'] ?? 0) * $sRate);
            $sMax = $maxBase < PHP_INT_MAX ? $this->ceilKc($this->ceilKc($maxBase / 12) * $sRate) : PHP_INT_MAX;
            $monthlySicknessPremium = (float) min(
                max($this->ceilKc($this->ceilKc($assessmentBase / $activeMonths) * $sRate), $sMin),
                $sMax,
            );
        }

        // Nemocenské (dobrovolné) — informativní měsíční pojistné.
        $sicknessRate = (float) ($c['sickness_rate'] ?? 0.027);
        $sicknessMin = (float) ($c['sickness_min_monthly_base'] ?? 0);
        $sMonthlyBase = $sicknessInsured ? max($sicknessMin, (float) ($sicknessMonthlyBase ?? 0)) : 0.0;
        $sMonthlyPremium = $sicknessInsured ? $this->ceilKc($sMonthlyBase * $sicknessRate) : 0.0;

        return [
            'assessment_base' => $assessmentBase,
            'min_base' => $minBase,
            'max_base' => $maxBase,
            'insurance' => $insurance,
            'advances_paid' => round(max(0.0, $advancesPaid), 2),
            'balance_due' => $balanceDue,
            'monthly_advance' => $monthlyAdvance,
            'monthly_advance_base' => $monthlyAdvanceBase,
            'monthly_advance_minimum' => $minMonthlyAdvance,
            'monthly_sickness_premium' => $monthlySicknessPremium,
            'participates' => $participates,
            'is_secondary' => $isSecondary,
            'sickness' => [
                'insured' => $sicknessInsured,
                'monthly_base' => $sMonthlyBase,
                'monthly_premium' => $sMonthlyPremium,
                'annual' => round($sMonthlyPremium * $activeMonths, 2),
            ],
            'active_months' => $activeMonths,
            'main_months' => $mainMonths,
            'secondary_months' => $secondaryMonths,
            'note' => $note,
        ];
    }

    private function ceilKc(float $v): float
    {
        return TaxFormAmount::ceilKc($v);
    }
}
