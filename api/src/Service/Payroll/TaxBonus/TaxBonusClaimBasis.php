<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\TaxBonus;

/**
 * Syrové měsíční úhrny za firmu, ze kterých se sestavuje žádost podle
 * § 35d odst. 5 nebo odst. 9 ZDP.
 *
 * Všechny částky jsou v haléřích a pocházejí VÝHRADNĚ ze zmrazených zákonných
 * výsledků aktuálně schválených revizí (`payroll_statutory_results`), tedy
 * z týchž čísel, ze kterých {@see \MyInvoice\Service\Payroll\Payment\PayrollIncomeTaxLiabilityMaterializer}
 * staví odvod záloh. Žádný druhý výpočet tu nevzniká.
 *
 * Proč víc čísel a ne jedno: materializer i kontrolní součty sčítají měsíční
 * bonus (§ 35d odst. 5), doplatek na bonusu (§ 35d odst. 9) a přeplatek na dani
 * z ročního zúčtování (§ 38ch odst. 5) do JEDNOHO offsetu, protože pro odvod
 * záloh je rozdíl nepodstatný — všechno ho snižuje. Pro žádosti je ale rozdíl
 * zásadní: bonusy mají každý vlastní tiskopis (DPZMB1 vs. DPZDB1) a období,
 * přeplatek na dani se jimi nežádá vůbec. Rozdělení je jediné, co tahle vrstva
 * přidává.
 */
final readonly class TaxBonusClaimBasis
{
    /**
     * @param string $periodStart První den mzdového období (`payroll_runs.period_start`).
     * @param ?string $paymentDate Den výplaty mzdy za období — datum výplaty bonusu
     *        (`d_bonus` v tiskopisu). Null, když ho žádný běh období nenese.
     * @param int $advanceTaxMinor Úhrn záloh na daň po slevách PŘED snížením o bonusy
     *        (`income_tax` root `advance_tax_minor_units`), od roku 2027 včetně záloh
     *        ze samostatného základu podle § 6 odst. 4.
     * @param int $monthlyBonusMinor Úhrn vyplacených měsíčních daňových bonusů
     *        (`income_tax` root `tax_bonus_minor_units`) — § 35d odst. 5.
     * @param int $annualBonusMinor Část vyplacených doplatků ze zúčtování, která je
     *        doplatkem na daňovém bonusu (§ 35d odst. 9).
     * @param list<int> $revisionIds Revize, ze kterých úhrny pocházejí.
     * @param int $annualTaxOverpaymentMinor Část vyplacených doplatků ze zúčtování,
     *        která je přeplatkem na dani (§ 38ch odst. 5). O bonus se nežádá.
     * @param int $separateAdvanceMinor Kolik z `$advanceTaxMinor` jsou zálohy ze
     *        samostatného základu.
     */
    public function __construct(
        public string $periodStart,
        public ?string $paymentDate,
        public int $advanceTaxMinor,
        public int $monthlyBonusMinor,
        public int $annualBonusMinor,
        public array $revisionIds,
        public int $annualTaxOverpaymentMinor = 0,
        public int $separateAdvanceMinor = 0,
    ) {
        if ($advanceTaxMinor < 0 || $monthlyBonusMinor < 0 || $annualBonusMinor < 0
            || $annualTaxOverpaymentMinor < 0 || $separateAdvanceMinor < 0
        ) {
            throw new \DomainException(
                'Měsíční úhrny pro žádost o daňový bonus nesmí být záporné.',
            );
        }
    }

    /** Úhrn doplatků ze zúčtování (§ 35d odst. 8), jak se vyplatil v čisté mzdě. */
    public function annualSettlementMinor(): int
    {
        return $this->annualBonusMinor + $this->annualTaxOverpaymentMinor;
    }

    /**
     * Nevyužitý převis bonusů a přeplatků nad zálohami — částka, kterou plátce
     * vyplatil z vlastních prostředků.
     *
     * Záměrně TOTOŽNÝ vzorec jako `advance_tax_offset_unapplied_minor`
     * v {@see \MyInvoice\Service\Payroll\Payment\PayrollIncomeTaxLiabilityMaterializer}.
     * Součet vlastních prostředků obou žádostí a nezapočteného přeplatku na dani
     * se mu musí rovnat na haléř — jinak by firma žádala o víc (nebo o míň), než
     * kolik jí systém vykázal jako pohledávku za správcem daně.
     */
    public function unappliedOffsetMinor(): int
    {
        return max(
            0,
            $this->monthlyBonusMinor + $this->annualSettlementMinor() - $this->advanceTaxMinor,
        );
    }
}
