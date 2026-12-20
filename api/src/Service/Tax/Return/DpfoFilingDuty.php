<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Povinnost podat přiznání k dani z příjmů FO podle § 38g odst. 1 ZDP: roční příjmy,
 * které jsou předmětem daně, přesáhly hranici (`filing_duty_income_limit`, 50 000 Kč,
 * od 2027 100 000 Kč), nebo poplatník vykazuje daňovou ztrátu.
 *
 * Výjimku zaměstnance podle § 38g odst. 2 (prohlášení u všech plátců, ostatní příjmy do
 * `filing_duty_other_income_limit`) systém z dat neověří, proto ji nevyhodnocuje: při
 * nejistotě platí povinnost, s níž jsou spojené kratší lhůty. Zvláštnosti paušálního
 * režimu výpočet také neřeší.
 *
 * Sdílí ho výpočet přiznání ({@see DpfoReturnCalculator}, upozornění a klíč `filing_duty`)
 * i přehled ČSSZ ({@see InsuranceSummaryService}, ř. 39 „Povinnost podávat daňové přiznání").
 */
final class DpfoFilingDuty
{
    /** @param array<string,mixed> $c roční konstanty */
    public static function required(float $taxableIncome, float $yearTaxLoss, array $c): bool
    {
        return round($taxableIncome, 2) > (float) ($c['filing_duty_income_limit'] ?? 50000)
            || round($yearTaxLoss, 2) > 0.0;
    }
}
