<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\TaxStatement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollTaxStatementRepository;
use MyInvoice\Service\Payroll\Deadline\PayrollTaxStatementDeadlinePolicy;
use MyInvoice\Service\Payroll\Document\AnnualSettlementResultReader;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverCoverage;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog;
use MyInvoice\Service\Report\EpoSupplierBlockBuilder;
use MyInvoice\Service\Tax\Return\TaxRepresentationService;

/**
 * Sestaví roční vyúčtování daně ze závislé činnosti (DPZVD6) a daně vybírané
 * srážkou (DPSVD2) za jedno zdaňovací období.
 *
 * Obě písemnosti čerpají z jednoho podkladu, ale podávají se odděleně a v jiné
 * lhůtě: DPZVD6 do dvou měsíců po konci roku (elektronicky do 20. března,
 * § 38j odst. 5 ZDP), DPSVD2 do tří měsíců (§ 137 odst. 2 daňového řádu).
 * Lhůty nelze prodloužit.
 */
final class TaxStatementService
{
    public const FORM_DEPENDENT_ACTIVITY = 'dpzvd6';
    public const FORM_WITHHOLDING_TAX = 'dpsvd2';

    public const FORMS = [self::FORM_DEPENDENT_ACTIVITY, self::FORM_WITHHOLDING_TAX];

    private const MONTH = [
        1 => 'leden', 'únor', 'březen', 'duben', 'květen', 'červen',
        'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec',
    ];

    private const IN_MONTH = [
        1 => 'v lednu', 'v únoru', 'v březnu', 'v dubnu', 'v květnu', 'v červnu',
        'v červenci', 'v srpnu', 'v září', 'v říjnu', 'v listopadu', 'v prosinci',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollTaxStatementRepository $repository,
        private readonly TaxStatementCalculator $calculator,
        private readonly TaxStatementXmlBuilder $xmlBuilder,
        private readonly JmhzExternalCodebookCatalog $codebook,
        private readonly PayrollTakeoverCoverage $takeover,
        private readonly TaxRepresentationService $representation,
        private readonly AnnualSettlementResultReader $settlementResults,
    ) {}

    /**
     * Podklad obou vyúčtování bez generování XML.
     *
     * @param array{variant?:string,prior_withholding?:array{month:int,amount_minor:int}} $meta
     * @return array{dpzvd6:array<string,mixed>|null,dpsvd2:array<string,mixed>}
     */
    public function preview(int $supplierId, int $year, array $meta = []): array
    {
        $basis = $this->basis($supplierId, $year, $meta['prior_withholding'] ?? null);
        // Kdo převzaté úhrny nemá, se ukazuje jen v náhledu — s proklikem na
        // kartu, kde se doplňují. Do tiskopisu jména nepatří.
        $gaps = ['takeover_gaps' => $basis->takeoverGaps];

        return [
            self::FORM_DEPENDENT_ACTIVITY =>
                PayrollTaxStatementDeadlinePolicy::statementRequiredForYear($year)
                    ? $this->calculator->dependentActivity($basis, $meta)->toSummary() + $gaps
                    : null,
            self::FORM_WITHHOLDING_TAX =>
                $this->calculator->withholdingTax($basis, $meta)->toSummary() + $gaps
                    + ['prior_withholding' => $basis->priorWithholding],
        ];
    }

    /**
     * XML jedné písemnosti.
     *
     * @param array{variant?:string,verze_sw?:string,verze_pis?:string,d_zjist?:string,representation_date?:string,prior_withholding?:array{month:int,amount_minor:int}} $meta
     * @return array{xml:string,summary:array<string,mixed>,warnings:list<string>}
     */
    public function build(
        int $supplierId,
        int $year,
        string $formCode,
        array $meta = [],
    ): array {
        if (!in_array($formCode, self::FORMS, true)) {
            throw new \InvalidArgumentException(
                'Neznámý tiskopis vyúčtování: ' . $formCode,
            );
        }
        if ($formCode === self::FORM_DEPENDENT_ACTIVITY
            && !PayrollTaxStatementDeadlinePolicy::statementRequiredForYear($year)
        ) {
            throw new \DomainException("Za zdaňovací období {$year} se vyúčtování záloh již nepodává (zákon č. 360/2025 Sb.). Zálohy se vykazují v JMHZ.");
        }
        $basis = $this->basis($supplierId, $year, $meta['prior_withholding'] ?? null);
        if ($basis->blockers !== []) {
            throw new \DomainException(implode(' ', $basis->blockers));
        }
        $supplier = EpoSupplierBlockBuilder::loadSupplier($this->db->pdo(), $supplierId);
        $meta['representation'] = $this->representation->atSubmissionDate($supplierId, $meta);

        if ($formCode === self::FORM_DEPENDENT_ACTIVITY) {
            $statement = $this->calculator->dependentActivity($basis, $meta);
            $built = $this->xmlBuilder->buildDependentActivity($supplier, $statement, $meta);
        } else {
            $statement = $this->calculator->withholdingTax($basis, $meta);
            $built = $this->xmlBuilder->buildWithholdingTax($supplier, $statement, $meta);
        }

        return [
            'xml' => $built['xml'],
            'summary' => $statement->toSummary()
                + ($formCode === self::FORM_WITHHOLDING_TAX && isset($meta['prior_withholding'])
                    ? ['prior_withholding' => $basis->priorWithholding]
                    : []),
            'warnings' => $built['warnings'],
        ];
    }

    /**
     * Měsíc, do kterého patří srážka ze mzdy vyplacené mimo aplikaci: před
     * prvním během roku chybí předchozí měsíc, takže daň sražená až při výplatě
     * jeho mzdy (§ 38d odst. 1 ZDP) v podkladech není. `null` = předchozí měsíc
     * v aplikaci je a doplňovat není co.
     */
    public function priorWithholdingMonth(int $supplierId, int $year): ?int
    {
        $yearStart = sprintf('%04d-01-01', $year);
        $first = $this->repository->firstApprovedPeriod($supplierId, $yearStart);
        $startsThisYear = $first !== null && $first < sprintf('%04d-01-01', $year + 1);
        if ($this->takeover->takeoverMonths($supplierId, $year) !== []) {
            return 1;
        }
        if (!$startsThisYear) {
            return null;
        }
        $previous = (new \DateTimeImmutable($first))->modify('-1 month')->format('Y-m-d');

        return $this->repository->firstApprovedPeriod($supplierId, $previous) === $previous
            ? null
            : $this->monthOf($first, $year);
    }

    private function hasRunBefore(int $supplierId, int $year): bool
    {
        $first = $this->repository->firstApprovedPeriod($supplierId);

        return $first !== null && $first < sprintf('%04d-01-01', $year);
    }

    /** @param array{month:int,amount_minor:int}|null $priorWithholding */
    private function basis(int $supplierId, int $year, ?array $priorWithholding = null): TaxStatementBasis
    {
        if ($year < 2010 || $year > 2199) {
            throw new \InvalidArgumentException(
                'Vyúčtování lze sestavit za zdaňovací období 2010 až 2199.',
            );
        }
        $withheld = $this->repository->monthlyWithholdingTotals($supplierId, $year);
        $priorMonth = $this->priorWithholdingMonth($supplierId, $year);
        if ($priorWithholding !== null && $priorMonth === null) {
            throw new \DomainException(
                "Srážkovou daň ze mzdy vedené mimo aplikaci nelze za rok {$year} doplnit, "
                . 'protože předchozí měsíc už je v MyÚčtu zpracovaný.',
            );
        }
        if (!PayrollTaxStatementDeadlinePolicy::statementRequiredForYear($year)
            && !array_filter($withheld, static fn (array $row): bool => (int) $row['withholding_tax_minor'] > 0)
            && ($priorWithholding['amount_minor'] ?? 0) === 0
        ) {
            throw new \DomainException("Za zdaňovací období {$year} se vyúčtování záloh již nepodává (zákon č. 360/2025 Sb.). "
                . 'V tomto roce nemáte ve schválených mzdách srážkovou daň z dřívějšího období.'
                . ($priorMonth !== null
                    ? ' Pokud jste v roce ' . $year . ' vyplatili mzdu za rok ' . ($year - 1)
                        . ' zpracovanou v jiném programu a srazili z ní daň, doplňte ji zde a vyúčtování sestavte.'
                    : ''));
        }

        $warnings = [];
        /** @var array<int,array{headcount:int,advance:int,bonus:int,withholding:int,has_run:bool}> $byMonth */
        $byMonth = [];
        for ($month = 1; $month <= 12; $month++) {
            $byMonth[$month] = [
                'headcount' => 0,
                'advance' => 0,
                'bonus' => 0,
                'withholding' => 0,
                'has_run' => false,
            ];
        }

        foreach ($this->repository->monthlyTaxTotals($supplierId, $year) as $row) {
            $month = $this->monthOf((string) $row['period_start'], $year);
            $byMonth[$month]['has_run'] = true;
            $byMonth[$month]['headcount'] += $this->amount($row['headcount'], 'počet osob');
            $byMonth[$month]['advance'] += $this->amount(
                $row['advance_tax_minor'],
                'úhrn záloh na daň',
            );
            $byMonth[$month]['bonus'] += $this->amount(
                $row['monthly_bonus_minor'],
                'úhrn měsíčních bonusů',
            );
        }
        foreach ($withheld as $row) {
            $month = $this->monthOf((string) $row['period_start'], $year);
            $byMonth[$month]['withholding'] += $this->amount(
                $row['withholding_tax_minor'],
                'úhrn srážkové daně',
            );
        }

        $withholdingWarnings = [];
        $priorRemitted = 0;
        if ($priorWithholding !== null) {
            $priorRemitted = $priorWithholding['amount_minor'];
            $byMonth[$priorWithholding['month']]['withholding'] += $priorRemitted;
            if ($priorRemitted > 0) {
                $withholdingWarnings[] = sprintf(
                    'Řádek za měsíc výplaty %s obsahuje ručně doplněnou srážkovou daň ze mzdy vyplacené mimo aplikaci. '
                    . 'Aplikace ji uvádí jako odvedenou v plné výši, ověřte ji proti osobnímu daňovému účtu.',
                    self::MONTH[$priorWithholding['month']],
                );
            }
        } elseif ($priorMonth !== null && !$this->hasRunBefore($supplierId, $year)) {
            $withholdingWarnings[] = sprintf(
                'Vedení mezd v MyÚčtu začíná v roce %d. Srážková daň patří do měsíce výplaty, takže mzda '
                . 'za předchozí měsíc vyplacená %s mimo aplikaci v podkladu chybí. Pokud z ní byla '
                . 'daň sražena, doplňte částku a měsíc v části Srážková daň. Pokud nebyla, doplňte nulu.',
                $year,
                self::IN_MONTH[$priorMonth],
            );
        }

        $overpayments = [];
        $bonusTopUps = [];
        foreach ($this->repository->annualSettlementPayouts($supplierId, $year) as $row) {
            $month = $this->monthOf((string) $row['payout_period_start'], $year);
            $overpayments[$month] = ($overpayments[$month] ?? 0) + $this->amount(
                $row['tax_overpayment_minor'],
                'přeplatek z ročního zúčtování',
            );
            $bonusTopUps[$month] = ($bonusTopUps[$month] ?? 0) + $this->amount(
                $row['bonus_topup_minor'],
                'doplatek na daňovém bonusu',
            );
        }

        $remitted = ['advance_tax' => [], 'withholding_tax' => []];
        foreach ($this->repository->remittedTaxTotals($supplierId, $year) as $row) {
            $kind = (string) $row['liability_kind'];
            if (!isset($remitted[$kind])) {
                continue;
            }
            $month = $this->monthOf((string) $row['period_start'], $year);
            $remitted[$kind][$month] = ($remitted[$kind][$month] ?? 0)
                + (int) $row['settled_minor'];
        }

        [$takenOver, $blockers, $gaps] = $this->takeoverMonths(
            $supplierId,
            $year,
            $byMonth,
            $remitted,
            $warnings,
        );

        if ($priorRemitted > 0) {
            $month = $priorWithholding['month'];
            $remitted['withholding_tax'][$month] = ($remitted['withholding_tax'][$month] ?? 0) + $priorRemitted;
        }

        $linked = $this->settlementResults->linkedTaxByPaymentMonth($supplierId, $year);
        $months = [];
        foreach ($byMonth as $month => $values) {
            $months[] = new TaxStatementMonth(
                $month,
                $values['headcount'],
                $values['advance'],
                $values['bonus'],
                $values['withholding'],
                $overpayments[$month] ?? 0,
                $bonusTopUps[$month] ?? 0,
                max(0, $remitted['advance_tax'][$month] ?? 0),
                max(0, $remitted['withholding_tax'][$month] ?? 0),
                $values['has_run'],
                isset($takenOver[$month]),
                $linked[$month] ?? 0,
            );
        }

        return new TaxStatementBasis(
            $year,
            $months,
            $this->workplaces($supplierId, $year),
            $this->repository->nonResidentEmployeeCount($supplierId, $year),
            $warnings,
            $blockers,
            $this->takeover->takeoverMonths($supplierId, $year),
            $gaps,
            $withholdingWarnings,
            $priorMonth === null ? null : [
                'suggested_month' => $priorMonth,
                'month' => $priorWithholding['month'] ?? null,
                'amount_minor' => $priorWithholding['amount_minor'] ?? null,
            ],
        );
    }

    /**
     * Doplní měsíce před začátkem vedení mezd z převzatých počátečních stavů.
     *
     * Zdroj je TÝŽ, ze kterého počítá roční zúčtování ({@see
     * \MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorRepository::stateForYear()})
     * a potvrzení o zdanitelných příjmech: rozpis měsíců aktuálního počátečního
     * stavu. Vyúčtování tak nemůže vykázat jiný roční úhrn záloh, než s jakým
     * pracovalo roční zúčtování.
     *
     * Převzatý měsíc nemá v MyÚčtu platební ledger — odvod za něj zaplatil
     * předchozí program. „Skutečně odvedeno" se proto odvozuje jako zálohy
     * snížené o vyplacené bonusy (záporný rozdíl vrátil finanční úřad, odvedeno
     * nic nebylo) a srážková daň v plné výši; kalkulačka to v náhledu řekne.
     *
     * Chybí-li za převzatý měsíc počáteční stav osobě, které v něm trval vztah,
     * je to PŘEKÁŽKA: tiskopis by vykázal nižší úhrn záloh, než jaký se srazil,
     * a nikdo by to nepoznal.
     *
     * @param array<int,array{headcount:int,advance:int,bonus:int,withholding:int,has_run:bool}> $byMonth
     * @param array{advance_tax:array<int,int>,withholding_tax:array<int,int>} $remitted
     * @param list<string> $warnings
     * @return array{0:array<int,true>,1:list<string>,2:list<array{employee_id:int,employee_name:string,missing_months:list<int>}>}
     */
    private function takeoverMonths(
        int $supplierId,
        int $year,
        array &$byMonth,
        array &$remitted,
        array &$warnings,
    ): array {
        $takeoverMonths = $this->takeover->takeoverMonths($supplierId, $year);
        if ($takeoverMonths === []) {
            return [[], [], []];
        }

        $takenOver = [];
        $doubled = [];
        $openings = $this->takeover->openingMonths($supplierId, $year);
        foreach ($takeoverMonths as $month) {
            $rows = [];
            foreach ($openings as $employeeMonths) {
                if (isset($employeeMonths[$month])) {
                    $rows[] = $employeeMonths[$month];
                }
            }
            if ($rows === []) {
                continue;
            }
            if ($byMonth[$month]['has_run']) {
                // Běh za měsíc před začátkem vedení mezd vzniknout nemá; když
                // přesto je (hranice se posunula dodatečně), bere se běh a převzatý
                // stav se nepřičítá — jinak by měsíc byl ve vyúčtování dvakrát.
                $doubled[] = $month;
                continue;
            }
            $advance = 0;
            $bonus = 0;
            $withholding = 0;
            $headcount = 0;
            foreach ($rows as $row) {
                $advance += $this->amount($row['advance_tax_minor_units'] ?? 0, 'převzatá záloha na daň');
                $bonus += $this->amount($row['tax_bonus_minor_units'] ?? 0, 'převzatý daňový bonus');
                $withholding += $this->amount($row['withholding_tax_minor_units'] ?? 0, 'převzatá srážková daň');
                if (($row['advance_base_minor_units'] ?? 0) > 0
                    || ($row['withholding_base_minor_units'] ?? 0) > 0
                ) {
                    ++$headcount;
                }
            }
            $byMonth[$month]['headcount'] += $headcount;
            $byMonth[$month]['advance'] += $advance;
            $byMonth[$month]['bonus'] += $bonus;
            if ($withholding > 0) {
                $warnings[] = "U převzatých mezd za {$month}/{$year} ověřte měsíc srážky a odvod daně. Bez data výplaty se použil měsíc mzdy.";
            }
            $byMonth[$month]['withholding'] += $withholding;
            $remitted['advance_tax'][$month] = ($remitted['advance_tax'][$month] ?? 0)
                + max(0, $advance - $bonus);
            $remitted['withholding_tax'][$month] = ($remitted['withholding_tax'][$month] ?? 0)
                + $withholding;
            $takenOver[$month] = true;
        }
        if ($doubled !== []) {
            $warnings[] = sprintf(
                'Měsíce %s mají schválený mzdový běh i převzatý počáteční stav. Ve vyúčtování '
                . 'je jen běh; zkontrolujte začátek vedení mezd v nastavení.',
                implode(', ', $doubled),
            );
        }

        $estimated = PayrollTakeoverCoverage::describeEstimatedStarts(
            $this->takeover->estimatedStartGaps($supplierId, $year),
            $year,
        );
        if ($estimated !== null) {
            $warnings[] = $estimated;
        }

        $blockers = [];
        $gaps = $this->takeover->gaps($supplierId, $year);
        if ($gaps !== []) {
            // Jména do textu nepatří — tiskopis je souhrnný. Koho se mezera týká,
            // nese náhled zvlášť (`takeover_gaps`) s proklikem na kartu osoby.
            $missing = [];
            foreach ($gaps as $gap) {
                foreach ($gap['missing_months'] as $month) {
                    $missing[$month] = $month;
                }
            }
            $blockers[] = sprintf(
                'Za měsíce %s (před začátkem vedení mezd v MyÚčtu) chybí u %d zaměstnanců '
                . 'převzaté úhrny, přestože jim v nich trval pracovní vztah. Bez nich by '
                . 'vyúčtování vykázalo nižší úhrn záloh, než jaký se skutečně srazil. Doplňte '
                . 'počáteční stavy v kartě zaměstnance (Počáteční stavy) nebo v Importech → '
                . 'Převzaté mzdy; měsíc bez příjmu potvrďte jako nulový.',
                PayrollTakeoverCoverage::monthRanges(array_values($missing)),
                count($gaps),
            );
        }

        return [$takenOver, $blockers, $gaps];
    }

    /**
     * Příloha č. 1 k 1. prosinci. Okres tiskopis chce jménem, ale evidence
     * vztahu ho nenese — dopočítá se z připnutého číselníku obcí. Když číselník
     * rozhodný den nepokrývá (starší rok, jiná verze), zůstane prázdný: je to
     * volitelná položka a vymyslet ji nejde.
     *
     * @return list<WorkplaceHeadcount>
     */
    private function workplaces(int $supplierId, int $year): array
    {
        $onDate = sprintf('%04d-12-01', $year);
        $places = [];
        foreach ($this->repository->workplaceHeadcount($supplierId, $onDate) as $row) {
            $code = $row['municipality_code'] !== null
                ? trim((string) $row['municipality_code'])
                : null;
            // Název obce ani okres se u vztahu neukládají — evidence drží jen kód
            // (migrace 1345) a zbytek je vlastnost připnutého číselníku CISOB.
            // Dokud se název četl z neexistujícího sloupce, tiskopis ho neměl
            // z čeho vzít a dotaz padal na chybějícím sloupci.
            $name = null;
            $district = null;
            if ($code !== null && $code !== '') {
                $entry = $this->codebook->findMunicipality($code, $onDate);
                if ($entry !== null) {
                    $label = trim((string) ($entry['label'] ?? ''));
                    $name = $label === '' ? null : $label;
                    $metadata = $entry['metadata'] ?? [];
                    if (is_array($metadata) && isset($metadata['district_name'])) {
                        $district = (string) $metadata['district_name'];
                    }
                }
            }
            $places[] = new WorkplaceHeadcount(
                $code === '' ? null : $code,
                $name,
                $district,
                (int) $row['headcount'],
            );
        }

        return $places;
    }

    private function monthOf(string $date, int $year): int
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || (int) $parsed->format('Y') !== $year) {
            throw new \UnexpectedValueException(
                'Podklad vyúčtování obsahuje období mimo vykazovaný rok: ' . $date,
            );
        }

        return (int) $parsed->format('n');
    }

    private function amount(mixed $value, string $label): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_numeric($value)) {
            throw new \DomainException(
                'Uložený mzdový výsledek nenese ' . $label . ' jako číslo.',
            );
        }
        $amount = (int) $value;
        if ($amount < 0) {
            throw new \DomainException(ucfirst($label) . ' vyšel záporně.');
        }

        return $amount;
    }
}
