<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

/**
 * Kdy přiznání DPFO (DPFDP7) vykazuje daňovou evidenci podle § 7b ZDP: Příloha č. 1
 * `uc_soust = 1` a tabulka majetku a dluhů (VetaU). Poplatník s výdaji procentem z příjmů
 * daňovou evidenci pro účely přiznání nevede ani tehdy, když v MyÚčtu eviduje peněžní deník.
 * XSD DPFDP7 u `vyd7proc`: „vede-li poplatník účetnictví nebo daňovou evidenci, nelze zároveň
 * uplatnit výdaje procentem z příjmů"; u `uc_soust`: „pokud je vyplněna tabulka pro daňovou
 * evidenci, musí položka uc_soust nabývat hodnoty 1". Zkušební EPO 20. 12. 2026 odmítlo
 * paušalistu s VetaU kritickou chybou „Je vyplněna tabulka pro daňovou evidenci a v Příloze
 * č. 1 není označeno, že poplatník vede daňovou evidenci."
 *
 * Sdílí ho XML builder, data provider (blokace finalizace), předfinalizační kontrola
 * i předpodací validátor, aby roční uzávěrka nebyla vyžadována tam, kde se do podání nedostane.
 */
final class DpfoTaxEvidenceRule
{
    public static function declaresTaxEvidence(string $accountingMode, string $expenseMode): bool
    {
        return $accountingMode === 'tax_evidence' && $expenseMode !== 'pausal';
    }
}
