<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\TaxStatement;

/**
 * Ze zmrazených ročních úhrnů sestaví obě vyúčtování.
 *
 * ## Proč sloupec 1 a sloupec 2 vycházejí stejně
 *
 * Sl. 1 je „zálohy, které MĚLY být sraženy", sl. 2 „zálohy, které BYLY sraženy".
 * Rozejít se mohou jedině tehdy, když plátce do podání vyúčtování zjistí, že
 * srazil špatně, a opraví to postupem podle § 38i — tedy dodatečnou srážkou
 * nebo vrácením, které se vykazuje v příloze č. 3. Modul takový záznam nevede:
 * chybný měsíc se opravuje přepočtem revize, takže zmrazený výsledek už nese
 * SPRÁVNOU částku a druhá hodnota neexistuje. Dosadit sem rozdíl by znamenalo
 * vymyslet si opravu, kterou nikdo neprovedl.
 *
 * Praktický důsledek: sl. 8 vychází stejně, ať se počítá ze sl. 1 nebo sl. 2,
 * takže volba mezi nimi tady nemůže vyrobit nesprávné číslo.
 */
final class TaxStatementCalculator
{
    /**
     * @param array{variant?:string} $meta
     */
    public function dependentActivity(
        TaxStatementBasis $basis,
        array $meta = [],
    ): DependentActivityStatement {
        $warnings = $basis->warnings;
        $variant = (string) ($meta['variant'] ?? DependentActivityStatement::TYP_RADNE);

        $months = [];
        $headcounts = [];
        $payouts = [];
        $overpaymentTotal = 0;
        $bonusTopUpTotal = 0;
        foreach ($basis->months as $month) {
            $overpayment = $this->toCzk(
                $month->annualOverpaymentMinor,
                'přeplatek z ročního zúčtování',
                $warnings,
            );
            $overpaymentTotal += $overpayment;
            $bonusTopUpTotal += $this->toCzk(
                $month->annualBonusTopUpMinor,
                'doplatek na daňovém bonusu',
                $warnings,
            );
            if ($overpayment > 0) {
                $payouts[] = ['month' => $month->month, 'amount' => $overpayment];
            }
            if (!$month->hasSource()) {
                continue;
            }
            $advance = $this->toCzk(
                $month->advanceTaxMinor,
                'úhrn záloh na daň',
                $warnings,
            );
            $months[$month->month] = new DependentActivityRow(
                $advance,
                $advance,
                0,
                $overpayment,
                $this->toCzk(
                    $month->bonusColumnMinor(),
                    'úhrn vyplacených bonusů',
                    $warnings,
                ),
                0,
                $this->toCzk(
                    $month->remittedAdvanceMinor,
                    'odvedená zálohová daň',
                    $warnings,
                ),
            );
            $headcounts[$month->month] = $month->headcount;
        }

        $this->appendCoverageWarnings($basis, $warnings);
        if ($basis->nonResidentCount > 0) {
            $warnings[] = sprintf(
                'V roce byl(o) evidován(o) %d daňový(ch) nerezident(ů). '
                . 'Příloha č. 2 vyžaduje číslo a typ dokladu totožnosti a typ '
                . 'zahraničního daňového identifikátoru, které aplikace nevede — '
                . 'doplňte ji ručně v EPO.',
                $basis->nonResidentCount,
            );
        }
        foreach ($basis->workplaces as $place) {
            if (!$place->isComplete() && $place->headcount > 0) {
                $warnings[] = sprintf(
                    '%d zaměstnanc(ů) nemá u vztahu vyplněnou obec místa výkonu '
                    . 'práce — do přílohy č. 1 se nedostali.',
                    $place->headcount,
                );
            }
        }

        return new DependentActivityStatement(
            $basis->year,
            $variant,
            $months,
            $headcounts,
            array_values(array_filter(
                $basis->workplaces,
                static fn (WorkplaceHeadcount $place): bool
                    => $place->isComplete() && $place->headcount > 0,
            )),
            $payouts,
            $overpaymentTotal,
            $bonusTopUpTotal,
            $basis->nonResidentCount,
            array_values(array_unique($warnings)),
            $basis->blockers,
            $basis->takenOverMonths(),
        );
    }

    /**
     * @param array{variant?:string} $meta
     */
    public function withholdingTax(
        TaxStatementBasis $basis,
        array $meta = [],
    ): WithholdingTaxStatement {
        $warnings = [...$basis->warnings, ...$basis->withholdingWarnings];
        $variant = (string) ($meta['variant'] ?? DependentActivityStatement::TYP_RADNE);

        $months = [];
        foreach ($basis->months as $month) {
            $row = new WithholdingTaxRow(
                $month->withholdingTaxMinor,
                $month->withholdingTaxMinor,
                0,
                $month->declarationLinkedMinor,
                0,
                0,
                $month->remittedWithholdingMinor,
            );
            // Měsíc bez jediné srážky by do tiskopisu poslal řádek samých nul.
            // Vyúčtování se podává i tehdy, když se za rok nesrazilo nic, ale
            // prázdné měsíce se do části I. nepíšou.
            if (!$row->isEmpty()) {
                $months[$month->month] = $row;
            }
        }

        $this->appendCoverageWarnings($basis, $warnings, $months);

        return new WithholdingTaxStatement(
            $basis->year,
            $variant,
            WithholdingTaxStatement::DRUH_PRIJMU_FO,
            $months,
            array_values(array_unique($warnings)),
            $basis->blockers,
            $basis->takenOverMonths(),
        );
    }

    /** @param list<string> $warnings */
    private function appendCoverageWarnings(TaxStatementBasis $basis, array &$warnings, array $withholding = []): void
    {
        // Nulové vyúčtování je řádné podání, ne chyba. Plátce daně, který se
        // registroval, podává podle § 38j odst. 4 ZDP vyúčtování i za rok, kdy
        // nikomu nic nevyplatil — a stejně tak účetní potřebuje tiskopis dřív,
        // než stihne schválit poslední běh. Dokud tady stál `throw`, obojí
        // znamenalo, že se sestava nedala vygenerovat vůbec a účetní musela
        // z aplikace ven. Chybějící podklad se proto pojmenuje, ale neblokuje.
        if (!$basis->hasApprovedRun() && $withholding === []) {
            $warnings[] = sprintf(
                'Za rok %d není žádný schválený mzdový běh — vyúčtování je '
                . 'sestavené jako nulové. Pokud v roce mzdy byly, schvalte '
                . 'nejdřív mzdové běhy a sestavu vygenerujte znovu.',
                $basis->year,
            );

            return;
        }
        $missing = [];
        foreach ($basis->months as $month) {
            // Měsíc před začátkem vedení mezd se neschvaluje — jeho podklad jsou
            // převzaté počáteční stavy a chybějící převzetí hlásí překážka,
            // ne výzva ke schválení běhu, který za něj založit nejde.
            if (!$month->hasSource() && !isset($withholding[$month->month]) && !in_array($month->month, $basis->monthsBeforeStart, true)) {
                $missing[] = $month->month;
            }
        }
        if ($missing !== []) {
            $warnings[] = sprintf(
                'Měsíce %s nemají schválený mzdový běh a ve vyúčtování zůstaly '
                . 'prázdné. Pokud v nich mzdy byly, nejdřív je schvalte.',
                implode(', ', $missing),
            );
        }
        $takenOver = $basis->takenOverMonths();
        if ($takenOver !== []) {
            // Převzatý měsíc nemá platební ledger MyÚčta — odvod za něj zaplatil
            // předchozí program. Sloupec „odvedeno" je proto odvozený a musí to
            // být vidět, stejně jako to, co převzatá data vůbec nenesou.
            $warnings[] = sprintf(
                'Měsíce %s předcházejí začátku vedení mezd v MyÚčtu; jejich úhrny jsou '
                . 'z počátečních stavů převzatých z předchozího programu (tytéž, ze kterých '
                . 'počítá roční zúčtování i potvrzení o zdanitelných příjmech). Skutečně '
                . 'odvedenou daň za ně aplikace odvodila jako sražené zálohy snížené '
                . 'o vyplacené bonusy — ověřte ji proti osobnímu daňovému účtu. Přeplatky '
                . 'z ročního zúčtování za předchozí rok, které v těchto měsících vyplatil '
                . 'předchozí program, v převzatých datech nejsou; pokud nějaké byly, doplňte je '
                . 'po stažení XML ručně v EPO podle výplatních listin předchozího programu.',
                implode(', ', $takenOver),
            );
        }
    }

    /**
     * Haléře → celé koruny. DPZVD6 má u všech `kc_*` `fractionDigits="0"`,
     * takže jiná možnost není. Zálohová daň i bonus se v české mzdě počítají
     * na celé koruny, takže zbytek by znamenal ztracené zaokrouhlovací pravidlo —
     * proto se na něj upozorní, místo aby se tiše zahodil.
     *
     * @param list<string> $warnings
     */
    private function toCzk(int $minor, string $label, array &$warnings): int
    {
        if ($minor % 100 !== 0) {
            $warnings[] = sprintf(
                '%s není v celých korunách (%d h) — do vyúčtování se zaokrouhlil.',
                ucfirst($label),
                $minor,
            );
        }

        return intdiv($minor + 50, 100);
    }
}
