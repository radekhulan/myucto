<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Service\Payroll\Time\PayrollWorkedTimeEvidence;
use MyInvoice\Service\Payroll\PayrollHourlyEntitlementContextLoader;
use MyInvoice\Service\Payroll\PayrollHourlyEntitlementLedger;
use MyInvoice\Service\Payroll\PayrollHourlyMonthlyParts;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollEmploymentLifecycleSql;
use MyInvoice\Repository\Payroll\PayrollEmployerPolicyDeletionRepository;
use MyInvoice\Repository\Payroll\PayrollEmployerPolicyRepository;
use MyInvoice\Repository\Payroll\PayrollEmployerSettingsRepository;
use MyInvoice\Repository\Payroll\PayrollEnforcementRepository;
use MyInvoice\Repository\Payroll\PayrollPersonStatutoryEvidenceRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Payroll\Garnishment\EnforcementCaseSource;
use MyInvoice\Service\Payroll\Garnishment\EnforcementPersonMonthEvidence;
use MyInvoice\Service\Payroll\Employment\PayrollRelationType;
use MyInvoice\Service\Payroll\PayrollAccountingDefaults;
use MyInvoice\Service\Payroll\PayrollPredecessorObligationScope;
use MyInvoice\Service\Payroll\Ruleset\CanonicalJson;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetYearCoverage;
use MyInvoice\Service\Payroll\HealthInsurance\PayrollExpectedHealthParticipation;
use MyInvoice\Service\Payroll\SocialInsurance\PayrollExpectedParticipation;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationSubmissionService;
use MyInvoice\Service\Payroll\SocialInsurance\SocialPartTimeDiscountAgeCondition;
use MyInvoice\Service\Payroll\RiskySavings\PayrollRiskySavingsPolicy;
use MyInvoice\Service\Payroll\RiskySavings\PayrollRiskySavingsRules;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCodebookUnavailableException;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzCodebookValueException;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzExternalCodebookCatalog;
use MyInvoice\Service\Payroll\Submission\Ozuspoj\OzuspojClaimDeadlinePolicy;
use MyInvoice\Service\Payroll\Time\Juvenile\PayrollJuvenileWorkTimeService;
use MyInvoice\Service\Payroll\Time\Overtime\PayrollOvertimeLimitService;
use MyInvoice\Service\Payroll\Time\PayrollAgreementAnnualHours;
use MyInvoice\Service\Payroll\Time\PayrollAgreementWeeklyAverage;
use MyInvoice\Service\Payroll\Time\PayrollJmhzWorkMonthSummaryBuilder;
use PDO;

final class PayrollRunSnapshotBuilder
{
    private readonly PayrollRunSnapshotBatchLoader $batch;
    private readonly PayrollRiskySavingsPolicy $riskySavingsPolicy;

    /**
     * `$rulesets` je POVINNÝ. Jako volitelný parametr s defaultem ho PHP-DI
     * nevyplňovalo a snapshot běhu si tiše bral výchozí sadu z kódu, takže
     * manifest rulesetů neodpovídal tomu, čím se běh doopravdy počítal.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollRulesetProvider $rulesets,
        private readonly ?EnforcementCaseSource $enforcement = null,
        private readonly ?PayrollPersonStatutoryEvidenceRepository $statutoryEvidence = null,
        private readonly ?PayrollStatutoryPeriodResolver $periods = null,
        private readonly ?PayrollStatutoryAccumulatorRepository $statutoryAccumulators = null,
        private readonly ?PayrollEmployerSettingsRepository $employerSettings = null,
        private readonly ?PayrollEmployerPolicyRepository $employerPolicies = null,
        private readonly ?JmhzExternalCodebookCatalog $jmhzExternalCodebooks = null,
        private readonly ?PayrollOvertimeLimitService $overtimeLimits = null,
    ) {
        // Loader je čistý SQL pomocník nad týmž spojením — vědomě se nedává do
        // konstruktoru, aby nepřibyl další volitelný parametr, který by PHP-DI
        // nevyplnilo a který by se pak tiše nahradil defaultem.
        $this->batch = new PayrollRunSnapshotBatchLoader($db);
        $this->riskySavingsPolicy = new PayrollRiskySavingsPolicy();
    }

    /**
     * @param array<int,list<array{code:string,message:string,remediation:string}>> $hourlyMaterializationBlockers
     *     vztahy, které hodinový materializer v tomtéž příkazu vyřadil kvůli kolizi
     */
    public function build(
        int $supplierId,
        string $periodStart,
        string $paymentDate,
        ?int $officeId = null,
        array $hourlyMaterializationBlockers = [],
    ): PayrollRunInputSnapshot {
        if ($supplierId <= 0) {
            throw new \InvalidArgumentException('Firma mzdového běhu není platná.');
        }
        $period = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        if ($period === false
            || $period->format('Y-m-d') !== $periodStart
            || $period->format('d') !== '01'
        ) {
            throw new \InvalidArgumentException(
                'Mzdové období musí být první den měsíce ve formátu YYYY-MM-DD.',
            );
        }
        if ($officeId !== null && $officeId <= 0) {
            throw new \InvalidArgumentException('Mzdová účtárna není platná.');
        }
        $payment = \DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
        if ($payment === false
            || $payment->format('Y-m-d') !== $paymentDate
            || $payment < $period
        ) {
            throw new \InvalidArgumentException(
                'Datum výplaty mzdového běhu není platné.',
            );
        }
        $periodEnd = $period->modify('last day of this month')->format('Y-m-d');
        $this->assertRulesetCoverage($periodStart);
        $statutoryPeriod = ($this->periods ?? new PayrollStatutoryPeriodResolver())
            ->resolve($periodStart, $paymentDate);
        $manifest = $this->rulesets->canonicalManifest();
        $riskySavingsRules = PayrollRiskySavingsRules::fromProvider(
            $this->rulesets,
            $periodStart,
        );
        $manifestJson = CanonicalJson::encode(['rulesets' => $manifest]);
        $employerPolicy = $this->employerPolicySnapshot(
            $supplierId,
            $periodStart,
        );
        $monthlyHoliday = ($employerPolicy['pay_monthly_holiday_at_average'] ?? false)
            ? new PayrollMonthlyHolidayCompensation($this->db, $this->rulesets, $supplierId, $periodStart, $periodEnd)
            : null;
        $employer = $this->employerSnapshot($supplierId, $periodEnd);

        $employments = $this->employmentRows(
            $supplierId,
            $periodStart,
            $periodEnd,
            $officeId,
        );
        $validations = [];
        if ($employments === []) {
            $validations[] = new PayrollRunValidation(
                'blocker',
                'run_without_employments',
                'run',
                null,
                'Pro období nebyl nalezen žádný zpracovatelný pracovní vztah.',
                '/payroll/people',
            );
        }
        foreach ($this->inputsOnUnstartedEmploymentValidations(
            $supplierId,
            $periodStart,
            $periodEnd,
            $officeId,
            $employments,
        ) as $validation) {
            $validations[] = $validation;
        }

        // Zmrazená množina ID — od tohohle bodu se podklady načítají MNOŽINOVĚ.
        // Dřív tady běžel dotaz na osobu a na vztah, takže běh nad ~300 osobami
        // vygeneroval tisíce round-tripů uvnitř jedné transakce a nedoběhl.
        $employmentIds = [];
        $employeeIds = [];
        foreach ($employments as $row) {
            $employmentIds[] = (int) $row['employment_id'];
            $employeeIds[(int) $row['employee_id']] = true;
        }
        $employeeIds = array_keys($employeeIds);

        // Limity přesčasové práce podle § 93 zákoníku práce. Nálezy se přidávají
        // k VALIDACÍM, ne do `$data` — kanonický snapshot a tím i `input_hash`
        // proto zůstávají beze změny a přepočet starší revize dá bit po bitu
        // tentýž vstup jako předtím.
        foreach ($this->overtimeValidations(
            $supplierId,
            $employments,
            $periodStart,
            $periodEnd,
        ) as $validation) {
            $validations[] = $validation;
        }
        // Roční limit dohod o provedení práce (§ 75 ZP) včetně hodin převzatých
        // z předchozího programu. Varování, ne závora — a jako u přesčasů se
        // do kanonického snapshotu nepíše.
        foreach ((new PayrollAgreementAnnualHours($this->db))->validations(
            $supplierId,
            $employments,
            $periodStart,
        ) as $validation) {
            $validations[] = $validation;
        }
        // Průměrný týdenní rozsah DPČ (§ 76 odst. 2 ZP), stejně mimo snapshot.
        foreach ((new PayrollAgreementWeeklyAverage($this->db))->validations(
            $supplierId,
            $employments,
            $periodStart,
        ) as $validation) {
            $validations[] = $validation;
        }
        // Pracovní doba mladistvých (§ 79a, § 88, § 90, § 245 ZP) nad skutečnými
        // záznamy. Varování bez výjimky, mzdu neovlivňuje, mimo snapshot.
        foreach ((new PayrollJuvenileWorkTimeService($this->db, $this->rulesets))->validations(
            $supplierId,
            $employments,
            $periodStart,
        ) as $validation) {
            $validations[] = $validation;
        }

        $personRegistrationGaps = $this->personRegistrationGaps(
            $supplierId,
            $employmentIds,
        );

        $hourlyTerms = $this->batch->hourlyRemunerationTerms(
            $supplierId, $employmentIds, $periodStart, $periodEnd,
        );

        // Běžný měsíční otisk zůstává beze změny; starší nároky potřebují vlastní podklad.
        $settlementIds = array_values(array_diff((new PayrollHourlyEntitlementLedger($this->db))->employmentIdsWithOutstanding($supplierId, $employmentIds, $periodStart, includeCurrentClaims: true), array_keys($hourlyTerms)));
        $settlementTerms = $this->batch->remunerationTerms($supplierId, $settlementIds, $periodStart, $periodEnd);
        foreach ($settlementIds as $id) $settlementTerms[$id] ??= [];
        $evidenceTerms = $hourlyTerms + $settlementTerms;
        $workedTimeEvidence = (new PayrollWorkedTimeEvidence($this->db))->loadMany($supplierId, array_keys($evidenceTerms), $periodStart);
        $hourlyContexts = $evidenceTerms === [] ? [] : (new PayrollHourlyEntitlementContextLoader($this->db))->forMany(
            $supplierId, $periodStart, $employments, $evidenceTerms, $workedTimeEvidence,
        );
        $monthlyParts = (new PayrollHourlyMonthlyParts($this->db))->forMany($supplierId, $periodStart, $employments, $hourlyTerms, false, \MyInvoice\Service\Payroll\PayrollHourlyWagePreview::minimumFundIds($hourlyContexts));
        foreach ($monthlyParts as $id => $part) $hourlyContexts[$id]['monthly_fund_source'] = $part['source'];
        $timeMonthRows = $this->batch->timeMonths(
            $supplierId,
            $employmentIds,
            $periodStart,
        );
        $draftInputCounts = $this->batch->draftInputCounts(
            $supplierId,
            $employmentIds,
            $periodStart,
        );
        $pendingRecurringCounts = $this->batch->pendingRecurringCounts(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
        );
        $inputRows = $this->batch->inputs($supplierId, $employmentIds, $periodStart);
        // Haléře ve výdělku hlášení JMHZ se dřív ukázaly až po schválení mzdy.
        foreach (PayrollRunWholeCrownInputs::validations($employments, $inputRows, $periodStart) as $validation) {
            $validations[] = $validation;
        }
        foreach (PayrollRunQuickOvertimeHours::validations($employments, $inputRows, $timeMonthRows, $periodStart) as $validation) {
            $validations[] = $validation;
        }
        foreach (PayrollRunAttendanceOvertimeWage::validations($employments, $inputRows, $timeMonthRows, $periodStart) as $validation) {
            $validations[] = $validation;
        }
        foreach (PayrollRunRecurringBaseWage::validations(
            $employments,
            $this->batch->recurringBaseWageTerms($supplierId, $employmentIds, $periodStart, $periodEnd),
            $periodStart,
        ) as $validation) {
            $validations[] = $validation;
        }
        $hourlyFrozen = $this->batch->hourlyFrozenClaims($supplierId, array_keys($evidenceTerms), $periodStart);
        $hourlyPreviews = $evidenceTerms === [] ? [] : (new \MyInvoice\Service\Payroll\PayrollHourlyWagePreview($this->db))->fromSources(
            $supplierId, $periodStart, $employments, $evidenceTerms, $hourlyTerms, $workedTimeEvidence, $hourlyContexts, $monthlyParts);
        $hourlyAverageCheck = (new \MyInvoice\Service\Payroll\PayrollHourlyAverageInputGuard($this->db))->invalidInputs($supplierId, $periodStart, $inputRows, $hourlyContexts);
        $dimensionRows = $this->batch->employmentDimensions(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
        );
        $absenceRows = $this->batch->absences(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
        );
        $undecidedAbsenceCounts = $this->batch->undecidedAbsenceCounts(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
        );
        $discountIntentRecords = $this->batch->discountIntentRecords(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
        );
        $discountIntentRows = array_map(
            PayrollRunSnapshotBatchLoader::snapshotDiscountIntent(...),
            $discountIntentRecords,
        );
        $enforcementEvidence = $this->enforcement === null
            ? []
            : $this->enforcementEvidence(
                $supplierId,
                $employeeIds,
                $period->format('Y-m'),
                $paymentDate,
            );
        $statutoryEvidence = $this->statutoryEvidence?->snapshotMany(
            $supplierId,
            $employeeIds,
            $statutoryPeriod->taxCalculationDate,
        ) ?? [];
        $accumulatorStates = $this->statutoryAccumulatorStates(
            $supplierId,
            $employeeIds,
            (int) $period->format('Y'),
            $periodStart,
        );
        $deductionAgreementRows = $this->batch->deductionAgreements(
            $supplierId,
            $employeeIds,
            $periodEnd,
        );
        $deferredIncomes = $this->deferredIncomes($supplierId, $periodStart);
        foreach (self::inputsAfterEmploymentEndValidations($employments, $deferredIncomes, $periodStart) as $validation) {
            $validations[] = $validation;
        }
        $payoutRuleRows = $this->batch->payoutRules($supplierId, $employeeIds);
        $payoutAccountRows = $this->batch->payoutAccounts(
            $supplierId,
            $employeeIds,
            $paymentDate,
        );

        /** @var array<int,array{employee:array<string,mixed>,employments:list<array<string,mixed>>}> $people */
        $people = [];
        /** @var array<int,array<string,mixed>|null> $officeRegistrations */
        $officeRegistrations = [];
        foreach ($employments as $row) {
            $employmentId = (int) $row['employment_id'];
            $employeeId = (int) $row['employee_id'];
            if (array_key_exists($employmentId, $evidenceTerms)) {
                $preview = $hourlyPreviews[$employmentId] ?? null;
                $settlementOnly = !isset($hourlyTerms[$employmentId]);
                // Vztah jen s vypořádáním dřívějších nároků už hodinově odměňovaný není.
                $hourlyLink = $settlementOnly
                    ? '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId
                    : "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms";
                foreach ($hourlyMaterializationBlockers[$employmentId] ?? [] as $blocker) {
                    $validations[] = new PayrollRunValidation('blocker', $blocker['code'], 'employment', $employmentId,
                        $blocker['message'], $blocker['remediation']);
                }
                if ($preview === null) {
                    $validations[] = new PayrollRunValidation('blocker', 'hourly_calculation_missing', 'employment', $employmentId,
                        $settlementOnly
                            ? 'Vypořádání dříve vzniklých nároků na náhradní volno nelze sestavit. Zkontrolujte evidenci jejich čerpání.'
                            : 'Hodinový výpočet nelze sestavit. Zkontrolujte účinné podmínky a podklady pracovní doby.',
                        $hourlyLink);
                } else {
                    foreach ($preview['blockers'] as $blocker) {
                        $validations[] = new PayrollRunValidation('blocker', (string) $blocker['code'], 'employment', $employmentId,
                            (string) $blocker['message'], self::hourlyBlockerLink((string) $blocker['code'], $periodStart, $employmentId, $hourlyLink, (array) ($blocker['context'] ?? [])));
                    }
                    if ($preview['complete'] && !isset($hourlyMaterializationBlockers[$employmentId])) {
                        $latest = [];
                        foreach ($hourlyFrozen['latest'][$employmentId] ?? [] as $claim) $latest[$claim['purpose']] = $claim;
                        foreach ($preview['claims'] as $claim) {
                            $frozen = $latest[$claim['purpose']] ?? null;
                            if (!is_array($frozen) || $frozen['evidence_hash'] !== $preview['evidence_hash']
                                || ($frozen['full_claim']['payable_minor'] ?? null) !== ($claim['payable_minor'] ?? null)
                                || ($frozen['full_claim']['worked_duration_units'] ?? null) !== ($claim['worked_duration_units'] ?? null)) {
                                $validations[] = new PayrollRunValidation('blocker', 'hourly_claims_not_materialized', 'employment', $employmentId,
                                    'Úplný hodinový výpočet ještě není zmrazený. Zamkněte nebo obnovte podklady mzdového běhu.');
                                break;
                            }
                        }
                    }
                }
            }
            if ($row['term_id'] === null) {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'missing_effective_employment_term',
                    'employment',
                    $employmentId,
                    'Pracovní vztah nemá pro mzdové období účinné smluvní podmínky.',
                    "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms",
                );
            }
            // Mzdová účtárna je u vztahu POVINNÁ. Variabilní symbol
            // zaměstnavatele pro sociální pojistné vychází výhradně
            // z `payroll_offices`, takže odvod za vztah bez účtárny není čím
            // vykázat, a běh zúžený na účtárnu by takový vztah navíc tiše
            // vynechal. Zápisová cesta ji od migrace
            // 1503_payroll_employment_office_backfill doplňuje z výchozí
            // účtárny zaměstnavatele; tohle je pojistka pro data, která
            // vznikla dřív nebo mimo ni — musí se ozvat tady, dokud se dá
            // vztah opravit, ne až kontrolními součty při schvalování.
            if ($row['office_id'] === null) {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'employment_without_office',
                    'employment',
                    $employmentId,
                    'Pracovní vztah nemá mzdovou účtárnu. Bez ní nelze vykázat'
                    . ' odvod sociálního pojistného.',
                    "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms&field=office_id",
                );
            }
            $officeId = $row['office_id'] === null ? null : (int) $row['office_id'];
            if ($officeId !== null && !array_key_exists($officeId, $officeRegistrations)) {
                $officeRegistrations[$officeId] = $this->officeRegistration(
                    $supplierId,
                    $officeId,
                    $periodStart,
                );
            }
            $officeRegistration = $officeId === null ? null : $officeRegistrations[$officeId];
            if ($row['office_id'] !== null && $officeRegistration === null) {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'office_registration_history_missing',
                    'office',
                    (int) $row['office_id'],
                    'Mzdová účtárna nemá pro období doloženou účinnou registraci ČSSZ.',
                    '/payroll/settings?tab=employer#payroll-employer-registration',
                );
            }
            // Registrace ÚČTÁRNY (výše) není registrace OSOBY. Doteď se
            // kontrolovala jen ta první, takže mzda zaměstnankyně, za kterou
            // nikdo nepodal přihlášku, spočítala pojistné, zaúčtovala ho
            // i zaplatila — a aplikace mlčela až do kontroly z ČSSZ.
            foreach ($this->personRegistrationValidations(
                $row,
                $employmentId,
                $employeeId,
                $personRegistrationGaps[$employmentId] ?? null,
                $periodEnd,
            ) as $validation) {
                $validations[] = $validation;
            }
            $timeMonth = isset($timeMonthRows[$employmentId])
                ? $this->timeMonth($timeMonthRows[$employmentId])
                : null;
            /*
             * CHYBĚJÍCÍ pracovní měsíc blokuje stejně jako neschválený.
             *
             * Why: kontrola dřív hlídala jen řádek, který existuje a není
             * schválený. Vztah, u kterého se docházka vůbec nezaložila, prošel
             * tiše — a protože `lock_inputs` zmrazí snímek, dostal se do něj
             * `time_month: null`. Účetní pak měsíc schválila, jenže hlášení
             * JMHZ čte zmrazený snímek a dál tvrdilo „pracovní doba za měsíc
             * není schválená". Slepá ulička: údaj byl doplněný, hláška lhala
             * a cesta ven (znovu otevřít běh a založit novou revizi) nikde
             * nestála.
             *
             * Pracovní souhrn je pro JMHZ povinný — u scénáře 3 (jednatel)
             * atributy 10259/10260/10261. Je to `warning`, ne `blocker`:
             * varování se ukáže PŘED zamknutím, takže účetní ví, co si zmrazí,
             * ale vztah, u kterého se docházka opravdu nevede (dohoda bez
             * evidence), tím běh nezastaví.
             */
            $deferredIncome = $deferredIncomes[$employmentId] ?? null;
            // Odložený příjem se vyplácí po skončení vztahu, kdy žádná pracovní
            // doba neexistuje; formulář JMHZ pro něj průběh zaměstnání nemá.
            if ($deferredIncome !== null) {
                // Bez kontroly pracovní doby, viz výše.
            } elseif ($timeMonth === null) {
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'time_month_missing',
                    'employment',
                    $employmentId,
                    // Jméno vpředu (Q15-11): 187 stejných vět bez osoby nešlo
                    // v kontrolách běhu přiřadit.
                    sprintf(
                        '%s: pracovní vztah nemá za období založenou a schválenou pracovní dobu. '
                        . 'Doplňte a schvalte docházku před výpočtem mezd, aby se uložila do podkladů pro JMHZ. '
                        . 'Po výpočtu můžete před schválením běhu použít Obnovit podklady a přepočítat.',
                        (string) $row['full_name'],
                    ),
                    "/payroll/time?employment={$employmentId}&period=" . substr($periodStart, 0, 7),
                );
            } elseif ($timeMonth['status'] !== 'approved') {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'time_month_not_approved',
                    'employment',
                    $employmentId,
                    sprintf(
                        '%s: pracovní vztah nemá schválenou docházku. Zamknutím vstupů se '
                        . 'stav zmrazí a měsíční hlášení ČSSZ by ji už nevidělo. Schvalte '
                        . 'docházku v Mzdy → Docházka (odkaz otevře tento vztah a měsíc).',
                        (string) $row['full_name'],
                    ),
                    "/payroll/time?employment={$employmentId}&period=" . substr($periodStart, 0, 7),
                );
            }
            $draftCount = $draftInputCounts[$employmentId] ?? 0;
            if ($draftCount > 0) {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'draft_inputs_present',
                    'employment',
                    $employmentId,
                    sprintf(
                        '%s: pracovní vztah obsahuje neschválené mzdové vstupy.',
                        (string) $row['full_name'],
                    ),
                    // Rovnou na koncepty měsíce: nefiltrovaný seznam měl stovky
                    // řádků a koncepty v něm musel uživatel hledat po stránkách.
                    '/payroll/components?tab=inputs&status=draft&period=' . substr($periodStart, 0, 7),
                );
            }
            /*
             * Nerozhodnutá nepřítomnost blokuje bez ohledu na druh mzdy.
             *
             * Snímek nese jen schválené nepřítomnosti. U měsíční mzdy to dřív
             * zachytil jen předpis mzdy (krácení bez rozhodnutí spočítat nejde,
             * PayrollWageProrationService::pendingDecisionReason), u hodinové
             * mzdy nic: neschválená DPN přes celý měsíc z běhu tiše vypadla
             * a mzda vyšla, jako by nebyla. Stejné pravidlo drží i schválení
             * pracovního měsíce (PayrollJmhzWorkMonthSummaryBuilder `absence_not_final`).
             */
            if (($undecidedAbsenceCounts[$employmentId] ?? 0) > 0) {
                $validations[] = new PayrollRunValidation(
                    'blocker',
                    'absence_pending_decision',
                    'employment',
                    $employmentId,
                    sprintf(
                        '%s: v období je nerozhodnutá nepřítomnost (žádost bez schválení nebo rozpracovaná oprava). '
                        . 'Rozhodněte ji, jinak by se mzda po rozhodnutí změnila.',
                        (string) $row['full_name'],
                    ),
                    "/payroll/absences?employment={$employmentId}&period=" . substr($periodStart, 0, 7),
                );
            }
            $inputs = $this->inputs($inputRows[$employmentId] ?? [], $hourlyFrozen['inputs']);
            if ($monthlyHoliday !== null && $deferredIncome === null) {
                try {
                    $inputs = $monthlyHoliday->apply($row, $timeMonth, $inputs, isset($hourlyTerms[$employmentId]));
                } catch (\DomainException $e) {
                    $validations[] = new PayrollRunValidation(
                        'blocker',
                        'monthly_holiday_compensation_incomplete',
                        'employment',
                        $employmentId,
                        $e->getMessage(),
                        '/payroll/time?period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId,
                    );
                }
            }
            foreach ($hourlyFrozen['invalid'][$employmentId] ?? [] as $invalidClaim) {
                $validations[] = new PayrollRunValidation('blocker', 'hourly_claim_provenance_invalid', 'employment', $employmentId,
                    'Hodinový nárok nemá platný zmrazený podklad. Obnovte podklady mzdového běhu.');
            }
            foreach ($inputRows[$employmentId] ?? [] as $inputRow) {
                if (str_contains((string) ($inputRow['benefit_allocation_json'] ?? ''), 'limit_awaits_publication')) {
                    $validations[] = new PayrollRunValidation(
                        'warning',
                        'meal_allowance_exemption_deferred',
                        'employment',
                        $employmentId,
                        sprintf(
                            '%s: příspěvek na stravování je celý zdaněný a pojištěný jako mzda, protože'
                            . ' limit osvobození za směnu (stravné MPSV) pro rok %s ještě nebyl vyhlášen.'
                            . ' Po vyhlášení osvobozenou část dorovnejte opravou vstupu.',
                            (string) $row['full_name'],
                            substr($periodStart, 0, 4),
                        ),
                        "/payroll/components?tab=inputs&period=" . substr($periodStart, 0, 7),
                    );
                }
                if (($inputRow['source_kind'] ?? null) === 'time' && str_starts_with((string) ($inputRow['external_id'] ?? ''), 'hourly-wage:') && !isset($hourlyFrozen['inputs'][(int) $inputRow['id']])) {
                    $validations[] = new PayrollRunValidation('blocker', 'hourly_claim_provenance_invalid', 'employment', $employmentId,
                        'Hodinový mzdový vstup nemá doloženou vazbu na výpočet. Obnovte podklady mzdového běhu.');
                }
            }
            foreach ($hourlyAverageCheck['invalid'][$employmentId] ?? [] as $invalidInputId) {
                // Průměr se opravuje v Absence a dovolená → Průměrný výdělek, ne
                // v podmínkách vztahu; odkaz předvyplní vztah a čtvrtletí měsíce.
                $validations[] = new PayrollRunValidation('blocker', 'hourly_average_minimum_evidence_missing', 'employment', $employmentId,
                    'Náhrada nebo pohotovost nemá doložený průměr alespoň v účinném hodinovém minimu. Opravte průměr a znovu vytvořte podklad.',
                    self::hourlyAverageMinimumLink($periodStart, $employmentId));
            }
            $riskySavingsEvidence = $this->riskySavingsEvidence($row);
            $riskySavingsPath = self::riskySavingsPath($employeeId, $employmentId);
            if ($riskySavingsEvidence !== null) {
                foreach ($this->riskySavingsPolicy->issues(
                    $riskySavingsEvidence,
                    $periodStart,
                ) as $issue) {
                    $validations[] = new PayrollRunValidation(
                        'blocker',
                        $issue,
                        'employment',
                        $employmentId,
                        $this->riskySavingsValidationMessage($issue),
                        $riskySavingsPath,
                    );
                }
                foreach ($this->riskySavingsPolicy->warnings(
                    $riskySavingsEvidence,
                    $periodStart,
                ) as $warning) {
                    $validations[] = new PayrollRunValidation(
                        'warning',
                        $warning,
                        'employment',
                        $employmentId,
                        $this->riskySavingsValidationMessage($warning),
                        $riskySavingsPath,
                    );
                }
            }
            $employmentAbsences = $absenceRows[$employmentId] ?? [];
            $absences = $this->absences($employmentAbsences);
            $cancelledAbsenceVersions = $this->cancelledAbsenceVersions($employmentAbsences);
            // Odložený příjem bez zúčtovaného příjmu (roční zúčtování po
            // skončení, typ 4) vstup mít nemá; výzva k nule by tu jen mátla.
            $deferredWithoutIncome = $deferredIncome !== null && in_array(
                $deferredIncome['deferred_type'],
                \MyInvoice\Repository\Payroll\PayrollDeferredIncomeRepository::TYPES_WITHOUT_INCOME,
                true,
            );
            // Hodinová mzda vznikne jako vstup až zamčením podkladů. Před zahájením
            // běhu proto vztah s úplným náhledem a nenulovým nárokem „bez vstupu"
            // není; nezmrazený nárok po zamčení hlídá `hourly_claims_not_materialized`.
            $hourlyPreview = $hourlyPreviews[$employmentId] ?? null;
            $hourlyWagePending = is_array($hourlyPreview)
                && ($hourlyPreview['complete'] ?? false) === true
                && ($hourlyPreview['settlement_only'] ?? true) === false
                && (int) ($hourlyPreview['payable_total_minor'] ?? 0) > 0;
            $pendingRecurring = $pendingRecurringCounts[$employmentId] ?? 0;
            $hourlyEvidenceMissing = isset($hourlyTerms[$employmentId]) && !($hourlyPreview['complete'] ?? false);
            // Neschválené vstupy už hlásí `draft_inputs_present`; vztah, kterému
            // chybí jen jejich schválení, „bez vstupu" není a druhá hláška by
            // tentýž problém jen opakovala.
            if ($inputs === [] && $draftCount === 0 && !$deferredWithoutIncome && !$hourlyWagePending
                && (!$hourlyEvidenceMissing || $pendingRecurring > 0)
            ) {
                // Vztah bez složky je většinou chyba zadání (zapomenutá mzda).
                // Výjimku (override) tu NEnabízíme: když měsíc bez vstupu
                // nevysvětluje schválená nepřítomnost, zastaví vztah zákonný
                // výpočet (`payroll_component_missing`) podle téhož pravidla
                // {@see PayrollRunStatutoryInputAssembler::monthWithoutInputsExplained()}
                // a schválená výjimka by se po přepočtu vrátila jako blokátor.
                // Dřív ji šlo „schválit u všech", běh přesto neprošel a výjimka
                // jen klamala. Náprava je vstup, ne podpis — proto proklik.
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'employment_without_inputs',
                    'employment',
                    $employmentId,
                    $pendingRecurring > 0
                        // Pravidelná složka (typicky převzatá měsíční mzda) se do
                        // běhu dostane až jako schválený vstup. Výjimka tu nic
                        // nevyřeší — výpočet by vztah stejně zastavil — takže
                        // proklik vede rovnou na hromadné vytvoření vstupů.
                        ? sprintf(
                            '%s: pravidelná mzdová složka za období ještě nemá vytvořený a schválený vstup. '
                            . 'V Rychlém zadání mezd použijte „Vytvořit a schválit vstupy z pravidelných složek" '
                            . 'a pak obnovte podklady běhu.',
                            (string) $row['full_name'],
                        )
                        // Trvající vztah bez příjmu (typicky dohoda, na které
                        // se v měsíci nepracovalo) se hlásí nulovým formulářem
                        // JMHZ; vznikne z výslovně zadané nuly, ne z mlčení.
                        : sprintf(
                            '%s: pracovní vztah nemá v období žádnou schválenou mzdovou složku. '
                            . 'Pokud vztah trvá a příjem v měsíci opravdu nevznikl, zadejte u základní '
                            . 'složky 0 Kč — za vztah se podá nulové hlášení JMHZ.',
                            (string) $row['full_name'],
                        ),
                    $pendingRecurring > 0
                        ? '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7)
                        : '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7)
                            . '&employment=' . $employmentId,
                    false,
                );
            } elseif ($pendingRecurring > 0) {
                // Vztah má jiné vstupy (náhradu, příplatek), ale pravidelná složka
                // — typicky měsíční mzda — za měsíc vstup nemá: předpis skončil
                // v ručním posouzení. Bez téhle kontroly se mzda tiše nevyplatila.
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'recurring_component_without_input',
                    'employment',
                    $employmentId,
                    sprintf(
                        '%s: pravidelná mzdová složka (typicky měsíční mzda) za období nemá vstup, '
                        . 'protože její částku nešlo automaticky určit. V Rychlém zadání mezd zadejte '
                        . 'částku ručně nebo odstraňte příčinu z hlášení předpisu a obnovte podklady běhu.',
                        (string) $row['full_name'],
                    ),
                    '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId,
                    true,
                );
            } elseif ($draftCount === 0 && $deferredIncome === null && !isset($hourlyTerms[$employmentId])) {
                $missingBaseWage = PayrollRunMissingBaseWage::validation($row, $inputs, $timeMonth, $absences, $periodStart);
                if ($missingBaseWage !== null) {
                    $validations[] = $missingBaseWage;
                }
            }
            foreach ($this->discountValidations(
                $row,
                $discountIntentRows[$employmentId] ?? null,
                $employmentId,
                $employeeId,
                $periodStart,
                $discountIntentRecords[$employmentId] ?? null,
            ) as $validation) {
                $validations[] = $validation;
            }

            $people[$employeeId] ??= [
                'employee' => [
                    'id' => $employeeId,
                    'full_name' => (string) $row['full_name'],
                    'profile_status' => (string) $row['profile_status'],
                    'is_active' => (bool) $row['employee_active'],
                ],
                'enforcement_evidence' => $this->enforcement === null
                    ? null
                    : $enforcementEvidence[$employeeId],
                'statutory_evidence' => $this->statutoryEvidence === null
                    ? null
                    : ($statutoryEvidence[$employeeId] ?? null),
                'statutory_accumulators' => $accumulatorStates[$employeeId],
                'deduction_agreements' => $this->deductionAgreements(
                    $deductionAgreementRows[$employeeId] ?? [],
                ),
                'payout_rules' => $this->payoutRules(
                    $payoutRuleRows[$employeeId] ?? [],
                ),
                'payout_accounts' => $this->payoutAccounts(
                    $payoutAccountRows[$employeeId] ?? [],
                ),
                'employments' => [],
            ];
            $termSnapshot = null;
            if ($row['term_id'] !== null) {
                $jmhzValidationCodebook = $this->jmhzCodebookValidationForPeriod(
                    $row,
                    $periodStart,
                    $periodEnd,
                );
                $termSnapshot = [
                    'id' => (int) $row['term_id'],
                    'row_version' => (int) $row['term_row_version'],
                    'effective_from' => (string) $row['effective_from'],
                    'effective_to' => $row['effective_to'],
                    ...(($row['remuneration_type'] ?? 'monthly') === 'hourly' ? [
                        'remuneration_type' => 'hourly',
                        'hourly_rate_minor' => (int) $row['hourly_rate_minor'],
                        'remuneration_basis_kind' => $row['remuneration_basis_kind'],
                        'remuneration_basis' => $row['remuneration_basis'],
                    ] : []),
                    'weekly_hours' => $row['weekly_hours'] === null
                        ? null
                        : (string) $row['weekly_hours'],
                    'workload_basis_points' => (int) $row['workload_basis_points'],
                    'activity_code' => $row['activity_code'],
                    'jmhz_relationship_detail_code' =>
                        $row['jmhz_relationship_detail_code'],
                    'work_place' => $row['work_place'],
                    'jmhz_workplace_municipality_code' =>
                        $row['jmhz_workplace_municipality_code'],
                    'jmhz_workplace_country_code' =>
                        $row['jmhz_workplace_country_code'],
                    // Plná adresa místa výkonu a státní zástupce (JMHZ 2027,
                    // migrace 2213); bez zadaných údajů klíče chybí a snímek
                    // zůstává stejný jako dřív.
                    ...self::jmhz2027TermFacts($row),
                    'jmhz_external_codebook_overlay_key' =>
                        $row['jmhz_external_codebook_overlay_key'],
                    'jmhz_external_codebook_manifest_sha256' =>
                        $row['jmhz_external_codebook_manifest_sha256'],
                    'jmhz_external_codebooks_verified_for_period' => $jmhzValidationCodebook !== null,
                    'jmhz_validation_external_codebook_overlay_key' =>
                        $jmhzValidationCodebook['overlay_key'] ?? null,
                    'jmhz_validation_external_codebook_manifest_sha256' =>
                        $jmhzValidationCodebook['manifest_sha256'] ?? null,
                    'jmhz_apz_contribution_status' =>
                        (string) $row['jmhz_apz_contribution_status'],
                    'jmhz_apz_instrument_code' => $row['jmhz_apz_instrument_code'],
                    'jmhz_functional_benefits_status' =>
                        (string) $row['jmhz_functional_benefits_status'],
                    'jmhz_temporary_assignment_status' =>
                        (string) $row['jmhz_temporary_assignment_status'],
                    // Uživatel dočasného přidělení (JMHZ 10252, 10492–10494).
                    'jmhz_assignment_user_kind' => $row['jmhz_assignment_user_kind'] ?? null,
                    'jmhz_assignment_user_ico' => $row['jmhz_assignment_user_ico'] ?? null,
                    'jmhz_assignment_user_country_code' =>
                        $row['jmhz_assignment_user_country_code'] ?? null,
                    'jmhz_assignment_user_foreign_id' =>
                        $row['jmhz_assignment_user_foreign_id'] ?? null,
                    'jmhz_assignment_user_name' => $row['jmhz_assignment_user_name'] ?? null,
                    'jmhz_orchard_discount_eligible' =>
                        (bool) $row['jmhz_orchard_discount_eligible'],
                    'jmhz_specific_legal_fact_applies' =>
                        (bool) $row['jmhz_specific_legal_fact_applies'],
                    'jmhz_ozp_employment_support_applies' =>
                        (bool) $row['jmhz_ozp_employment_support_applies'],
                    'jmhz_deep_mining_work_applies' =>
                        (bool) $row['jmhz_deep_mining_work_applies'],
                    'social_insurance_participation' =>
                        (string) $row['social_insurance_participation'],
                    'health_insurance_participation' =>
                        (string) $row['health_insurance_participation'],
                    'tax_regime' => (string) $row['tax_regime'],
                    // `other_withholding_eligibility` (migrace 1403) do nových
                    // revizí nepatří: srážku § 6 odst. 4 ZDP určuje výpočet
                    // z druhu vztahu a úhrnu příjmů. Starší revize klíč nesou dál.
                    'tax_declaration_signed' => $this->taxDeclarationSigned(
                        $statutoryEvidence[$employeeId] ?? null,
                        $row,
                    ),
                    // Den podpisu prohlášení (JMHZ 10575); bez něj klíč chybí
                    // a snímek zůstává stejný jako dřív.
                    ...self::taxDeclarationSignedOn($statutoryEvidence[$employeeId] ?? null),
                    'risky_work' => (bool) $row['risky_work'],
                    'social_employer_rate_category' =>
                        (string) $row['social_employer_rate_category'],
                    'social_employer_rate_category_evidence' =>
                        $row['social_employer_rate_category_evidence'],
                    // Kategorizace rizika JMHZ 10274 u písm. b) (6/7).
                    'jmhz_risk_categorization_code' =>
                        $row['jmhz_risk_categorization_code'] ?? null,
                    'social_part_time_discount_reason' =>
                        (string) $row['social_part_time_discount_reason'],
                    'social_part_time_discount_evidence' =>
                        $row['social_part_time_discount_evidence'],
                    'social_part_time_discount_notified_on' =>
                        $row['social_part_time_discount_notified_on'],
                    // Doložený záměr OZUSPOJ. Ručně opsané datum výš zůstává
                    // jen jako zmrazená historie starších revizí — nárok podle
                    // § 7a odst. 5 se od téhle migrace posuzuje z evidence
                    // záměrů, protože ta jediná ví, KDY bylo oznámení doručeno
                    // a NA JAKÉ OBDOBÍ platí.
                    'social_part_time_discount_intent' =>
                        $discountIntentRows[$employmentId] ?? null,
                    // Výsledek věkové podmínky důvodu slevy (§ 7a odst. 1
                    // písm. a, d, g). Do snímku jde jen odvozený výrok, ne
                    // datum narození - snímek se ukládá nešifrovaně.
                    'social_part_time_discount_age_condition' =>
                        $this->discountAgeCondition($row, $periodStart, $periodEnd),
                    // Zaměstnavatel na chráněném trhu práce (REGZEL ID 10211):
                    // zaměstnanci s postižením u něj sleva nenáleží (§ 7a odst. 3
                    // písm. d). Bez profilu REGZEL se bere „ne" jako jinde v mzdách.
                    'employer_protected_labor_market' =>
                        (int) ($row['employer_protected_labor_market'] ?? 0) === 1,
                    'foreign_legislation_country_code' =>
                        $row['foreign_legislation_country_code'],
                    'a1_certificate_until' => $row['a1_certificate_until'],
                ];
                // Člen družstva nebo SVJ (§ 5 písm. a) body 4 a 5 zákona
                // č. 48/1997 Sb.) je zaměstnancem pro ZP jen v měsíci se
                // započitatelným příjmem. Klíč jde do snímku jen u takového
                // vztahu, ostatním zůstává snímek i otisk vstupu beze změny.
                if ((int) ($row['health_association_member'] ?? 0) === 1) {
                    $termSnapshot['health_association_member'] = true;
                }
            }
            $people[$employeeId]['employments'][] = [
                'employment' => [
                    'id' => $employmentId,
                    'employee_id' => $employeeId,
                    'office_id' => $row['office_id'] === null
                        ? null
                        : (int) $row['office_id'],
                    'office_registration' => $officeRegistration,
                    'code' => (string) $row['employment_code'],
                    'relation_type' => (string) $row['relation_type'],
                    'status' => (string) $row['employment_status'],
                    'start_date' => $row['start_date'],
                    'actual_start_date' => $row['actual_start_date'],
                    'end_date' => $row['end_date'],
                    'monthly_gross_minor' => $row['monthly_gross_minor'] === null
                        ? null
                        : (int) $row['monthly_gross_minor'],
                    'is_primary' => $row['term_is_primary'] === null
                        ? null
                        : (bool) $row['term_is_primary'],
                    // Člen orgánu, který je zároveň společníkem (odměna za výkon
                    // funkce proti 366). Klíč jen u takového vztahu, ostatním
                    // zůstává snímek i otisk vstupu beze změny.
                    ...((int) ($row['statutory_partner'] ?? 0) === 1
                        && (string) $row['relation_type'] === 'statutory_body'
                        ? ['statutory_partner' => true]
                        : []),
                ],
                'term' => $termSnapshot,
                ...(!isset($hourlyFrozen['latest'][$employmentId]) ? [] : ['hourly_wage_claims' => $hourlyFrozen['latest'][$employmentId]]),
                ...(!isset($hourlyAverageCheck['source'][$employmentId]) ? [] : ['hourly_average_input_sources' => $hourlyAverageCheck['source'][$employmentId]]),
                ...(($hourlyTerms[$employmentId] ?? []) === [] ? [] : [
                    'hourly_remuneration_terms' => $hourlyTerms[$employmentId],
                    'hourly_entitlement_context' => $hourlyContexts[$employmentId] ?? null,
                ]),
                ...(!array_key_exists($employmentId, $settlementTerms) ? [] : [
                    'hourly_settlement_only' => true,
                    'hourly_settlement_terms' => $settlementTerms[$employmentId],
                    'hourly_entitlement_context' => $hourlyContexts[$employmentId] ?? null,
                ]),
                'ordinary_evidence_profile' => $row['term_id'] === null
                    ? null
                    : [
                        'source_term_id' => (int) $row['term_id'],
                        'source_term_row_version' => (int) $row['term_row_version'],
                        'orchard_discount_eligible' =>
                            (bool) $row['jmhz_orchard_discount_eligible'],
                        'specific_legal_fact_applies' =>
                            (bool) $row['jmhz_specific_legal_fact_applies'],
                        'ozp_employment_support_applies' =>
                            (bool) $row['jmhz_ozp_employment_support_applies'],
                        'deep_mining_work_applies' =>
                            (bool) $row['jmhz_deep_mining_work_applies'],
                    ],
                'average_earning' => $this->averageEarningSnapshot($row),
                'time_month' => $timeMonth,
                ...(!array_key_exists($employmentId, $evidenceTerms) ? [] : [
                    'worked_time_evidence' => $workedTimeEvidence[$employmentId] ?? null,
                ]),
                'absences' => $absences,
                ...($cancelledAbsenceVersions === [] ? [] : [
                    'cancelled_absence_versions' => $cancelledAbsenceVersions,
                ]),
                'inputs' => $inputs,
                'risky_savings_evidence' => $riskySavingsEvidence,
                ...$this->dimensionSnapshot(
                    $dimensionRows[$employmentId] ?? [],
                    $employmentId,
                    max($periodStart, $row['actual_start_date'] ?? $row['start_date'] ?? $periodStart),
                    min($periodEnd, $row['end_date'] ?? $periodEnd),
                    $periodStart,
                ),
                // Potvrzený odložený příjem (JMHZ 10548) za tento měsíc; jen
                // tam, kde ho účetní potvrdila, ostatní vstup se nemění.
                ...($deferredIncome === null ? [] : ['deferred_income' => $deferredIncome]),
                // Jiný příjem povinného v době poskytování odstupného (§ 299
                // odst. 4 věta druhá o. s. ř.) zadaný v kartě Skončení vztahu;
                // jen tam, kde je vyplněný, ostatní vstup se nemění.
                ...(($row['severance_other_income_from'] ?? null) === null ? [] : [
                    'severance_garnishment' => [
                        'other_income_from' => (string) $row['severance_other_income_from'],
                        'other_payer_applies_protected_amount' =>
                            (bool) $row['severance_other_payer_applies_protected_amount'],
                    ],
                ]),
            ];
        }
        ksort($people, SORT_NUMERIC);
        foreach ($people as &$person) {
            usort(
                $person['employments'],
                static fn (array $left, array $right): int =>
                    (int) $left['employment']['id']
                    <=> (int) $right['employment']['id'],
            );
        }
        unset($person);

        foreach ($this->receivedEnforcementValidations(
            $supplierId,
            array_keys($people),
            $paymentDate,
        ) as $validation) {
            $validations[] = $validation;
        }
        foreach (self::exhaustedCurrentMaintenanceValidations(
            $enforcementEvidence,
            array_keys($people),
        ) as $validation) {
            $validations[] = $validation;
        }

        // Nepodepsané prohlášení poplatníka je rozhodnutý stav, ne mezera —
        // assembler ho proto neblokuje. Má ale daňový dopad (bez slevy na
        // poplatníka a zvýhodnění, u DPP a zaměstnání malého rozsahu pod
        // rozhodnou částkou srážka) a hromadné doplnění ho umí zapsat na jedno
        // kliknutí. Jedno souhrnné varování za firmu, ne řádek na osobu:
        // u 200 lidí by jednotlivá varování přehlušila skutečné problémy.
        // Validace do `$data` nevstupují, takže `input_hash` se nemění.
        //
        // Jednatel a společník (osoba jen se vztahy orgánu společnosti) se
        // nepočítají: prohlášení u nich obvykle vědomě nepodepisují, protože
        // ho uplatňují u jiného plátce, a záloha bez slevy je běžný stav, ne
        // přehlédnutí. Daňový dopad je stejný jako u kohokoliv jiného (včetně
        // srážky pod rozhodnou částkou), mění se jen to, co běh hlásí.
        // Osoba, která má vedle funkce i jiný vztah, se počítá dál.
        // Id osob nese souhrn kvůli trvalému skrytí po osobách.
        //
        // Osoba bez záznamu o prohlášení se počítá jako nepodepsaná (zákonný
        // výchozí stav, PayrollRunStatutoryInputAssembler::taxDeclarationIssue()),
        // proto patří do téhož souhrnu. U nepodepsaných se výpočet neptá ani
        // na rezidenci; chybějící připomene vlastní souhrn, protože ji bude
        // potřebovat potvrzení o příjmech i pozdější podpis prohlášení.
        $unsignedDeclarations = [];
        $unsignedWithoutResidence = [];
        $withoutHealthCoverage = [];
        $withoutSocialJurisdiction = [];
        $withoutOpeningBalances = [];
        foreach ($people as $personId => $person) {
            foreach (['social_insurance', 'income_tax'] as $accumulatorKind) {
                $accumulator = $person['statutory_accumulators'][$accumulatorKind] ?? null;
                if (is_array($accumulator)
                    && ($accumulator['status'] ?? null) === 'unverified'
                    && ($accumulator['issue_code'] ?? null) === 'annual_accumulator_missing'
                ) {
                    $withoutOpeningBalances[(int) $personId] = (int) $personId;
                }
            }
            $personEvidence = $statutoryEvidence[$personId] ?? null;
            if (is_array($personEvidence)
                && $person['employments'] !== []
                && !is_array($personEvidence['social']['jurisdiction'] ?? null)
            ) {
                $withoutSocialJurisdiction[] = (int) $personId;
            }
            if (is_array($personEvidence)
                && $person['employments'] !== []
                && !is_array($personEvidence['health']['coverage'] ?? null)
            ) {
                $withoutHealthCoverage[] = (int) $personId;
            }
            $declaration = $personEvidence['income_tax']['declaration'] ?? null;
            $unsigned = is_array($declaration)
                ? ($declaration['status'] ?? null) === 'not-signed'
                : is_array($personEvidence)
                    && PayrollRunStatutoryInputAssembler::taxDeclarationIssue(
                        $personEvidence,
                        $person['employments'],
                    ) === null;
            if (!$unsigned) {
                continue;
            }
            $residence = $personEvidence['income_tax']['residence'] ?? null;
            if (!is_array($residence) || ($residence['residence'] ?? null) === 'unverified') {
                $unsignedWithoutResidence[] = (int) $personId;
            }
            if (self::onlyCompanyBodyRelations($person['employments'])) {
                continue;
            }
            $unsignedDeclarations[] = (int) $personId;
        }
        if ($unsignedDeclarations !== []) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'tax_declaration_not_signed_summary',
                'run',
                null,
                self::unsignedDeclarationsMessage(count($unsignedDeclarations)),
                '/payroll/people',
                subjectIds: $unsignedDeclarations,
            );
        }
        if ($unsignedWithoutResidence !== []) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'tax_residence_missing_unsigned_summary',
                'run',
                null,
                self::unsignedWithoutResidenceMessage(count($unsignedWithoutResidence)),
                '/payroll/people?bulk=statutory_defaults',
                subjectIds: $unsignedWithoutResidence,
            );
        }
        if ($withoutOpeningBalances !== []) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'annual_accumulator_missing_summary',
                'run',
                null,
                self::withoutOpeningBalancesMessage(count($withoutOpeningBalances)),
                '/payroll/imports?tab=registration',
                subjectIds: array_values($withoutOpeningBalances),
            );
        }
        if ($withoutSocialJurisdiction !== []) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'social_jurisdiction_missing_summary',
                'run',
                null,
                self::withoutSocialJurisdictionMessage(count($withoutSocialJurisdiction)),
                '/payroll/people?bulk=statutory_defaults',
                subjectIds: $withoutSocialJurisdiction,
            );
        }
        if ($withoutHealthCoverage !== []) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'health_coverage_missing_summary',
                'run',
                null,
                self::withoutHealthCoverageMessage(count($withoutHealthCoverage)),
                '/payroll/people?bulk=health_insurer',
                subjectIds: $withoutHealthCoverage,
            );
        }

        $data = [
            'schema_version' => 'payroll-run-input.v2',
            'supplier_id' => $supplierId,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'payment_date' => $paymentDate,
            'statutory_period' => $statutoryPeriod->toSnapshot(),
            'risky_savings_ruleset' => $riskySavingsRules->toSnapshot(),
            'employer_policy' => $employerPolicy,
            'employer' => $employer,
            'office_id' => $officeId,
            'ruleset_manifest' => $manifest,
            'people' => array_values($people),
        ];
        $json = CanonicalJson::encode($data);

        return new PayrollRunInputSnapshot(
            $data,
            $json,
            hash('sha256', $json),
            hash('sha256', $manifestJson),
            $validations,
        );
    }

    /**
     * Mzdový rok bez legislativní sady se nespočítá a účetní se to má dozvědět
     * srozumitelně a hned při založení běhu, ne jako technickou chybu
     * „Expected exactly one inspectable social_insurance ruleset" z hloubi
     * výpočtu. Rozhoduje totéž pravidlo jako podporované roky
     * ({@see PayrollRulesetYearCoverage::CALCULATION_CRITICAL_DOMAINS}); sada
     * přidaná v administraci rok zpřístupní bez nové verze aplikace.
     *
     * @throws \DomainException rok nepokrývá některá výpočtově kritická doména
     */
    public function assertRulesetCoverage(string $periodStart): void
    {
        $period = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        if ($period === false || $period->format('Y-m-d') !== $periodStart) {
            throw new \InvalidArgumentException('Mzdové období není platné.');
        }
        $periodEnd = $period->modify('last day of this month')->format('Y-m-d');
        $missing = [];
        foreach (PayrollRulesetYearCoverage::CALCULATION_CRITICAL_DOMAINS as $domain) {
            if (!PayrollRulesetYearCoverage::coversDate($this->rulesets, $domain, $periodStart)
                || !PayrollRulesetYearCoverage::coversDate($this->rulesets, $domain, $periodEnd)
            ) {
                $missing[] = self::RULESET_DOMAIN_LABELS[$domain->value] ?? $domain->value;
            }
        }
        if ($missing === []) {
            return;
        }
        throw new \DomainException(sprintf(
            'Mzdy za %s zatím nejde spočítat: aplikace pro rok %s nemá legislativní sadu (%s). '
                . 'Sazby a částky pro nový rok se do aplikace doplňují aktualizací po jejich vyhlášení '
                . 've Sbírce zákonů; dostupné sady najdete v Mzdy → Legislativní pravidla mezd. '
                . 'Měsíce předchozího roku zpracujete beze změny.',
            $period->format('m/Y'),
            $period->format('Y'),
            implode(', ', $missing),
        ));
    }

    /** @var array<string,string> */
    private const RELATION_LABELS = [
        'employment' => 'pracovní poměr',
        'small_scale_employment' => 'zaměstnání malého rozsahu',
        'dpp' => 'DPP',
        'dpc' => 'DPČ',
        'partner_dependent' => 'příjem společníka',
        'statutory_body' => 'statutární orgán',
    ];

    private const RULESET_DOMAIN_LABELS = [
        'income_tax' => 'daň z příjmů',
        'social_insurance' => 'sociální pojištění',
        'health_insurance' => 'zdravotní pojištění',
        'employment_thresholds' => 'minimální mzda a rozhodné příjmy',
        'compensation_averages' => 'náhrady a průměrný výdělek',
    ];

    /**
     * Věta souhrnného varování o nepodepsaných prohlášeních. Veřejná, protože
     * po skrytí části osob ji se sníženým počtem skládá i
     * {@see PayrollWarningSuppressionSet}.
     */
    public static function unsignedDeclarationsMessage(int $count): string
    {
        return sprintf(
            'Počet osob s nepodepsaným prohlášením poplatníka k dani: %d. Osoba'
            . ' bez záznamu o prohlášení se počítá jako nepodepsaná. Záloha'
            . ' se jim počítá bez slevy na poplatníka a bez daňového zvýhodnění;'
            . ' u dohody o provedení práce a zaměstnání malého rozsahu s příjmem'
            . ' pod rozhodnou částkou se daň počítá zvlášť sazbou 15 %% (§ 6 odst. 4 ZDP;'
            . ' do roku 2026 srážková daň, od roku 2027 samostatný základ zálohy).'
            . ' Ověřte, že to odpovídá skutečnosti.',
            $count,
        );
    }

    public static function unsignedWithoutResidenceMessage(int $count): string
    {
        return sprintf(
            'Počet osob bez podepsaného prohlášení a bez ověřené daňové rezidence: %d.'
            . ' Výpočet daně ji u nich nepotřebuje (bez prohlášení se slevy'
            . ' neuplatní a daň se počítá stejně u rezidenta i nerezidenta).'
            . ' Doplňte ji před vystavením potvrzení o zdanitelných příjmech'
            . ' nebo před podpisem prohlášení, hromadně v Mzdy → Zaměstnanci'
            . ' → Další funkce → Doplnit výchozí zákonné údaje.',
            $count,
        );
    }

    public static function withoutOpeningBalancesMessage(int $count): string
    {
        return sprintf(
            'Počet osob bez počátečních ročních úhrnů (pojistné a daň za dřívější'
            . ' měsíce roku): %d. Měsíční záloha i srážková daň se počítají za měsíc'
            . ' a roční úhrny pro ně nejsou potřeba. Od února při kladném základu sociálního pojištění'
            . ' výpočet osoby počká na doložený úhrn kvůli ročnímu stropu.'
            . ' Úhrny naimportujte hromadně v Mzdy → Importy → JMHZ (počáteční stavy).'
            . ' Na kartě vztahu uložte nulový stav pouze tehdy, máte-li ověřeno,'
            . ' že zaměstnanec u vás dříve v tomto roce neměl pojistný příjem.',
            $count,
        );
    }

    public static function withoutSocialJurisdictionMessage(int $count): string
    {
        return sprintf(
            'Počet osob bez příslušnosti k sociálnímu pojištění v zákonné evidenci: %d.'
            . ' U dohody, která v měsíci nezaloží účast na pojištění (bez příjmu nebo'
            . ' pod rozhodnou částkou), pojistné nevzniká a výpočet pokračuje; kde'
            . ' účast vznikne, výpočet osobu zastaví. Příslušnost potřebuje i měsíční'
            . ' hlášení JMHZ. Doplňte ji hromadně v Mzdy → Zaměstnanci → Další funkce'
            . ' → Doplnit výchozí zákonné údaje.',
            $count,
        );
    }

    public static function withoutHealthCoverageMessage(int $count): string
    {
        return sprintf(
            'Počet osob bez zdravotní pojišťovny v zákonné evidenci: %d. U dohody'
            . ' bez účasti na zdravotním pojištění (příjem pod rozhodnou částkou)'
            . ' pojistné nevzniká a výpočet pokračuje; kde účast vznikne, výpočet'
            . ' osobu zastaví. Pojišťovnu doplňte hromadně v Mzdy → Zaměstnanci'
            . ' → Další funkce → Zdravotní pojišťovny hromadně. Registrace u ČSSZ'
            . ' kód pojišťovny vyžaduje; není-li znám, uvede se 999 (ostatní).',
            $count,
        );
    }

    /**
     * Aktuální stav podkladů, které snímek zmrazuje — bez stavby celého snímku.
     *
     * Pro detekci zastaralé otevřené revize ({@see PayrollRunSourceDriftDetector}).
     * Musí jít TÝMIŽ dotazy a TOUŽ normalizací jako `build()`; vlastní výklad
     * by hlásil změnu tam, kde by nový snímek vyšel stejně, nebo naopak mlčel.
     * Množina vztahů jde přes `employmentRows()`, takže nový vztah v období
     * (nástup, vstup po skončení) se pozná stejně, jako by ho vzal nový snímek.
     *
     * @param list<int> $employmentIds vztahy zmrazeného snímku
     * @param list<int> $employeeIds osoby zmrazeného snímku
     * @return array{
     *   eligible_employment_ids:list<int>,
     *   employment_facts:array<int,array<string,mixed>>,
     *   inputs:array<int,list<array<string,mixed>>>,
     *   absences:array<int,list<array<string,mixed>>>,
     *   worked_time_evidence:array<int,array<string,mixed>>,
     *   manual_time_month_state:array<int,array<string,mixed>>,
     *   hourly_remuneration_terms:array<int,list<array<string,mixed>>>,
     *   statutory_evidence:array<int,mixed>|null
     * }
     */
    public function currentSources(
        int $supplierId,
        string $periodStart,
        string $paymentDate,
        ?int $officeId,
        array $employmentIds,
        array $employeeIds,
    ): array {
        $period = \DateTimeImmutable::createFromFormat('!Y-m-d', $periodStart);
        if ($supplierId <= 0 || $period === false || $period->format('Y-m-d') !== $periodStart) {
            throw new \InvalidArgumentException('Období mzdového běhu není platné.');
        }
        $periodEnd = $period->modify('last day of this month')->format('Y-m-d');

        $eligible = [];
        $eligibleEmployees = [];
        $eligibleRows = $this->employmentRows($supplierId, $periodStart, $periodEnd, $officeId);
        foreach ($eligibleRows as $row) {
            $eligible[] = (int) $row['employment_id'];
            $eligibleEmployees[] = (int) $row['employee_id'];
        }
        $allEmployments = array_values(array_unique([...$employmentIds, ...$eligible]));
        $inputRows = $this->batch->inputs($supplierId, $allEmployments, $periodStart);
        $absenceRows = $this->batch->absences(
            $supplierId,
            $allEmployments,
            $periodStart,
            $periodEnd,
        );
        $inputs = [];
        $absences = [];
        foreach ($allEmployments as $employmentId) {
            $inputs[$employmentId] = $this->inputs($inputRows[$employmentId] ?? []);
            $absences[$employmentId] = $this->absences($absenceRows[$employmentId] ?? []);
        }

        $statutoryEvidence = null;
        if ($this->statutoryEvidence !== null) {
            $statutoryPeriod = ($this->periods ?? new PayrollStatutoryPeriodResolver())
                ->resolve($periodStart, $paymentDate);
            $statutoryEvidence = $this->statutoryEvidence->snapshotMany(
                $supplierId,
                array_values(array_unique([...$employeeIds, ...$eligibleEmployees])),
                $statutoryPeriod->taxCalculationDate,
            );
        }

        $hourlyTerms = $this->batch->hourlyRemunerationTerms($supplierId, $allEmployments, $periodStart, $periodEnd);
        $settlementIds = array_values(array_diff((new PayrollHourlyEntitlementLedger($this->db))->employmentIdsWithOutstanding($supplierId, $allEmployments, $periodStart, includeCurrentClaims: true), array_keys($hourlyTerms)));
        $settlementTerms = $this->batch->remunerationTerms($supplierId, $settlementIds, $periodStart, $periodEnd);
        foreach ($settlementIds as $id) $settlementTerms[$id] ??= [];
        $evidenceTerms = $hourlyTerms + $settlementTerms;
        $hourlyFrozen = $this->batch->hourlyFrozenClaims($supplierId, array_keys($evidenceTerms), $periodStart);
        foreach ($allEmployments as $employmentId) $inputs[$employmentId] = $this->inputs($inputRows[$employmentId] ?? [], $hourlyFrozen['inputs']);
        $workedTime = new PayrollWorkedTimeEvidence($this->db);
        $hourlySources = $workedTime->loadMany($supplierId, array_keys($evidenceTerms), $periodStart);
        $hourlyContexts = $evidenceTerms === [] ? [] : (new PayrollHourlyEntitlementContextLoader($this->db))->forMany(
            $supplierId, $periodStart, $eligibleRows, $evidenceTerms, $hourlySources,
        );
        $monthlyParts = (new PayrollHourlyMonthlyParts($this->db))->forMany($supplierId, $periodStart, $eligibleRows, $hourlyTerms, false, \MyInvoice\Service\Payroll\PayrollHourlyWagePreview::minimumFundIds($hourlyContexts));
        foreach ($monthlyParts as $id => $part) $hourlyContexts[$id]['monthly_fund_source'] = $part['source'];
        $hourlyAverageCheck = (new \MyInvoice\Service\Payroll\PayrollHourlyAverageInputGuard($this->db))->invalidInputs($supplierId, $periodStart, $inputRows, $hourlyContexts);
        $monthlyHolidayPolicy = $this->db->pdo()->prepare(
            'SELECT pay_monthly_holiday_at_average FROM payroll_employer_policies
              WHERE supplier_id = ? AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
              ORDER BY valid_from DESC LIMIT 1',
        );
        $monthlyHolidayPolicy->execute([$supplierId, $periodStart, $periodStart]);
        $monthlyHoliday = (int) $monthlyHolidayPolicy->fetchColumn() === 1
            ? new PayrollMonthlyHolidayCompensation($this->db, $this->rulesets, $supplierId, $periodStart, $periodEnd)
            : null;
        if ($monthlyHoliday !== null) {
            $timeMonths = $this->batch->timeMonths($supplierId, $eligible, $periodStart);
            $deferredIncomes = $this->deferredIncomes($supplierId, $periodStart);
            foreach ($eligibleRows as $row) {
                $employmentId = (int) $row['employment_id'];
                if (isset($deferredIncomes[$employmentId])) {
                    continue;
                }
                $month = isset($timeMonths[$employmentId]) ? $this->timeMonth($timeMonths[$employmentId]) : null;
                try {
                    $inputs[$employmentId] = $monthlyHoliday->apply($row, $month, $inputs[$employmentId], isset($hourlyTerms[$employmentId]));
                } catch (\DomainException) {
                    // Při ztrátě podkladu vypuštění odvozeného řádku vyvolá rozdíl proti uzamčené revizi.
                }
            }
        }
        $employmentFacts = [];
        $averageEarnings = [];
        foreach ($eligibleRows as $row) {
            $employmentFacts[(int) $row['employment_id']] = self::employmentDriftFactsFromRow($row);
            $averageEarnings[(int) $row['employment_id']] = $this->averageEarningSnapshot($row);
        }
        return [
            'eligible_employment_ids' => $eligible,
            'employment_facts' => $employmentFacts,
            'worked_time_evidence' => $hourlySources,
            'hourly_entitlement_context' => $hourlyContexts,
            'hourly_average_input_sources' => $hourlyAverageCheck['source'],
            'hourly_wage_claims' => $hourlyFrozen['latest'],
            'manual_time_month_state' => $workedTime->manualHistoryStates(
                $supplierId, array_values(array_diff($allEmployments, array_keys($hourlyTerms))), $periodStart,
            ),
            'hourly_remuneration_terms' => $hourlyTerms,
            'hourly_settlement_terms' => $settlementTerms,
            'inputs' => $inputs,
            'absences' => $absences,
            'statutory_evidence' => $statutoryEvidence,
            'average_earnings' => $averageEarnings,
        ];
    }

    /**
     * Údaje vztahu, které snímek nese a které účetní mění běžnou prací (hlavní
     * vztah, místo výkonu, účtárna, úvazek, druh činnosti, mzda). Jméno osoby
     * záměrně ne: výpočet nemění a oprava překlepu nemá zastavit schválení.
     *
     * Dřív je detektor zastaralé revize nesledoval: po změně podmínek přepočet
     * počítal ze starého snímku a jako „beze změny" se tvářil i seznam běhů,
     * takže pomohlo jen ruční „Obnovit podklady". Hodnoty jdou z TÉHOŽ řádku
     * `employmentRows()`, ze kterého je `build()` zapisuje do snímku; druhá
     * strana ({@see self::employmentDriftFactsFromSnapshot()}) je čte ze
     * zmrazeného snímku a obě prochází stejnou normalizací.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function employmentDriftFactsFromRow(array $row): array
    {
        $hasTerm = $row['term_id'] !== null;

        return self::normalizeDriftFacts([
            'office_id' => $row['office_id'],
            'relation_type' => $row['relation_type'],
            'status' => $row['employment_status'],
            'start_date' => $row['start_date'],
            'actual_start_date' => $row['actual_start_date'],
            'end_date' => $row['end_date'],
            'monthly_gross_minor' => $row['monthly_gross_minor'],
            'is_primary' => $row['term_is_primary'],
            'term_id' => $row['term_id'],
            ...array_combine(
                array_map(static fn (string $key): string => 'term.' . $key, self::DRIFT_TERM_KEYS),
                array_map(static fn (string $key): mixed => $hasTerm ? ($row[$key] ?? null) : null, self::DRIFT_TERM_KEYS),
            ),
        ]);
    }

    /**
     * Protějšek {@see self::employmentDriftFactsFromRow()} ze zmrazeného snímku.
     * Klíč, který starší snímek nenese, se vynechá, aby revize ze starší verze
     * nehlásila změnu jen proto, že ho tehdy snímek nezapisoval.
     *
     * @param array<string,mixed> $entry vztah ze snímku (`people[].employments[]`)
     * @return array<string,mixed>
     */
    public static function employmentDriftFactsFromSnapshot(array $entry): array
    {
        $employment = is_array($entry['employment'] ?? null) ? $entry['employment'] : [];
        $term = is_array($entry['term'] ?? null) ? $entry['term'] : null;
        $facts = [];
        foreach ([
            'office_id' => [$employment, 'office_id'],
            'relation_type' => [$employment, 'relation_type'],
            'status' => [$employment, 'status'],
            'start_date' => [$employment, 'start_date'],
            'actual_start_date' => [$employment, 'actual_start_date'],
            'end_date' => [$employment, 'end_date'],
            'monthly_gross_minor' => [$employment, 'monthly_gross_minor'],
            'is_primary' => [$employment, 'is_primary'],
        ] as $key => [$source, $field]) {
            if (array_key_exists($field, $source)) {
                $facts[$key] = $source[$field];
            }
        }
        $facts['term_id'] = $term['id'] ?? null;
        foreach (self::DRIFT_TERM_KEYS as $key) {
            if ($term === null) {
                $facts['term.' . $key] = null;
            } elseif (array_key_exists($key, $term)) {
                $facts['term.' . $key] = $term[$key];
            }
        }

        return self::normalizeDriftFacts($facts);
    }

    /**
     * Sloupce podmínek, které snímek přebírá beze změny pod stejným klíčem.
     *
     * @var list<string>
     */
    private const DRIFT_TERM_KEYS = [
        'weekly_hours',
        'workload_basis_points',
        'activity_code',
        'jmhz_relationship_detail_code',
        'work_place',
        'jmhz_workplace_municipality_code',
        'jmhz_workplace_country_code',
        'social_insurance_participation',
        'health_insurance_participation',
        'tax_regime',
        'risky_work',
        'social_employer_rate_category',
    ];

    /**
     * Jednotné typy pro porovnání: čísla jako int, příznaky jako bool, zbytek
     * jako text. PDO vrací z řádku texty, snímek nese už přetypované hodnoty.
     *
     * @param array<string,mixed> $facts
     * @return array<string,mixed>
     */
    private static function normalizeDriftFacts(array $facts): array
    {
        $normalized = [];
        foreach ($facts as $key => $value) {
            $normalized[$key] = match (true) {
                $value === null => null,
                in_array($key, ['is_primary', 'term.risky_work'], true) => (bool) $value,
                in_array($key, ['office_id', 'monthly_gross_minor', 'term_id', 'term.workload_basis_points'], true) => (int) $value,
                $key === 'term.weekly_hours' => number_format((float) $value, 2, '.', ''),
                default => (string) $value,
            };
        }
        ksort($normalized);

        return $normalized;
    }

    /** @param list<array<string,mixed>> $employments */
    private static function onlyCompanyBodyRelations(array $employments): bool
    {
        if ($employments === []) {
            return false;
        }
        foreach ($employments as $employment) {
            $type = PayrollRelationType::tryFrom((string) ($employment['employment']['relation_type'] ?? ''));
            if ($type === null || !$type->isCompanyBody()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Prohlášení k dani do snímku vztahu.
     *
     * Zdrojem je ZÁKONNÁ EVIDENCE OSOBY, ne sloupec smluvních podmínek.
     * Prohlášení se podepisuje (i odvolává) kdykoliv v průběhu vztahu, kdežto
     * `payroll_employment_terms` je verze smlouvy — dokud se hodnota brala
     * odtud, znamenal každý pozdější podpis rozpor mezi oběma místy a mzdový
     * běh na něj spadl (`tax_declaration_term_conflict`), aniž by ho kdo mohl
     * odstranit jinak než novou verzí smluvních podmínek.
     *
     * Sloupec zůstává záložním zdrojem jen tam, kde evidence není k dispozici
     * (volitelná závislost). Osoba s evidencí bez záznamu o prohlášení je
     * nepodepsaná, stejně jako ve výpočtu.
     *
     * @param array<string,mixed> $row
     */
    private function taxDeclarationSigned(mixed $evidence, array $row): bool
    {
        if (is_array($evidence)) {
            $incomeTax = $evidence['income_tax'] ?? null;
            $declaration = is_array($incomeTax) ? ($incomeTax['declaration'] ?? null) : null;
            $status = is_array($declaration) ? ($declaration['status'] ?? null) : null;

            // Bez účinného záznamu v evidenci prohlášení podepsané není
            // (migrace 1643, § 38k ZDP); výpočet i hlášení tak říkají totéž.
            return $status === 'signed';
        }

        return (bool) $row['tax_declaration_signed'];
    }

    /**
     * Adresa místa výkonu (10550 až 10554) jde do snímku celá, jakmile je
     * zadaná aspoň jedna její část: chybějící číslo popisné je pak doložené
     * „nemá" (kontrakt JMHZ 2027), ne neznámé. Státní zástupce (10587) jen
     * s odpovědí.
     *
     * @param array<string,mixed> $row
     * @return array<string,string|bool|null>
     */
    private static function jmhz2027TermFacts(array $row): array
    {
        $address = [];
        foreach ([
            'jmhz_workplace_address_point_code',
            'jmhz_workplace_street',
            'jmhz_workplace_house_number',
            'jmhz_workplace_orientation_number',
            'jmhz_workplace_postal_code',
        ] as $key) {
            $value = $row[$key] ?? null;
            $address[$key] = $value === null || $value === '' ? null : (string) $value;
        }
        $facts = array_filter($address, static fn (?string $value): bool => $value !== null) === []
            ? []
            : $address;
        $prosecutor = $row['jmhz_state_prosecutor'] ?? null;
        if ($prosecutor !== null) {
            $facts['jmhz_state_prosecutor'] = (bool) $prosecutor;
        }

        return $facts;
    }

    /** @return array{tax_declaration_signed_on?:string} */
    private static function taxDeclarationSignedOn(mixed $evidence): array
    {
        $incomeTax = is_array($evidence) ? ($evidence['income_tax'] ?? null) : null;
        $declaration = is_array($incomeTax) ? ($incomeTax['declaration'] ?? null) : null;
        $signedOn = is_array($declaration) && ($declaration['status'] ?? null) === 'signed'
            ? ($declaration['signed_on'] ?? null)
            : null;

        return is_string($signedOn) ? ['tax_declaration_signed_on' => $signedOn] : [];
    }

    /**
     * Potvrzení odloženého příjmu (JMHZ scénář 8) za měsíc po vztazích.
     *
     * Bez sondy na existenci tabulky: tu zakládá migrace 1917 a snapshot běhu
     * nesmí stát víc dotazů podle toho, jestli je schéma v cache
     * (PayrollRunSnapshotBatchLoadTest).
     *
     * @return array<int,array{deferred_type:string,note:?string,row_version:int}>
     */
    private function deferredIncomes(int $supplierId, string $periodStart): array
    {
        return (new \MyInvoice\Repository\Payroll\PayrollDeferredIncomeRepository($this->db))
            ->forPeriod($supplierId, $periodStart);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function riskySavingsEvidence(array $row): ?array
    {
        if ($row['risky_savings_id'] === null) {
            return null;
        }
        return [
            'id' => (int) $row['risky_savings_id'],
            'period_start' => (string) $row['risky_savings_period_start'],
            'revision_no' => (int) $row['risky_savings_revision_no'],
            'risk_factor' => (string) $row['risky_savings_risk_factor'],
            'work_category' => (int) $row['risky_savings_work_category'],
            'qualifying_shift_eighths' =>
                (int) $row['risky_savings_qualifying_shift_eighths'],
            'right_claimed_on' =>
                (string) $row['risky_savings_right_claimed_on'],
            'employee_informed_on' =>
                $row['risky_savings_employee_informed_on'],
            'pension_company' =>
                (string) $row['risky_savings_pension_company'],
            'institution_account_id' =>
                $row['risky_savings_institution_account_id'] === null
                    ? null
                    : (int) $row['risky_savings_institution_account_id'],
            'institution_account_row_version' =>
                $row['risky_savings_institution_account_row_version'] === null
                    ? null
                    : (int) $row['risky_savings_institution_account_row_version'],
            'institution_account_hash' =>
                $row['risky_savings_institution_account_hash'],
            'institution_account_masked' =>
                $row['risky_savings_institution_account_masked'],
            'current_institution_account_row_version' =>
                $row['risky_savings_current_account_row_version'] === null
                    ? null
                    : (int) $row['risky_savings_current_account_row_version'],
            'current_institution_account_hash' =>
                $row['risky_savings_current_account_hash'],
            'product_reference' =>
                (string) $row['risky_savings_product_reference'],
            'variable_symbol' => $row['risky_savings_variable_symbol'],
            'specific_symbol' => $row['risky_savings_specific_symbol'],
            'payment_message' => $row['risky_savings_payment_message'],
            'evidence_reference' => $row['risky_savings_evidence_reference'],
            'status' => (string) $row['risky_savings_status'],
            'row_version' => (int) $row['risky_savings_row_version'],
            'approved_at' => $row['risky_savings_approved_at'],
            'approved_by' => $row['risky_savings_approved_by'] === null
                ? null
                : (int) $row['risky_savings_approved_by'],
        ];
    }

    private function riskySavingsValidationMessage(string $issue): string
    {
        return match ($issue) {
            'risky_savings_evidence_not_approved' =>
                'Evidence rozhodných směn pro povinné spoření není schválena.',
            'risky_savings_shift_eighths_invalid' =>
                'Rozsah rozhodných směn pro povinné spoření není platný.',
            'risky_savings_claim_date_invalid' =>
                'Chybí platný den, kdy zaměstnanec uplatnil právo na příspěvek.',
            'risky_savings_claim_not_effective_for_period' =>
                'Právo na příspěvek bylo uplatněno až v tomto období; nárok vzniká nejdříve následující měsíc.',
            'risky_savings_risk_factor_invalid' =>
                'Chybí zákonný rizikový faktor 3. kategorie pro povinné spoření.',
            'risky_savings_work_category_invalid' =>
                'Povinné spoření lze vypočítat jen pro doloženou práci 3. kategorie.',
            'risky_savings_pension_company_missing' =>
                'Chybí penzijní společnost pro povinné spoření.',
            'risky_savings_product_reference_missing' =>
                'Chybí identifikace produktu povinného spoření.',
            'risky_savings_payment_target_invalid' =>
                'Chybí platný ověřený účet penzijní společnosti pro povinné spoření.',
            'risky_savings_payment_target_changed' =>
                'Ověřený účet penzijní společnosti se po schválení podkladu změnil. Zkontrolujte účet a schvalte novou revizi evidence.',
            'risky_savings_employee_not_informed' =>
                'Není evidováno splnění informační povinnosti vůči zaměstnanci podle § 5 zákona č. 324/2025 Sb.',
            default => 'Podklady povinného spoření vyžadují kontrolu.',
        };
    }

    /**
     * Varování k § 93. Bez nakonfigurované služby se nic nepřidává — kontrola je
     * tím pádem přídavek, který nemůže rozbít běh, který ji nemá zapnutou.
     *
     * @param list<array<string,mixed>> $employments
     * @return list<PayrollRunValidation>
     */
    private function overtimeValidations(
        int $supplierId,
        array $employments,
        string $periodStart,
        string $periodEnd,
    ): array {
        if ($this->overtimeLimits === null || $employments === []) {
            return [];
        }
        $employmentIds = [];
        $starts = [];
        foreach ($employments as $row) {
            $employmentId = (int) $row['employment_id'];
            $employmentIds[] = $employmentId;
            $start = $row['actual_start_date'] ?? $row['start_date'] ?? null;
            $starts[$employmentId] = is_string($start) ? $start : null;
        }

        $validations = [];
        foreach ($this->overtimeLimits->assessMany(
            $supplierId,
            $employmentIds,
            $periodStart,
            $periodEnd,
            $starts,
        ) as $assessment) {
            foreach ($this->overtimeLimits->validations($assessment, $periodStart) as $validation) {
                $validations[] = $validation;
            }
        }

        return $validations;
    }

    /**
     * Ověření obce a státu proti číselníku účinnému pro VYKAZOVANÉ OBDOBÍ.
     *
     * Provenience uložená u podmínek vztahu říká, proti čemu se hodnota ověřovala
     * v den, kdy ji někdo zadal — což je jiná otázka než ta, na kterou odpovídá
     * měsíční hlášení. Vztah vzniklý dřív, než ČSSZ začala číselníky vydávat,
     * žádnou provenienci nemá a mít nemůže; kdyby byla podmínkou, nešel by
     * takový člověk vykázat NIKDY, i když jeho obec v číselníku pro vykazovaný
     * měsíc bez problému je. Zaměstnavatel s dlouholetým zaměstnancem by tak
     * hlášení nesestavil vůbec.
     *
     * Uloženou provenienci proto bereme jako doklad navíc: když u podmínek je,
     * musí být načtitelná (poškozený nebo neznámý otisk je chyba evidence).
     * Když není, rozhoduje jen to, jestli obec a stát platí v číselníku
     * účinném pro celé vykazované období — a to se ověřuje tak jako tak níže.
     *
     * @param array<string,mixed> $row
     * @return array<string,string|null>|null
     */
    private function jmhzCodebookValidationForPeriod(
        array $row,
        string $periodStart,
        string $periodEnd,
    ): ?array
    {
        if ($this->jmhzExternalCodebooks === null) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) ? $value : null;

        // Pravidlo je jedno pro běh i hromadné doplnění pracoviště — viz
        // JmhzExternalCodebookCatalog::workplaceProvenanceForPeriod().
        return $this->jmhzExternalCodebooks->workplaceProvenanceForPeriod(
            $text($row['jmhz_workplace_municipality_code']),
            $text($row['work_place']),
            $text($row['jmhz_workplace_country_code']),
            $text($row['jmhz_external_codebook_overlay_key']),
            $text($row['jmhz_external_codebook_manifest_sha256']),
            $periodStart,
            $periodEnd,
        );
    }

    /**
     * @return array{
     *   id:int,
     *   row_version:int,
     *   automatic_posting_enabled:bool
     * }
     */
    private function employerPolicySnapshot(
        int $supplierId,
        string $periodStart,
    ): array {
        $policy = ($this->employerPolicies
            ?? new PayrollEmployerPolicyRepository(
                $this->db,
                new PayrollEmployerPolicyDeletionRepository($this->db, new ActivityLogger($this->db)),
            ))
            ->findEffective($supplierId, $periodStart);
        if ($policy === null) {
            /*
             * Hláška musí jmenovat období, jinak účetní neví, který měsíc
             * vlastně vadí — a hlavně musí říct, CO S TÍM. Typická příčina je
             * mzdová politika založená s účinností „dnes": pak platí až od
             * dneška a všechny dřívější měsíce zůstanou bez ní, přestože
             * pravidla tehdy samozřejmě platila taky.
             */
            throw new \DomainException(sprintf(
                'Za období %s není účinná žádná zaměstnavatelská mzdová '
                    . 'politika%s. Otevřete Mzdy → Nastavení zaměstnavatele → '
                    . 'Mzdové politiky a založte politiku s účinností od %s '
                    . 'nebo dřívější (u té nejstarší patří datum, odkdy firma '
                    . 'vede mzdy, ne dnešek).',
                self::formatPeriod($periodStart),
                $this->describeEarliestPolicy($supplierId, $periodStart),
                $periodStart,
            ));
        }
        $id = $policy['id'] ?? null;
        $rowVersion = $policy['row_version'] ?? null;
        $automaticPosting = $policy['automatic_posting_enabled'] ?? null;
        if (!is_int($id)
            || $id <= 0
            || !is_int($rowVersion)
            || $rowVersion <= 0
            || !is_bool($automaticPosting)
        ) {
            throw new PayrollRunSnapshotFixableException(
                'employer_policy_invalid',
                sprintf(
                    'Zaměstnavatelská mzdová politika účinná za období %s nemá úplná data. '
                        . 'Otevřete Mzdy → Nastavení mezd → Politiky a připravenost, politiku '
                        . 'zkontrolujte (včetně volby automatického účtování) a uložte ji znovu. '
                        . 'Pokud se hláška opakuje, předejte ji správci aplikace.',
                    self::formatPeriod($periodStart),
                ),
                '/payroll/settings?tab=policies',
            );
        }

        return [
            'id' => $id,
            'row_version' => $rowVersion,
            'automatic_posting_enabled' => $automaticPosting,
            ...(($policy['pay_monthly_holiday_at_average'] ?? false) ? ['pay_monthly_holiday_at_average' => true] : []),
        ];
    }

    /**
     * Rovnou na záložku Rizikové spoření zúženou na vztah. Bez `tab` stránka
     * otevře Mzdové vstupy, kde se evidence rizikové práce opravit nedá.
     */
    private static function riskySavingsPath(int $employeeId, int $employmentId): string
    {
        return '/payroll/components?' . http_build_query([
            'tab' => 'risky_savings',
            'person' => $employeeId,
            'employment' => $employmentId,
        ]);
    }

    private static function formatPeriod(string $periodStart): string
    {
        $period = \DateTimeImmutable::createFromFormat('Y-m-d', $periodStart);

        return $period === false ? $periodStart : $period->format('m/Y');
    }

    /**
     * Dovětek, který účetní řekne, PROČ politika nesedí: skoro vždy proto, že
     * ta nejstarší uložená začíná až po hledaném období — typicky dneškem.
     */
    private function describeEarliestPolicy(
        int $supplierId,
        string $periodStart,
    ): string {
        try {
            $statement = $this->db->pdo()->prepare(
                'SELECT MIN(valid_from) FROM payroll_employer_policies
                  WHERE supplier_id = ?',
            );
            $statement->execute([$supplierId]);
            $earliest = $statement->fetchColumn();
        } catch (\PDOException) {
            return '';
        }
        if (!is_string($earliest) || $earliest === '') {
            return ' (zatím není uložená žádná)';
        }
        if ($earliest <= $periodStart) {
            return '';
        }

        return sprintf(' (nejstarší uložená platí až od %s)', $earliest);
    }

    /**
     * Mzdové vstupy vztahů, které do mzdového běhu nepatří.
     *
     * Vztah s nepotvrzeným nástupem (plánovaný, nebo založený až po období),
     * archivovaný či s nástupem po období do běhu nevstoupí
     * ({@see PayrollEmploymentLifecycleSql::payrollPeriodMembershipSql()}).
     * Jeho nezrušené vstupy za období se ale tím neztratí, jen se nevyplatí:
     * u brigádnice zadané před potvrzením nástupu tak z výplat tiše vypadla
     * celá měsíční mzda a kontrola běhu o tom nevěděla, protože hlídala jen
     * vztahy, které v běhu jsou. Doplněk množiny se proto počítá stejným
     * pravidlem členství, ne vlastní kopií.
     *
     * Dotaz začíná vstupy období (`idx_payroll_input_period_status`) a teprve
     * seskupené vztahy spojuje s jejich stavem, takže na velikosti historie
     * vstupů nezávisí.
     *
     * @return list<PayrollRunValidation>
     */
    public function inputsOnUnstartedEmploymentValidations(
        int $supplierId,
        string $periodStart,
        string $periodEnd,
        ?int $officeId,
        array $periodEmployments = [],
    ): array {
        $officeSql = $officeId === null ? '1 = 1' : 'employment.office_id = ?';
        $stmt = $this->db->pdo()->prepare(
            'WITH period_inputs AS (
                    SELECT input.employment_id,
                           COUNT(*) AS input_count,
                           SUM(input.amount_minor) AS amount_minor
                      FROM payroll_inputs input
                     WHERE input.supplier_id = ?
                       AND input.period_start = ?
                       AND input.status IN ("draft", "approved", "locked")
                     GROUP BY input.employment_id
                 ),
                 effective_employment AS (
                    SELECT employment.*,
                           ' . PayrollEmploymentLifecycleSql::effectiveStatusAtPlaceholder() . '
                               AS effective_status,
                           period_inputs.input_count,
                           period_inputs.amount_minor AS input_amount_minor
                      FROM period_inputs
                      JOIN payroll_employments employment
                        ON employment.supplier_id = ?
                       AND employment.id = period_inputs.employment_id
                 )
             SELECT employment.id AS employment_id,
                    employment.employee_id,
                    employment.effective_status,
                    COALESCE(employment.actual_start_date, employment.start_date) AS start_date,
                    employment.input_count,
                    employment.input_amount_minor,
                    ' . \MyInvoice\Repository\Payroll\PayrollPeopleRepository::fullNameExpression('employee') . ' AS full_name,
                    EXISTS (
                        SELECT 1
                          FROM payroll_employment_terms term
                         WHERE term.supplier_id = employment.supplier_id
                           AND term.employment_id = employment.id
                           AND term.effective_from <= ?
                           AND (term.effective_to IS NULL OR term.effective_to >= ?)
                    ) AS has_term
               FROM effective_employment employment
               JOIN payroll_employees employee
                 ON employee.supplier_id = employment.supplier_id
                AND employee.id = employment.employee_id
              WHERE NOT (' . PayrollEmploymentLifecycleSql::payrollPeriodMembershipSql() . ')
                AND ' . $officeSql . '
              ORDER BY employment.employee_id, employment.id'
        );
        $stmt->execute([
            $supplierId,
            $periodStart,
            $periodEnd,
            $supplierId,
            $periodEnd,
            $periodStart,
            ...PayrollEmploymentLifecycleSql::payrollPeriodMembershipParams($periodStart, $periodEnd),
            ...($officeId === null ? [] : [$officeId]),
        ]);

        $validations = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $employmentId = (int) $row['employment_id'];
            $employeeId = (int) $row['employee_id'];
            $status = $row['effective_status'] === null ? null : (string) $row['effective_status'];
            $startDate = $row['start_date'] === null ? null : (string) $row['start_date'];
            $reasons = [];
            if ($status === null || $status === 'planned') {
                $reasons[] = 'nástup není potvrzený';
            } elseif ($status === 'archived') {
                $reasons[] = 'vztah je archivovaný';
            } elseif ($status === 'no_show') {
                $reasons[] = 'vztah je označený jako nenastoupení';
            }
            if ($startDate !== null && $startDate > $periodEnd) {
                $reasons[] = sprintf('nástup je evidovaný až od %s', $startDate);
            }
            if ((int) $row['has_term'] === 0) {
                $reasons[] = 'za období nemá účinné podmínky (zkontrolujte účinnost verze podmínek)';
            }
            if ($reasons === []) {
                $reasons[] = 'vztah do období nepatří';
            }
            $alternatives = self::validEmploymentsOfPerson($periodEmployments, $employeeId, $employmentId, $periodStart);
            $validations[] = new PayrollRunValidation(
                'blocker',
                'inputs_on_unstarted_employment',
                'employment',
                $employmentId,
                sprintf(
                    '%s: pracovní vztah má za období %d nezrušených mzdových vstupů (%s Kč), '
                    . 'ale do mzdového běhu nevstoupí, protože %s. Bez opravy se vstupy nevyplatí. %s',
                    (string) $row['full_name'],
                    (int) $row['input_count'],
                    number_format(((int) $row['input_amount_minor']) / 100, 2, ',', ' '),
                    implode(', ', $reasons),
                    $alternatives === null
                        ? 'Patří-li vstupy k tomuto vztahu, potvrďte na kartě vztahu nástup (Potvrdit nástup), '
                            . 'případně opravte účinnost podmínek, a pak obnovte podklady běhu. Jsou-li zadané '
                            . 'omylem, v měsíčních vstupech je zrušte.'
                        : sprintf(
                            'Osoba má v období platný vztah %s: patří-li vstupy k němu, v měsíčních vstupech '
                                . 'je přesuňte (Upravit, Pracovní vztah), jsou-li zadané omylem, zrušte je. '
                                . 'Patří-li k tomuto vztahu, potvrďte na kartě nástup nebo opravte účinnost '
                                . 'podmínek. Pak obnovte podklady běhu.',
                            $alternatives,
                        ),
                ),
                $alternatives === null
                    ? "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms"
                    : '/payroll/components?tab=inputs&period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId,
            );
        }

        return $validations;
    }

    /**
     * Vztahy ukončené před začátkem období, které do běhu vstoupily jen kvůli
     * mzdovému vstupu za období.
     *
     * Pravidlo členství ({@see PayrollEmploymentLifecycleSql::payrollPeriodMembershipSql()})
     * pouští skončený vztah do běhu, má-li za období nezrušený vstup, protože
     * doplatek po skončení je legitimní. Bez potvrzeného odloženého příjmu je
     * to ale skoro vždy vstup zadaný na špatný vztah (dohoda z ledna s vstupem
     * za únor) a výpočet pak skončí obecnou výzvou k potvrzení odloženého
     * příjmu, ze které nebylo poznat, o který vstup jde. Kontrola proto jmenuje
     * měsíc vstupu, den konce a vede rovnou na vstupy vztahu.
     *
     * @param list<array<string,mixed>> $employments řádky {@see self::employmentRows()}
     * @param array<int,mixed> $deferredIncomes potvrzené odložené příjmy období po vztazích
     * @return list<PayrollRunValidation>
     */
    public static function inputsAfterEmploymentEndValidations(
        array $employments,
        array $deferredIncomes,
        string $periodStart,
    ): array {
        $validations = [];
        $period = substr($periodStart, 0, 7);
        foreach ($employments as $row) {
            $employmentId = (int) $row['employment_id'];
            $endDate = $row['end_date'] ?? null;
            if (!is_string($endDate) || $endDate >= $periodStart || isset($deferredIncomes[$employmentId])) {
                continue;
            }
            $end = new \DateTimeImmutable($endDate);
            $alternatives = self::validEmploymentsOfPerson(
                $employments,
                (int) ($row['employee_id'] ?? 0),
                $employmentId,
                $periodStart,
            );
            $validations[] = new PayrollRunValidation(
                'blocker',
                'input_after_employment_end',
                'employment',
                $employmentId,
                sprintf(
                    '%s: vstup za %s je na vztahu ukončeném %s. Jde-li o doplatek po skončení, '
                    . 'potvrďte na kartě vztahu odložený příjem; jinak vstup zrušte nebo ho %s.',
                    (string) ($row['full_name'] ?? ''),
                    substr($periodStart, 5, 2) . '/' . substr($periodStart, 0, 4),
                    $end->format('j. n. Y'),
                    $alternatives === null
                        ? 'zadejte na trvající vztah'
                        : 'přesuňte (Upravit, Pracovní vztah) na platný vztah téže osoby ' . $alternatives,
                ),
                '/payroll/components?tab=inputs&period=' . $period . '&employment=' . $employmentId,
            );
        }

        return $validations;
    }

    /**
     * Vztahy téže osoby, které v období platí: kam se dá přesunout vstup
     * zadaný na vztah mimo jeho trvání.
     *
     * @param list<array<string,mixed>> $employments řádky {@see self::employmentRows()}
     */
    public static function validEmploymentsOfPerson(
        array $employments,
        int $employeeId,
        int $excludeEmploymentId,
        string $periodStart,
    ): ?string {
        if ($employeeId <= 0) {
            return null;
        }
        $labels = [];
        foreach ($employments as $row) {
            $endDate = $row['end_date'] ?? null;
            if ((int) ($row['employee_id'] ?? 0) !== $employeeId
                || (int) ($row['employment_id'] ?? 0) === $excludeEmploymentId
                || (is_string($endDate) && $endDate !== '' && $endDate < $periodStart)
            ) {
                continue;
            }
            $start = $row['actual_start_date'] ?? $row['start_date'] ?? null;
            $relation = self::RELATION_LABELS[(string) ($row['relation_type'] ?? '')] ?? (string) ($row['relation_type'] ?? '');
            $code = trim((string) ($row['employment_code'] ?? ''));
            $labels[] = trim($relation . ($code === '' ? '' : ' ' . $code))
                . (is_string($start) && $start !== '' ? ' od ' . (new \DateTimeImmutable($start))->format('j. n. Y') : '')
                . (is_string($endDate) && $endDate !== '' ? ' do ' . (new \DateTimeImmutable($endDate))->format('j. n. Y') : '');
        }

        return $labels === [] ? null : implode(', ', $labels);
    }

    /** @return list<array<string,mixed>> */
    public function employmentRows(
        int $supplierId,
        string $periodStart,
        string $periodEnd,
        ?int $officeId,
    ): array {
        $officeSql = $officeId === null ? '1 = 1' : 'employment.office_id = ?';
        $stmt = $this->db->pdo()->prepare(
            'WITH effective_employment AS (
                    SELECT employment.*,
                           ' . PayrollEmploymentLifecycleSql::effectiveStatusAtPlaceholder() . '
                               AS effective_status
                      FROM payroll_employments employment
                     WHERE employment.supplier_id = ?
                 )
             SELECT employment.id AS employment_id,
                    employment.employee_id,
                    employment.office_id,
                    employment.code AS employment_code,
                    employment.relation_type,
                    employment.statutory_partner,
                    employment.effective_status AS employment_status,
                    employment.start_date,
                    employment.actual_start_date,
                    employment.end_date,
                    CASE WHEN term.remuneration_type = "hourly" THEN NULL
                         ELSE COALESCE(term.monthly_gross_minor, employment.monthly_gross_minor)
                    END AS monthly_gross_minor,
                    employee.full_name,
                    employee.birth_date AS employee_birth_date,
                    (SELECT regzel_profile.protected_labor_market
                       FROM payroll_regzel_employer_profiles regzel_profile
                      WHERE regzel_profile.supplier_id = employment.supplier_id)
                      AS employer_protected_labor_market,
                    employee.is_active AS employee_active,
                    profile.profile_status,
                    term.remuneration_type, term.hourly_rate_minor, term.remuneration_basis_kind, term.remuneration_basis,
                    term.id AS term_id,
                    term.row_version AS term_row_version,
                    term.effective_from,
                    term.effective_to,
                    term.weekly_hours,
                    term.workload_basis_points,
                    term.activity_code,
                    term.jmhz_relationship_detail_code,
                    term.work_place,
                    term.jmhz_workplace_municipality_code,
                    term.jmhz_workplace_country_code,
                    term.jmhz_workplace_address_point_code,
                    term.jmhz_workplace_street,
                    term.jmhz_workplace_house_number,
                    term.jmhz_workplace_orientation_number,
                    term.jmhz_workplace_postal_code,
                    term.jmhz_state_prosecutor,
                    term.jmhz_external_codebook_overlay_key,
                    term.jmhz_external_codebook_manifest_sha256,
                    term.jmhz_apz_contribution_status,
                    term.jmhz_apz_instrument_code,
                    term.jmhz_functional_benefits_status,
                    term.jmhz_temporary_assignment_status,
                    term.jmhz_assignment_user_kind,
                    term.jmhz_assignment_user_ico,
                    term.jmhz_assignment_user_country_code,
                    term.jmhz_assignment_user_foreign_id,
                    term.jmhz_assignment_user_name,
                    term.jmhz_orchard_discount_eligible,
                    term.jmhz_specific_legal_fact_applies,
                    term.jmhz_ozp_employment_support_applies,
                    term.jmhz_deep_mining_work_applies,
                    term.social_insurance_participation,
                    term.health_insurance_participation,
                    term.health_association_member,
                    term.tax_regime,
                    term.tax_declaration_signed,
                    term.is_primary AS term_is_primary,
                    term.risky_work,
                    term.social_employer_rate_category,
                    term.social_employer_rate_category_evidence,
                    term.jmhz_risk_categorization_code,
                    term.social_part_time_discount_reason,
                    term.social_part_time_discount_evidence,
                    term.social_part_time_discount_notified_on,
                    term.foreign_legislation_country_code,
                    term.a1_certificate_until,
                    average.id AS average_earning_id,
                    average.row_version AS average_earning_row_version,
                    average.applicable_year AS average_earning_year,
                    average.applicable_quarter AS average_earning_quarter,
                    average.revision_no AS average_earning_revision_no,
                    average.source_kind AS average_earning_source_kind,
                    average.average_hourly_minor,
                    average.support_status AS average_earning_support_status,
                    average.status AS average_earning_status,
                    average.ruleset_id AS average_earning_ruleset_id,
                    average.ruleset_hash AS average_earning_ruleset_hash,
                    HEX(average.input_hash) AS average_earning_input_hash,
                    risky_savings.id AS risky_savings_id,
                    risky_savings.period_start AS risky_savings_period_start,
                    risky_savings.revision_no AS risky_savings_revision_no,
                    risky_savings.risk_factor AS risky_savings_risk_factor,
                    risky_savings.work_category AS risky_savings_work_category,
                    risky_savings.qualifying_shift_eighths
                        AS risky_savings_qualifying_shift_eighths,
                    risky_savings.right_claimed_on
                        AS risky_savings_right_claimed_on,
                    risky_savings.employee_informed_on
                        AS risky_savings_employee_informed_on,
                    risky_savings.pension_company
                        AS risky_savings_pension_company,
                    risky_savings.institution_account_id
                        AS risky_savings_institution_account_id,
                    risky_savings.institution_account_row_version
                        AS risky_savings_institution_account_row_version,
                    risky_savings.institution_account_hash
                        AS risky_savings_institution_account_hash,
                    risky_savings.institution_account_masked
                        AS risky_savings_institution_account_masked,
                    risky_savings_account.row_version
                        AS risky_savings_current_account_row_version,
                    LOWER(HEX(risky_savings_account.bank_account_hash))
                        AS risky_savings_current_account_hash,
                    risky_savings.product_reference
                        AS risky_savings_product_reference,
                    risky_savings.variable_symbol
                        AS risky_savings_variable_symbol,
                    risky_savings.specific_symbol
                        AS risky_savings_specific_symbol,
                    risky_savings.payment_message
                        AS risky_savings_payment_message,
                    risky_savings.evidence_reference
                        AS risky_savings_evidence_reference,
                    risky_savings.status AS risky_savings_status,
                    risky_savings.row_version AS risky_savings_row_version,
                    risky_savings.approved_at AS risky_savings_approved_at,
                    risky_savings.approved_by AS risky_savings_approved_by,
                    termination.other_income_from AS severance_other_income_from,
                    termination.other_payer_applies_protected_amount
                        AS severance_other_payer_applies_protected_amount
               FROM effective_employment employment
               JOIN payroll_employees employee
                 ON employee.supplier_id = employment.supplier_id
                AND employee.id = employment.employee_id
               JOIN payroll_employee_profiles profile
                 ON profile.supplier_id = employment.supplier_id
                AND profile.employee_id = employment.employee_id
          LEFT JOIN payroll_employment_terms term
                 ON term.supplier_id = employment.supplier_id
                AND term.employment_id = employment.id
                AND term.effective_from <= LEAST(
                    ?,
                    COALESCE(employment.end_date, ?)
                )
                AND (
                    term.effective_to IS NULL
                    OR term.effective_to >= LEAST(
                        ?,
                        COALESCE(employment.end_date, ?)
                    )
                )
                AND term.id = (
                    SELECT selected.id
                      FROM payroll_employment_terms selected
                     WHERE selected.supplier_id = employment.supplier_id
                       AND selected.employment_id = employment.id
                       AND selected.effective_from <= LEAST(
                           ?,
                           COALESCE(employment.end_date, ?)
                       )
                       AND (
                           selected.effective_to IS NULL
                           OR selected.effective_to >= LEAST(
                               ?,
                               COALESCE(employment.end_date, ?)
                           )
                       )
                     ORDER BY selected.effective_from DESC, selected.id DESC
                     LIMIT 1
                )
          LEFT JOIN payroll_average_earning_snapshots average
                 ON average.supplier_id = employment.supplier_id
                AND average.employment_id = employment.id
                AND average.applicable_year = YEAR(?)
                AND average.applicable_quarter = QUARTER(?)
                AND average.status = "approved"
                AND average.id = (
                    SELECT selected_average.id
                      FROM payroll_average_earning_snapshots selected_average
                     WHERE selected_average.supplier_id = employment.supplier_id
                       AND selected_average.employment_id = employment.id
                       AND selected_average.applicable_year = YEAR(?)
                       AND selected_average.applicable_quarter = QUARTER(?)
                       AND selected_average.status = "approved"
                     ORDER BY selected_average.revision_no DESC,
                              selected_average.id DESC
                     LIMIT 1
                )
          LEFT JOIN payroll_risky_savings_evidence risky_savings
                 ON risky_savings.supplier_id = employment.supplier_id
                AND risky_savings.employment_id = employment.id
                AND risky_savings.period_start = ?
                AND risky_savings.revision_no = (
                    SELECT MAX(selected_risky_savings.revision_no)
                      FROM payroll_risky_savings_evidence selected_risky_savings
                     WHERE selected_risky_savings.supplier_id =
                           risky_savings.supplier_id
                       AND selected_risky_savings.employment_id =
                           risky_savings.employment_id
                       AND selected_risky_savings.period_start =
                           risky_savings.period_start
                )
          LEFT JOIN payroll_institution_accounts risky_savings_account
                 ON risky_savings_account.supplier_id =
                    risky_savings.supplier_id
                AND risky_savings_account.id =
                    risky_savings.institution_account_id
          LEFT JOIN payroll_employment_terminations termination
                 ON termination.supplier_id = employment.supplier_id
                AND termination.employment_id = employment.id
              WHERE ' . PayrollEmploymentLifecycleSql::payrollPeriodMembershipSql() . '
                AND ' . $officeSql . '
              ORDER BY employment.employee_id, employment.id'
        );
        $stmt->execute([
            $periodEnd,
            $supplierId,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodEnd,
            $periodStart,
            $periodStart,
            $periodStart,
            $periodStart,
            $periodStart,
            ...PayrollEmploymentLifecycleSql::payrollPeriodMembershipParams($periodStart, $periodEnd),
            ...($officeId === null ? [] : [$officeId]),
        ]);
        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Chybějící registrace OSOBY u ČSSZ a u zdravotní pojišťovny.
     *
     * Mezera se pozná ze DVOU nezávislých pramenů a hlásí se, jen když mlčí
     * oba: položka nástupního checklistu je pořád „nevyřízeno" **a** k vztahu
     * neexistuje evidovaná povinnost podání. Přihláška se totiž mohla podat
     * mimo aplikaci — pak ji obsluha odklikne v checklistu a varování zmizí.
     * Položku z doby před začátkem vedení mezd v MyÚčtu vyřídil předchozí
     * program ({@see PayrollPredecessorObligationScope}) a nehlásí se.
     *
     * Vztah, který položku checklistu vůbec nemá (převzatá legacy projekce,
     * data z doby před životním cyklem), se ZÁMĚRNĚ nehlásí. O takovém vztahu
     * aplikace neví, jestli přihláška existuje, a varovat „nevím" u každého
     * převzatého zaměstnance je přesně ten planý poplach, kvůli kterému si
     * účetní na hlášku zvykne a přestane ji číst.
     *
     * @param list<int> $employmentIds
     * @return array<int,array{social:bool,health:bool}>
     */
    private function personRegistrationGaps(
        int $supplierId,
        array $employmentIds,
    ): array {
        if ($employmentIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($employmentIds), '?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT employment.id AS employment_id,
                    EXISTS (
                      SELECT 1 FROM payroll_employment_checklist_items item
                       WHERE item.supplier_id = employment.supplier_id
                         AND item.employment_id = employment.id
                         AND item.phase = \'onboarding\'
                         AND item.item_key = \'social_jmhz_registration\'
                         AND item.status = \'pending\'
                         AND NOT ' . PayrollPredecessorObligationScope::sql('item') . '
                    ) AS social_pending,
                    EXISTS (
                      SELECT 1 FROM payroll_employment_checklist_items item
                       WHERE item.supplier_id = employment.supplier_id
                         AND item.employment_id = employment.id
                         AND item.phase = \'onboarding\'
                         AND item.item_key = \'health_insurance_registration\'
                         AND item.status = \'pending\'
                         AND NOT ' . PayrollPredecessorObligationScope::sql('item') . '
                    ) AS health_pending,
                    EXISTS (
                      SELECT 1 FROM payroll_obligations obligation
                       WHERE obligation.supplier_id = employment.supplier_id
                         AND obligation.source_event_type = ?
                         AND obligation.source_event_reference
                               = CONCAT(?, employment.id)
                         AND obligation.status <> \'cancelled\'
                    ) AS social_submitted,
                    EXISTS (
                      SELECT 1 FROM payroll_obligations obligation
                       WHERE obligation.supplier_id = employment.supplier_id
                         AND obligation.source_event_type
                               = \'payroll_health_notification\'
                         AND obligation.source_event_reference LIKE CONCAT(
                               \'payroll_health_notification:\',
                               employment.id,
                               \':employment_start:%\'
                             )
                         AND obligation.status <> \'cancelled\'
                    ) AS health_submitted
               FROM payroll_employments employment
              WHERE employment.supplier_id = ?
                AND employment.is_legacy_projection = 0
                AND employment.id IN (' . $placeholders . ')'
        );
        $statement->execute([
            PayrollRegistrationSubmissionService::SOURCE_EVENT_TYPE,
            PayrollRegistrationSubmissionService::EMPLOYMENT_REFERENCE_PREFIX,
            $supplierId,
            ...$employmentIds,
        ]);
        $gaps = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $gaps[(int) $row['employment_id']] = [
                'social' => (bool) $row['social_pending']
                    && !(bool) $row['social_submitted'],
                'health' => (bool) $row['health_pending']
                    && !(bool) $row['health_submitted'],
            ];
        }

        return $gaps;
    }

    /**
     * Varování o chybějící přihlášce osoby — vědomě VAROVÁNÍ s overridem,
     * ne blokátor. Přihláška se mohla podat mimo aplikaci a mzda se musí dát
     * spočítat i tak; jen ne mlčky.
     *
     * Registraci u ČSSZ (REGZEC) dluží od 2026 každá DPP a DPČ bez ohledu
     * na účast na pojištění (evidence zaměstnanců podle zákona č. 323/2025
     * Sb.). U ostatních vztahů rozhoduje ÚČAST NA POJIŠTĚNÍ: `included` se
     * hlásí vždy, `excluded` a `foreign` nikdy, `automatic` podle druhu vztahu
     * a sjednaného příjmu. Pravidlo drží
     * {@see PayrollExpectedParticipation::registrationExpected()}. Zdravotní pojištění má vlastní
     * pravidlo účasti ({@see PayrollExpectedHealthParticipation}) — totéž, ze
     * kterého vzniká oznámení pojišťovně: zaměstnání malého rozsahu a jednatel
     * s odměnou pod rozhodným příjmem jsou zaměstnanci pro ZP, i když pro ČSSZ ne.
     *
     * @param array<string,mixed> $row
     * @param array{social:bool,health:bool}|null $gap
     * @return list<PayrollRunValidation>
     */
    private function personRegistrationValidations(
        array $row,
        int $employmentId,
        int $employeeId,
        ?array $gap,
        string $periodEnd,
    ): array {
        if ($gap === null || (!$gap['social'] && !$gap['health'])) {
            return [];
        }
        if (in_array(
            (string) $row['employment_status'],
            ['no_show', 'archived'],
            true,
        )) {
            return [];
        }
        // Vztah, který v období ještě nezačal, přihlášku dlužit nemůže.
        $startedOn = $row['actual_start_date'] ?? $row['start_date'];
        if ($startedOn === null || (string) $startedOn > $periodEnd) {
            return [];
        }
        $relationType = (string) $row['relation_type'];
        $validations = [];
        if ($gap['social'] && $this->owesSocialRegistration(
            $row['social_insurance_participation'],
            $relationType,
            $row,
            $periodEnd,
        )) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'employment_social_registration_missing',
                'employment',
                $employmentId,
                sprintf(
                    '%s: Chybí registrace u ČSSZ. Podejte ji v Mzdy → Podání a hlášení. '
                    . 'U DPP a DPČ se registrace podává i bez účasti na pojištění. '
                    . 'Pokud jste ji podali jinde, na kartě pracovního vztahu označte „Registrace ČSSZ / JMHZ“ jako splněnou.',
                    (string) $row['full_name'],
                ),
                "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_checklist&field=social_jmhz_registration",
                $this->participatesInSocialInsurance(
                    $row['social_insurance_participation'],
                    $relationType,
                    $row,
                    $periodEnd,
                ),
            );
        }
        if ($gap['health'] && $this->participatesInHealthInsurance(
            $row['health_insurance_participation'],
            $relationType,
            $row,
            $periodEnd,
        )) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'employment_health_registration_missing',
                'employment',
                $employmentId,
                sprintf(
                    '%s: Chybí oznámení nástupu zdravotní pojišťovně. Podejte ho v Mzdy → Podání a hlášení → Zdravotní pojišťovny. '
                    . 'Pokud jste ho oznámili jinde, na kartě pracovního vztahu označte „Registrace zdravotní pojišťovny“ jako splněnou.',
                    (string) $row['full_name'],
                ),
                "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_checklist&field=health_insurance_registration",
                true,
            );
        }

        return $validations;
    }

    /**
     * Stejné pravidlo jako oznámení nástupu zdravotní pojišťovně:
     * {@see PayrollExpectedHealthParticipation}. Výsledek běhu se tu ještě
     * nezná, takže DPP mlčí a DPČ se hlásí jen podle sjednané odměny.
     *
     * @param array<string,mixed> $row
     */
    private function participatesInHealthInsurance(
        mixed $participation,
        string $relationType,
        array $row,
        string $periodEnd,
    ): bool {
        return PayrollExpectedHealthParticipation::expected(
            is_string($participation) ? $participation : null,
            $relationType,
            ($row['monthly_gross_minor'] ?? null) === null ? null : (int) $row['monthly_gross_minor'],
            PayrollExpectedHealthParticipation::dpcThreshold($this->rulesets, $periodEnd),
            associationMember: (int) ($row['health_association_member'] ?? 0) === 1,
            activityCode: is_string($row['activity_code'] ?? null) ? $row['activity_code'] : null,
        );
    }

    /**
     * Registrace u ČSSZ: {@see PayrollExpectedParticipation::registrationExpected()}.
     *
     * @param array<string,mixed> $row
     */
    private function owesSocialRegistration(
        mixed $participation,
        string $relationType,
        array $row,
        string $periodEnd,
    ): bool {
        return PayrollExpectedParticipation::registrationExpected(
            is_string($participation) ? $participation : null,
            $relationType,
            ($row['monthly_gross_minor'] ?? null) === null ? null : (int) $row['monthly_gross_minor'],
            PayrollExpectedParticipation::smallScaleThreshold($this->rulesets, $periodEnd),
            $periodEnd,
        );
    }

    /**
     * Dohoda bez účasti na pojištění registraci dluží také, ale výpočet ani
     * pojistné na ní nezávisí: varování ji připomene, schválení nezastaví.
     *
     * @param array<string,mixed> $row
     */
    private function participatesInSocialInsurance(
        mixed $participation,
        string $relationType,
        array $row,
        string $periodEnd,
    ): bool {
        return PayrollExpectedParticipation::expected(
            is_string($participation) ? $participation : null,
            $relationType,
            ($row['monthly_gross_minor'] ?? null) === null ? null : (int) $row['monthly_gross_minor'],
            PayrollExpectedParticipation::smallScaleThreshold($this->rulesets, $periodEnd),
        );
    }

    /**
     * Blokace hodin a doložení příplatků se opravují v panelu hodin Rychlého
     * měsíčního vstupu, ne v podmínkách vztahu.
     */
    public static function hourlyAverageMinimumLink(string $periodStart, int $employmentId): string
    {
        return PayrollHourlyAverageEarningLink::path(
            $employmentId,
            (int) substr($periodStart, 0, 4),
            intdiv((int) substr($periodStart, 5, 2) - 1, 3) + 1,
            $periodStart,
        );
    }

    /** @param array<string,mixed> $context */
    private static function hourlyBlockerLink(string $code, string $periodStart, int $employmentId, string $fallback, array $context = []): string
    {
        // Chybějící průměrný výdělek se zakládá v Absence a dovolená → Průměrný
        // výdělek; odkaz předvyplní vztah i čtvrtletí, za které průměr chybí.
        if ($code === 'hourly_average_earning_missing') {
            return PayrollHourlyAverageEarningLink::path(
                $employmentId,
                (int) ($context['applicable_year'] ?? substr($periodStart, 0, 4)),
                (int) ($context['applicable_quarter'] ?? (intdiv((int) substr($periodStart, 5, 2) - 1, 3) + 1)),
                $periodStart,
            );
        }
        return str_starts_with($code, 'hourly_time_')
            || in_array($code, ['hourly_premium_evidence_missing', 'hourly_premium_partition_missing'], true)
            ? '/payroll/quick-inputs?period=' . substr($periodStart, 0, 7) . '&employment=' . $employmentId . '&hours=1'
            : $fallback;
    }

    /** @param array<string,mixed> $data */
    public static function officeRegistrationHash(array $data): string
    {
        unset($data['sha256']);
        return hash('sha256', CanonicalJson::encode($data));
    }

    /** @return array<string,mixed>|null */
    private function officeRegistration(int $supplierId, int $officeId, string $onDate): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT version.id, version.effective_from, version.social_security_variable_symbol,
                    version.source_reference, office.code, office.name
               FROM payroll_office_registration_versions version
               JOIN payroll_offices office
                 ON office.supplier_id = version.supplier_id AND office.id = version.office_id
              WHERE version.supplier_id = ? AND version.office_id = ?
                AND version.effective_from <= ?
              ORDER BY version.effective_from DESC, version.id DESC LIMIT 1',
        );
        $statement->execute([$supplierId, $officeId, $onDate]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        $data = [
            'id' => (int) $row['id'],
            'effective_from' => (string) $row['effective_from'],
            'social_security_variable_symbol' => (string) $row['social_security_variable_symbol'],
            'source_reference' => (string) $row['source_reference'],
            'office_code' => (string) $row['code'],
            'office_name' => (string) $row['name'],
        ];
        $data['sha256'] = self::officeRegistrationHash($data);
        return $data;
    }

    /**
     * Věková podmínka důvodu slevy (§ 7a odst. 1 písm. a, d, g) pro tenhle
     * vztah a měsíc - viz {@see SocialPartTimeDiscountAgeCondition}.
     *
     * @param array<string,mixed> $row
     */
    private function discountAgeCondition(
        array $row,
        string $periodStart,
        string $periodEnd,
    ): string {
        $from = $row['actual_start_date'] ?? $row['start_date'] ?? null;
        $to = $row['end_date'] ?? null;
        $birthDate = $row['employee_birth_date'] ?? null;

        return SocialPartTimeDiscountAgeCondition::forMonth(
            $row['social_part_time_discount_reason'] ?? null,
            is_string($birthDate) && $birthDate !== '' ? $birthDate : null,
            $periodStart,
            $periodEnd,
            is_string($from) && $from !== '' ? $from : null,
            is_string($to) && $to !== '' ? $to : null,
        );
    }

    /**
     * Nálezy ke slevě zaměstnavatele podle § 7a. Jdou do VALIDACÍ, ne do
     * `$data` — kanonický snapshot a tím i `input_hash` proto zůstávají beze
     * změny a přepočet starší revize dá bit po bitu tentýž vstup jako předtím.
     *
     * Tři věci, o kterých se uživatel jinak nedozví:
     *
     * 1. **Chybějící přijatý záměr.** Sleva se bez něj podle § 7a odst. 5
     *    neuplatní. Ve výsledku běhu je to jen „nedoložený nárok"; odsud se
     *    dozví, KTERÉ podání chybí.
     * 2. **Přechodné pravidlo pro 01–03/2026.** Kontroly 164, 290 a 333 vážou
     *    slevu za tahle období na 30. 6. 2026. Evaluátor hranici z hotového
     *    XML nevyhodnotí, protože datum přijetí podání určuje ČSSZ.
     *
     * 3. **Neevidované poučení zaměstnance.** § 23d odst. 2 ukládá zaměstnavateli
     *    informovat zaměstnance písemně PŘED prvním uplatněním slevy; porušení
     *    je přestupek (§ 25d odst. 1 písm. j). Datum poučení je u záměru
     *    nepovinné, takže bez tohoto upozornění by chybějící poučení nikdo
     *    nezaznamenal. U záměru převzatého z předchozího programu se nehlásí:
     *    poučení tehdy evidoval ten program a MyÚčto o něm nemá co vědět.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed>|null $intent
     * @param array<string,mixed>|null $information `intent_from`,
     *     `employee_informed_on` a `predecessor_source` téhož záměru
     * @return list<PayrollRunValidation>
     */
    private function discountValidations(
        array $row,
        ?array $intent,
        int $employmentId,
        int $employeeId,
        string $periodStart,
        ?array $information = null,
    ): array {
        $reason = $row['social_part_time_discount_reason'] ?? 'none';
        if (!is_string($reason) || $reason === 'none') {
            return [];
        }
        $validations = [];
        if ($intent === null) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'part_time_discount_intent_missing',
                'employment',
                $employmentId,
                'Sleva na pojistném za kratší úvazek je zadaná, ale za období není doložený přijatý záměr (OZUSPOJ). Podle § 7a odst. 5 se bez něj sleva neuplatní.',
                '/payroll/submissions/discount_intents?period=' . substr($periodStart, 0, 7),
                false,
            );
        }
        if ($intent !== null && $information !== null
            && ($information['predecessor_source'] ?? null) === null
        ) {
            $informedOn = $information['employee_informed_on'] ?? null;
            $intentFrom = (string) ($information['intent_from'] ?? '');
            $firstMonthEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $intentFrom) === 1
                ? date('Y-m-t', (int) strtotime($intentFrom))
                : null;
            $missing = !is_string($informedOn) || $informedOn === '';
            if ($firstMonthEnd !== null
                && ($missing || (string) $informedOn > $firstMonthEnd)
            ) {
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'part_time_discount_employee_not_informed',
                    'employment',
                    $employmentId,
                    $missing
                        ? 'U záměru uplatňovat slevu na pojistném není zapsané písemné poučení zaměstnance. Zaměstnavatel ho musí informovat před prvním uplatněním slevy (§ 23d odst. 2 zákona č. 589/1992 Sb.), jinak se dopouští přestupku (§ 25d odst. 1 písm. j).'
                        : 'Zaměstnanec byl o uplatňování slevy na pojistném poučen až po prvním měsíci jejího uplatnění. Zaměstnavatel ho musí informovat písemně před prvním uplatněním slevy (§ 23d odst. 2 zákona č. 589/1992 Sb.).',
                    '/payroll/submissions/discount_intents?period=' . substr($periodStart, 0, 7),
                    false,
                );
            }
        }
        $ageCondition = $this->discountAgeCondition(
            $row,
            $periodStart,
            date('Y-m-t', (int) strtotime($periodStart)),
        );
        if ($ageCondition === SocialPartTimeDiscountAgeCondition::NOT_MET
            || $ageCondition === SocialPartTimeDiscountAgeCondition::UNKNOWN
        ) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'part_time_discount_age_condition',
                'employment',
                $employmentId,
                $ageCondition === SocialPartTimeDiscountAgeCondition::UNKNOWN
                    ? 'Důvod slevy na pojistném má věkovou hranici (§ 7a odst. 1 písm. a, d nebo g), ale zaměstnanec nemá vyplněné datum narození, takže ji nejde ověřit. Sleva se proto neuplatnila.'
                    : 'Zaměstnanec za tenhle měsíc nesplňuje věkovou podmínku zvoleného důvodu slevy na pojistném (§ 7a odst. 1 písm. a, d nebo g; podle § 7b odst. 4 musí platit po celou dobu zaměstnání v měsíci). Sleva se neuplatnila.',
                "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms&field=social_part_time_discount_reason",
                false,
            );
        }
        if ((new OzuspojClaimDeadlinePolicy())->isTransitionalQ12026($periodStart)) {
            $validations[] = new PayrollRunValidation(
                'warning',
                'part_time_discount_transitional_window',
                'employment',
                $employmentId,
                'Slevu na pojistném za leden až březen 2026 bylo nutné vykázat v měsíčním hlášení do 30. 6. 2026. Po tomhle dni ji ČSSZ neuzná (kontrola 333) a odečtené pojistné se stane dluhem podle § 7c odst. 3.',
                "/payroll/people?person={$employeeId}&employment={$employmentId}&panel=employment_terms&field=social_part_time_discount_reason",
                true,
            );
        }

        return $validations;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function averageEarningSnapshot(array $row): ?array
    {
        if ($row['average_earning_id'] === null) {
            return null;
        }

        return [
            'id' => (int) $row['average_earning_id'],
            'row_version' => (int) $row['average_earning_row_version'],
            'applicable_year' => (int) $row['average_earning_year'],
            'applicable_quarter' => (int) $row['average_earning_quarter'],
            'revision_no' => (int) $row['average_earning_revision_no'],
            'source_kind' => (string) $row['average_earning_source_kind'],
            'average_hourly_minor' => (int) $row['average_hourly_minor'],
            'support_status' => (string) $row['average_earning_support_status'],
            'status' => (string) $row['average_earning_status'],
            'ruleset_id' => (string) $row['average_earning_ruleset_id'],
            'ruleset_hash' => strtolower((string) $row['average_earning_ruleset_hash']),
            'input_hash' => strtolower((string) $row['average_earning_input_hash']),
        ];
    }

    /**
     * Doručený, ale nepřevedený exekuční případ zastaví schválení běhu.
     *
     * Srážet se má ode dne doručení plátci mzdy (§ 282 odst. 3 o. s. ř.), jenže
     * případ ve stavu `received` do výpočtu nevstupuje — evidence pohledávek
     * bere jen případy, které účetní převedla dál. Bez tohohle varování se
     * zaměstnanci vyplatila celá mzda a nikdo se to nedozvěděl.
     *
     * Je to varování s POVINNÝM potvrzením, ne blokátor: příkaz může přijít
     * den před výplatou, kdy podklady k ověření ještě nejsou, a běh se musí dát
     * vědomě dokončit s tím, že se srážka dorovná příští měsíc. Tiše už ale ne.
     * Do `$data` nevstupuje, takže `input_hash` se nemění.
     *
     * @param list<int> $employeeIds
     * @return list<PayrollRunValidation>
     */
    private function receivedEnforcementValidations(
        int $supplierId,
        array $employeeIds,
        string $paymentDate,
    ): array {
        if (!$this->enforcement instanceof PayrollEnforcementRepository || $employeeIds === []) {
            return [];
        }
        $validations = [];
        foreach ($this->enforcement->receivedCaseIdsForMany(
            $supplierId,
            $employeeIds,
            $paymentDate,
        ) as $employeeId => $caseIds) {
            foreach ($caseIds as $caseId) {
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'enforcement_case_received',
                    'employee',
                    $employeeId,
                    'Exekuční případ je zaevidovaný jako doručený, ale ještě se'
                    . ' nesráží. Srážet se má ode dne doručení plátci mzdy (§ 282'
                    . ' odst. 3 o. s. ř.) — doplňte a ověřte podklady a převeďte'
                    . ' případ do srážení, jinak se v tomto běhu nesrazí nic.',
                    "/payroll/enforcement?person={$employeeId}&case={$caseId}",
                    true,
                );
            }
        }

        return $validations;
    }

    /**
     * Běžné výživné s vyčerpanou evidovanou částkou zastaví schválení běhu.
     *
     * Běžné výživné je opětující se dávka: sráží se každý měsíc, dokud soud
     * výkon rozhodnutí nezastaví (§ 280 odst. 3 a § 290 odst. 2 o. s. ř.).
     * Evidence pohledávek ale vede u každé pohledávky jen jednu částku
     * a umořuje ji sraženými částkami, takže po jejím vyčerpání se na běžné
     * výživné v dalších měsících nesrazilo nic a nikdo se to nedozvěděl.
     * Plátce mzdy přitom oprávněnému za neprovedené srážky ručí (§ 292
     * o. s. ř.).
     *
         * Zda výživné trvá, nebo srážky skončily, z evidence poznat nejde, proto
     * se nic neodhaduje: varování s POVINNÝM potvrzením, stejně jako
     * u doručeného a nepřevedeného případu. Varování říká, co udělat: založit
     * na další měsíční dávku nový případ (do aktivního případu pohledávku
     * přidat nejde, čerpanou pohledávku nejde zvýšit a částka za víc měsíců
     * naráz by se srazila celá hned) a vyčerpaný případ označit za uhrazený,
     * čímž z evidence vypadne a varování skončí. Má-li příkaz vedle vyčerpané
     * dávky i dávku se zůstatkem, varování nevzniká. Za oddlužení se exekuce
     * neprovádí a souběh s přednostní pohledávkou řeší výpočet sám.
     * Do `$data` nevstupuje, takže `input_hash` se nemění.
     *
     * @param array<int,array<string,mixed>> $evidenceByEmployee
     * @param list<int> $employeeIds
     * @return list<PayrollRunValidation>
     */
    private static function exhaustedCurrentMaintenanceValidations(
        array $evidenceByEmployee,
        array $employeeIds,
    ): array {
        $validations = [];
        foreach ($employeeIds as $employeeId) {
            $evidence = $evidenceByEmployee[$employeeId] ?? null;
            if (!is_array($evidence)
                || (($evidence['insolvency']['mode'] ?? 'none') !== 'none')
            ) {
                continue;
            }
            // Po příkazech: další dávka přidaná k témuž příkazu varování
            // ukončí, vyčerpaná lednová dávka vedle ní už nevadí.
            $liveByOrder = [];
            foreach (is_array($evidence['claims'] ?? null) ? $evidence['claims'] : [] as $claim) {
                if (!is_array($claim)
                    || ($claim['category'] ?? null) !== 'current_maintenance'
                    || ($claim['legal_basis'] ?? null) !== 'statutory'
                    || ($claim['active'] ?? false) !== true
                ) {
                    continue;
                }
                $order = is_string($claim['enforcement_order_id'] ?? null) && trim($claim['enforcement_order_id']) !== ''
                    ? 'order:' . $claim['enforcement_order_id']
                    : 'claim:' . (string) ($claim['id'] ?? '');
                $liveByOrder[$order] = ($liveByOrder[$order] ?? false)
                    || (int) ($claim['outstanding_minor_units'] ?? 0) > 0;
            }
            if (in_array(false, $liveByOrder, true)) {
                $validations[] = new PayrollRunValidation(
                    'warning',
                    'enforcement_current_maintenance_exhausted',
                    'employee',
                    $employeeId,
                    'U běžného výživného je evidovaná částka vyčerpaná, v tomto běhu se na ně nesrazí'
                    . ' nic. Běžné výživné se sráží každý měsíc, dokud soud výkon rozhodnutí nezastaví'
                    . ' (§ 280 odst. 3 a § 290 odst. 2 o. s. ř.). Trvá-li, založte na další měsíční'
                    . ' dávku nový případ s pohledávkou „běžné výživné“ a aktivujte ho; do aktivního'
                    . ' případu pohledávku přidat ani zvýšit nejde. Částku za víc měsíců naráz'
                    . ' nezapisujte, srazila by se celá hned. Vyčerpaný případ po úhradě označte za'
                    . ' uhrazený.',
                    "/payroll/enforcement?person={$employeeId}",
                    true,
                );
            }
        }

        return $validations;
    }

    /**
     * Exekuční evidence celé zmrazené množiny osob v kanonickém tvaru.
     *
     * @param list<int> $employeeIds
     * @return array<int,array<string,mixed>>
     */
    private function enforcementEvidence(
        int $supplierId,
        array $employeeIds,
        string $period,
        string $paymentDate,
    ): array {
        $source = $this->enforcement;
        if ($source === null) {
            return [];
        }
        if ($source instanceof PayrollEnforcementRepository) {
            return array_map(
                static fn (EnforcementPersonMonthEvidence $evidence): array =>
                    $evidence->toCanonicalArray(),
                $source->evidenceForMany(
                    $supplierId,
                    $employeeIds,
                    $period,
                    $paymentDate,
                ),
            );
        }

        // Cizí implementace rozhraní (testovací dvojníci) dávkové rozhraní nemají.
        $result = [];
        foreach ($employeeIds as $employeeId) {
            $result[$employeeId] = $source->evidenceFor(
                $supplierId,
                $employeeId,
                $period,
                $paymentDate,
            )->toCanonicalArray();
        }

        return $result;
    }

    /**
     * Zákonné roční kumulace celé zmrazené množiny osob.
     *
     * Osoba bez doloženého opening balance chybí ve výsledku dávkového dotazu —
     * a dostane tady tutéž hlášku `unverified`, jakou dřív vyrobila zachycená
     * PayrollStatutoryAccumulatorUnavailableException.
     *
     * @param list<int> $employeeIds
     * @return array<int,array<string,mixed>>
     */
    private function statutoryAccumulatorStates(
        int $supplierId,
        array $employeeIds,
        int $year,
        string $periodStart,
    ): array {
        $unverified = [
            'status' => 'unverified',
            'issue_code' => 'annual_accumulator_missing',
            'state' => null,
        ];
        /*
         * Zdravotní pojištění je ve snímku, ale NENÍ podmínkou výpočtu: nemá
         * roční strop ani roční slevu, takže z jeho kumulace do měsíce nic
         * nevstupuje. Assembler ho proto nečte a osoba bez openingu ZP na něm
         * běh neshodí — jinak by chybějící počáteční stav ZP zablokoval každou
         * firmu, která mzdy vedla už před jeho zavedením.
         */
        $kinds = ['social_insurance', 'health_insurance', 'income_tax'];
        // Všechny druhy kumulace jednou dávkou: druh se liší jedinou hodnotou ve
        // WHERE, takže volání po jednom platilo tytéž tři dotazy znovu.
        $states = $this->statutoryAccumulators?->statesBeforePeriodByKind(
            $supplierId,
            $employeeIds,
            $year,
            $periodStart,
            $kinds,
        ) ?? array_fill_keys($kinds, []);

        $result = [];
        foreach ($employeeIds as $employeeId) {
            $snapshot = [
                'schema_version' => 'payroll-person-statutory-accumulators.v1',
            ];
            foreach ($states as $calculationKind => $byEmployee) {
                $state = $byEmployee[$employeeId] ?? null;
                $snapshot[$calculationKind] = $state === null
                    ? $unverified
                    : [
                        'status' => 'verified',
                        'issue_code' => null,
                        'state' => $state,
                    ];
            }
            $result[$employeeId] = $snapshot;
        }

        return $result;
    }

    /**
     * @return array{
     *   name:string,
     *   identification_number:string,
     *   accounting_accounts:array<string,string>,
     *   posting_granularity?:'employee'
     * }
     */
    private function employerSnapshot(int $supplierId, string $periodEnd): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT COALESCE(NULLIF(display_name, ""), company_name) AS name, ic
               FROM supplier
              WHERE id = ?'
        );
        $statement->execute([$supplierId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)
            || !is_string($row['name'] ?? null)
            || trim($row['name']) === ''
            || !is_string($row['ic'] ?? null)
            || trim($row['ic']) === ''
        ) {
            throw new PayrollRunSnapshotFixableException(
                'employer_identity_incomplete',
                'Firma nemá úplnou identitu zaměstnavatele pro výplatní pásky: chybí '
                    . 'název firmy nebo IČO. Doplňte je v Nastavení firmy a kontrolu spusťte znovu.',
                '/admin/settings',
            );
        }
        $settings = ($this->employerSettings
            ?? new PayrollEmployerSettingsRepository($this->db))
            ->get($supplierId, $periodEnd);
        $accounts = $settings['accounts'] ?? null;
        if (!is_array($accounts) || array_is_list($accounts)) {
            throw new PayrollRunSnapshotFixableException(
                'employer_accounts_incomplete',
                'Firma nemá úplné účetní předkontace pro výplatní pásky. Otevřete Mzdy → '
                    . 'Nastavení mezd → Automatické účtování, předkontace doplňte a uložte.',
                '/payroll/settings?tab=accounting',
            );
        }
        $accountSnapshot = [];
        foreach ($accounts as $key => $account) {
            // Nenastavená nepovinná předkontace se do snapshotu nezmrazí —
            // zaúčtování ji pak nevidí a účtuje přesně jako dřív (viz
            // PayrollAccountingDefaults::NULLABLE_ACCOUNTS a SNAPSHOT_GATED_ACCOUNTS).
            if (is_string($key) && $account === ''
                && PayrollAccountingDefaults::isNullable($key)
            ) {
                continue;
            }
            if (!is_string($key)
                || !is_string($account)
                || preg_match('/^[0-9]{3}[.A-Z0-9]{0,13}$/D', $account) !== 1
            ) {
                throw new PayrollRunSnapshotFixableException(
                    'employer_accounts_invalid',
                    sprintf(
                        'Firma nemá platné účetní předkontace pro výplatní pásky: %s není '
                            . 'platné číslo účtu. Otevřete Mzdy → Nastavení mezd → Automatické '
                            . 'účtování a předkontaci opravte.',
                        is_string($account) && $account !== '' ? '„' . $account . '“' : 'jedna z nich',
                    ),
                    '/payroll/settings?tab=accounting',
                );
            }
            $accountSnapshot[$key] = $account;
        }
        ksort($accountSnapshot, SORT_STRING);

        $employer = [
            'name' => trim($row['name']),
            'identification_number' => trim($row['ic']),
            'accounting_accounts' => $accountSnapshot,
        ];
        // Zaúčtování po zaměstnancích se zmrazí jen tam, kde ho firma zvolila;
        // ostatním zůstává snímek i otisk vstupu beze změny.
        if (($settings['posting_granularity'] ?? 'summary') === 'employee') {
            $employer['posting_granularity'] = 'employee';
        }

        return $employer;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function timeMonth(array $row): array
    {
        $summary = null;
        if ($row['summary_id'] !== null) {
            if (!hash_equals(
                (string) $row['stored_spec_manifest_sha256'],
                (string) $row['spec_manifest_sha256'],
            )) {
                throw new \DomainException('Pracovní souhrn JMHZ odkazuje na jiný balík specifikace.');
            }
            $provenance = json_decode(
                (string) $row['provenance_json'],
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            if (!is_array($provenance)) {
                throw new \DomainException('Provenance pracovního souhrnu JMHZ je neplatná.');
            }
            $values = [
                'standard_fund_millihours' => (int) $row['standard_fund_millihours'],
                'agreed_fund_millihours' => (int) $row['agreed_fund_millihours'],
                'weekly_work_centihours' => (int) $row['weekly_work_centihours'],
                'evidence_days' => (int) $row['evidence_days'],
                'worked_millihours' => (int) $row['worked_millihours'],
            ];
            $derivationVersion = (string) $row['derivation_version'];
            $conditionalBlocksConfirmed = (int) $row['conditional_blocks_confirmed'] === 1;
            $interactions = null;
            /*
             * v3 nese navíc hodiny nepřítomností bez atributu hlášení, v4 k nim
             * ještě rozpad odpracované doby na dny a přesčas. Verze se
             * NESLUČUJÍ: obsahový otisk se počítá z kanonického JSONu hodnot,
             * takže dřív zmrazený v2 souhrn musí i dál vydat přesně tentýž
             * výčet klíčů, jaký měl při schválení.
             */
            $conditionalVersions = PayrollJmhzWorkMonthSummaryBuilder::CONDITIONAL_VERSIONS;
            if (in_array(
                $derivationVersion,
                PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_WORKED_BREAKDOWN,
                true,
            )) {
                // Dny jsou u v4 a v5 vždy vyplněné (CHECK), u v6 ze souhrnu
                // importu smí být NEUVEDENÉ; přesčas smí chybět u všech.
                $values['worked_days'] = $row['worked_days'] === null ? null : (int) $row['worked_days'];
                $values['overtime_millihours'] = $row['overtime_millihours'] === null
                    ? null
                    : (int) $row['overtime_millihours'];
            }
            if (in_array($derivationVersion, $conditionalVersions, true)) {
                if (!$conditionalBlocksConfirmed
                    || !in_array($row['unworked_hours_occurred'], [0, 1, '0', '1'], true)
                    || !in_array($row['work_obstacles_occurred'], [0, 1, '0', '1'], true)
                ) {
                    throw new \DomainException(
                        'Podmíněné bloky pracovního souhrnu JMHZ nejsou potvrzené.',
                    );
                }
                $conditionalFields = [
                    'unworked_total_millihours',
                    'unworked_paid_millihours',
                    'dpn_without_employer_compensation_millihours',
                    'dpn_with_employer_compensation_millihours',
                    'vacation_millihours',
                    'care_millihours',
                    'employee_obstacle_paid_millihours',
                    'employer_obstacle_millihours',
                ];
                if (in_array(
                    $derivationVersion,
                    PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_LOCAL_EVIDENCE,
                    true,
                )) {
                    $conditionalFields = array_merge(
                        $conditionalFields,
                        PayrollJmhzWorkMonthSummaryBuilder::localEvidenceFields(),
                    );
                }
                if (in_array(
                    $derivationVersion,
                    PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_COMPENSATORY_TIME_OFF,
                    true,
                )) {
                    $conditionalFields = array_merge(
                        $conditionalFields,
                        PayrollJmhzWorkMonthSummaryBuilder::compensatoryTimeOffFields(),
                    );
                }
                if (in_array(
                    $derivationVersion,
                    PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_HOLIDAYS,
                    true,
                )) {
                    $conditionalFields = array_merge(
                        $conditionalFields,
                        PayrollJmhzWorkMonthSummaryBuilder::holidayFields(),
                    );
                }
                if (in_array(
                    $derivationVersion,
                    PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_UNPAID_HOLIDAYS,
                    true,
                )) {
                    $conditionalFields = array_merge(
                        $conditionalFields,
                        PayrollJmhzWorkMonthSummaryBuilder::unpaidHolidayFields(),
                    );
                }
                if (in_array($derivationVersion, PayrollJmhzWorkMonthSummaryBuilder::VERSIONS_WITH_HOLIDAY_TIME_OFF, true)) {
                    $conditionalFields = array_merge($conditionalFields, PayrollJmhzWorkMonthSummaryBuilder::holidayTimeOffFields());
                }
                foreach ($conditionalFields as $field) {
                    $values[$field] = $row[$field] === null ? null : (int) $row[$field];
                }
                $interactions = [
                    'IN07' => (int) $row['unworked_hours_occurred'] === 1,
                    'IN08' => (int) $row['work_obstacles_occurred'] === 1,
                ];
            } elseif ($derivationVersion !== 'jmhz-work-month-core.v1') {
                throw new \DomainException('Verze pracovního souhrnu JMHZ není podporovaná.');
            }
            $sourceJson = (string) $row['source_snapshot_json'];
            $sourceHash = (string) $row['source_snapshot_sha256'];
            if (!hash_equals($sourceHash, hash('sha256', $sourceJson))) {
                throw new \DomainException('Zdrojový hash pracovního souhrnu JMHZ nesouhlasí.');
            }
            $summaryPayload = [
                'derivation_version' => $derivationVersion,
                'specification' => [
                    'package_key' => (string) $row['spec_package_key'],
                    'spec_manifest_sha256' => (string) $row['spec_manifest_sha256'],
                    'scenario_catalog_key' => (string) $row['scenario_catalog_key'],
                    'scenario_manifest_sha256' => (string) $row['scenario_manifest_sha256'],
                ],
                'source_snapshot_sha256' => $sourceHash,
            ];
            if (in_array($derivationVersion, $conditionalVersions, true)) {
                $summaryPayload['specification']['control_catalog_key'] =
                    (string) $row['control_catalog_key'];
                $summaryPayload['specification']['control_manifest_sha256'] =
                    (string) $row['control_manifest_sha256'];
                $summaryPayload['conditional_blocks_confirmed'] = true;
                $summaryPayload['interactions'] = $interactions;
            }
            $summaryPayload['values'] = $values;
            $summaryPayload['provenance'] = $provenance;
            $summaryPayload['confirmation_note'] = (string) $row['confirmation_note'];
            $summaryHash = (string) $row['summary_sha256'];
            if (!hash_equals(
                $summaryHash,
                hash('sha256', CanonicalJson::encode($summaryPayload)),
            )) {
                throw new \DomainException('Obsahový hash pracovního souhrnu JMHZ nesouhlasí.');
            }
            $summary = $summaryPayload + [
                'id' => (int) $row['summary_id'],
                'time_month_revision_no' => (int) $row['revision_no'],
                'source_snapshot_json' => $sourceJson,
                'summary_sha256' => $summaryHash,
            ];
        }
        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'revision_no' => (int) $row['revision_no'],
            'row_version' => (int) $row['row_version'],
            'approved_at' => $row['approved_at'],
            'jmhz_work_summary_status' => $summary === null
                ? 'unverified'
                : (in_array(
                    (string) $summary['derivation_version'],
                    PayrollJmhzWorkMonthSummaryBuilder::CONDITIONAL_VERSIONS,
                    true,
                )
                    ? 'frozen_work_summary'
                    : 'frozen_core'),
            'jmhz_work_summary' => $summary,
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function inputs(array $rows, array $hourlyClaims = []): array
    {
        $result = [];
        foreach ($rows as $row) {
            $component = json_decode(
                (string) $row['component_snapshot_json'],
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            if (!is_array($component)) {
                throw new \UnexpectedValueException('Snapshot mzdové složky není objekt.');
            }
            $entry = [
                'id' => (int) $row['id'],
                'amount_minor' => (int) $row['amount_minor'],
                'quantity_milliunits' => $row['quantity_milliunits'] === null
                    ? null
                    : (int) $row['quantity_milliunits'],
                'source_kind' => (string) $row['source_kind'],
                'source_period_start' => $row['source_period_start'],
                'component_snapshot_hash' =>
                    strtolower((string) $row['component_snapshot_hash']),
                'component' => $component,
                ...(!isset($hourlyClaims[(int) $row['id']]) ? [] : ['hourly_calculation' => $hourlyClaims[(int) $row['id']]]),
            ];
            // Rozpad zákonného koše osvobození (§ 6 odst. 9 ZDP) zmrazený při
            // schválení vstupu. Revize spočtené před migrací 1480 klíče nemají —
            // čtou se proto jako „vstup do koše nepatří" a přepočítají se stejně
            // jako dřív.
            if (($row['benefit_basket'] ?? null) !== null) {
                $entry['benefit_basket'] = (string) $row['benefit_basket'];
                $entry['benefit_exempt_minor'] = (int) $row['benefit_exempt_minor'];
                $entry['benefit_taxable_minor'] = (int) $row['benefit_taxable_minor'];
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{dimensions:list<array<string,mixed>>,dimension_segments?:list<array{days:int,dimensions:list<array<string,mixed>>}>}
     */
    private function dimensionSnapshot(
        array $rows,
        int $employmentId,
        string $start,
        string $end,
        string $periodStart,
    ): array {
        if ($rows === []) {
            return ['dimensions' => []];
        }
        if ($start > $end) {
            $start = $end = $periodStart;
        }

        $endExclusive = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        $boundaries = [$start => true, $endExclusive => true];
        foreach ($rows as $row) {
            if ($row['effective_from'] > $start && $row['effective_from'] <= $end) {
                $boundaries[$row['effective_from']] = true;
            }
            if ($row['effective_to'] >= $start && $row['effective_to'] < $end) {
                $next = (new \DateTimeImmutable($row['effective_to']))->modify('+1 day')->format('Y-m-d');
                $boundaries[$next] = true;
            }
        }
        $dates = array_keys($boundaries);
        sort($dates, SORT_STRING);
        $segments = [];
        for ($i = 0, $limit = count($dates) - 1; $i < $limit; $i++) {
            $date = $dates[$i];
            $dimensions = $this->dimensions(array_values(array_filter(
                $rows,
                static fn (array $row): bool => $row['effective_from'] <= $date && $row['effective_to'] >= $date,
            )), $employmentId);
            $days = (int) (new \DateTimeImmutable($date))->diff(new \DateTimeImmutable($dates[$i + 1]))->days;
            $last = array_key_last($segments);
            if ($last !== null && $segments[$last]['dimensions'] === $dimensions) {
                $segments[$last]['days'] += $days;
            } else {
                $segments[] = ['days' => $days, 'dimensions' => $dimensions];
            }
        }

        return ['dimensions' => $segments[0]['dimensions']]
            + (count($segments) === 1 ? [] : ['dimension_segments' => $segments]);
    }

    /**
     * Dimenze pracovního vztahu zmrazené do snapshotu.
     *
     * Nesou `default_account_code`, tedy nákladový účet hrubé mzdy pro dané
     * středisko/zakázku/činnost. Uživatel ho v číselníku dimenzí nastavoval už od
     * migrace 1307, ale zaúčtování ho nikdy nečetlo — nastavení bylo tiše k ničemu.
     *
     * Do snapshotu patří proto, že zaúčtování běží nad zmrazenými daty: kdyby se
     * dimenze dohledávaly až při účtování, přeúčtování starší revize by použilo
     * dnešní přiřazení střediska a vyrobilo jiné zaúčtování než původní. Starší
     * revize klíč `dimensions` nemají vůbec a
     * {@see \MyInvoice\Service\Payroll\Posting\PayrollPostingLineBuilder} to čte jako
     * „žádná dimenze“ — účtují se tedy dál přesně tak, jak se účtovaly.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function dimensions(array $rows, int $employmentId = 0): array
    {
        $result = [];
        /** @var array<string,array{count:int,total:int}> $shares typ → součet podílů */
        $shares = [];
        foreach ($rows as $row) {
            $account = $row['default_account_code'];
            $dimension = [
                'type' => (string) $row['dimension_type'],
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'default_account_code' => $account === null ? null : (string) $account,
            ];
            // Podíl a vazba na firemní dimenzi vstupují jen tam, kde jsou
            // nastavené. Vztah se 100 % a bez vazby tak má otisk shodný
            // s dosavadním snapshotem a zaúčtuje se bajtově stejně.
            $shareBp = self::shareBasisPoints($row['share_percent'] ?? null, $employmentId, $dimension['code']);
            if ($shareBp !== 10_000) {
                $dimension['share_bp'] = $shareBp;
            }
            $typeId = $row['company_dimension_type_id'] ?? null;
            $valueId = $row['company_dimension_value_id'] ?? null;
            if ($typeId !== null && $valueId !== null) {
                $dimension['dimension_type_id'] = (int) $typeId;
                $dimension['dimension_value_id'] = (int) $valueId;
            }
            $shares[$dimension['type']] ??= ['count' => 0, 'total' => 0];
            $shares[$dimension['type']]['count']++;
            $shares[$dimension['type']]['total'] += $shareBp;
            $result[] = $dimension;
        }
        // Rozpad, ze kterého k začátku období vypadla část (deaktivovaná nebo
        // neúčinná dimenze), se nesmí zmrazit: účetní můstek by ho odmítl až po
        // schválení běhu. Zastaví se tady, kdy se dá ještě opravit.
        foreach ($shares as $type => $share) {
            if ($share['total'] !== 10_000) {
                throw new PayrollRunSnapshotFixableException(
                    'employment_dimension_split_invalid',
                    sprintf(
                        'Procentní rozpad mzdových dimenzí typu %s u pracovního vztahu %d dává k začátku '
                        . 'období %s %% místo 100 %%. Upravte rozpad na kartě pracovního vztahu.',
                        $type,
                        $employmentId,
                        number_format($share['total'] / 100, 2, ',', ' '),
                    ),
                    self::dimensionSplitPath($employmentId),
                );
            }
        }
        return $result;
    }

    /**
     * Podíl v setinách procenta (10 000 = 100 %); chybějící sloupec = 100 %.
     *
     * Neplatný podíl opraví účetní v rozpadu na kartě vztahu, proto je to
     * opravitelný nález s odkazem, ne interní chyba (dřív končil jako 500).
     */
    private static function shareBasisPoints(mixed $share, int $employmentId = 0, string $dimensionCode = ''): int
    {
        if ($share === null) {
            return 10_000;
        }
        $text = is_string($share) ? $share : (string) $share;
        $bp = preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $text, $match) === 1
            ? (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0')
            : null;
        if ($bp === null || $bp <= 0 || $bp > 10_000) {
            throw new PayrollRunSnapshotFixableException(
                'employment_dimension_share_invalid',
                sprintf(
                    'Podíl %s %% u mzdové dimenze %s pracovního vztahu %d %s. Na kartě pracovního '
                        . 'vztahu v rozpadu dimenzí zadejte podíl větší než 0 a nejvýš 100 %% '
                        . 's nejvýš dvěma desetinnými místy.',
                    $text,
                    $dimensionCode !== '' ? $dimensionCode : '(bez kódu)',
                    $employmentId,
                    $bp === null ? 'není platné procento' : 'je mimo rozsah 0–100 %',
                ),
                self::dimensionSplitPath($employmentId),
            );
        }

        return $bp;
    }

    private static function dimensionSplitPath(int $employmentId): string
    {
        return $employmentId > 0
            ? '/payroll/people?' . http_build_query(['employment' => $employmentId, 'panel' => 'employment_terms'])
            : '/payroll/people';
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function absences(array $rows): array
    {
        return array_map(
            /*
             * Dny porodu nese jen PPM, protože jen z nich evidenční list
             * odvozuje předporodní část (10359). U ostatních druhů by klíče
             * byly vždy null a jen by přepsaly otisk každého zmrazeného vstupu.
             */
            static fn (array $row): array => [
                ...(($row['absence_type'] ?? null) === 'ppm' ? [
                    'expected_childbirth_date' => $row['expected_childbirth_date'] ?? null,
                    'childbirth_date' => $row['childbirth_date'] ?? null,
                ] : []),
                /*
                 * Nemoc nese okno náhrady mzdy a potvrzení nároku na nemocenské
                 * ze schváleného výpočtu náhrady; bez výpočtu klíče chybí
                 * a vyloučené dny § 18 odst. 7 se nerozhodnou. Ošetřování nese
                 * příznak osamělého zaměstnance (podpůrčí doba 16 dnů). Jen
                 * u těchto druhů, stejně jako dny porodu, ať se nemění otisk
                 * ostatních.
                 */
                ...(in_array($row['absence_type'] ?? null, ['dpn', 'quarantine'], true)
                    && ($row['compensation_window_from'] ?? null) !== null ? [
                        'compensation_window_from' => (string) $row['compensation_window_from'],
                        'compensation_window_to' => (string) $row['compensation_window_to'],
                        'insurance_eligibility_confirmed' => (int) $row['insurance_eligibility_confirmed'] === 1,
                    ] : []),
                ...(($row['absence_type'] ?? null) === 'ocr' ? [
                    'lone_carer' => (int) ($row['lone_carer'] ?? 0) === 1,
                ] : []),
                /*
                 * Placená překážka nese druh a sazbu náhrady: z nich běh pozná,
                 * že vyměřovací základ snížila překážka na straně zaměstnavatele,
                 * a doplatek do minima ZP pak hradí zaměstnavatel (§ 3 odst. 10
                 * zákona č. 592/1992 Sb.). Jen u překážky s druhem, ať se nemění
                 * otisk ostatních ani starších překážek.
                 */
                ...(($row['obstacle_kind'] ?? null) !== null ? [
                    'obstacle_kind' => (string) $row['obstacle_kind'],
                    'compensation_rate_basis_points' => (int) $row['compensation_rate_basis_points'],
                ] : []),
                'id' => (int) $row['id'],
                'absence_type' => (string) $row['absence_type'],
                'date_from' => (string) $row['date_from'],
                'date_to' => (string) $row['date_to'],
                'partial_first_minutes' => $row['partial_first_minutes'] === null
                    ? null
                    : (int) $row['partial_first_minutes'],
                'partial_last_minutes' => $row['partial_last_minutes'] === null
                    ? null
                    : (int) $row['partial_last_minutes'],
                'timezone_name' => (string) $row['timezone_name'],
                'compensation_policy' => (string) $row['compensation_policy'],
                'average_snapshot_id' => $row['average_snapshot_id'] === null
                    ? null
                    : (int) $row['average_snapshot_id'],
                'decided_at' => $row['decided_at'],
            ],
            array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === 'approved')),
        );
    }

    /** @param list<array<string,mixed>> $rows @return list<array{id:int,row_version:int}> */
    private function cancelledAbsenceVersions(array $rows): array
    {
        $versions = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'cancelled') {
                $versions[] = ['id' => (int) $row['id'], 'row_version' => (int) $row['row_version']];
            }
        }
        return $versions;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function deductionAgreements(array $rows): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'agreement_reference' => (string) $row['agreement_reference'],
                'title' => (string) $row['title'],
                'deduction_kind' => (string) $row['deduction_kind'],
                'priority_no' => (int) $row['priority_no'],
                'requested_minor' => (int) $row['requested_minor'],
                'total_limit_minor' => $row['total_limit_minor'] === null
                    ? null
                    : (int) $row['total_limit_minor'],
                'withheld_total_minor' => (int) $row['withheld_total_minor'],
                // Část limitu sražená předchozím mzdovým programem (mimo ledger).
                'taken_over_withheld_minor' => (int) ($row['taken_over_withheld_minor'] ?? 0),
                'valid_from' => (string) $row['valid_from'],
                'valid_to' => $row['valid_to'],
                // Den doručení dohody plátci mzdy (§ 2045 odst. 2 OZ). Ve
                // zmrazeném snímku je proto, že z něj plyne POŘADÍ dohody vůči
                // exekucím podle § 280 odst. 5 o. s. ř. — bez něj by se běh
                // nedal přepočítat na tentýž rozvrh. `null` = legacy dohoda
                // zaevidovaná dřív, než se datum ukládalo.
                'delivered_on' => $row['delivered_on'] ?? null,
                'row_version' => (int) $row['row_version'],
                // Srážka ze zákona (§ 147 odst. 1 písm. c) až e) ZP), ne dohoda.
                // Jen tam, kde to platí — snímky dohod zůstávají bajtově stejné.
                ...((($row['legal_basis'] ?? 'agreement') === 'agreement')
                    ? []
                    : ['legal_basis' => (string) $row['legal_basis']]),
                // Věřitel a zařazení srážky pro JMHZ 10349 až 10353 (IN24/IN28).
                // Jen u rozhodnuté dohody, nerozhodnuté a starší snímky zůstávají
                // bajtově stejné; nerozhodnutou pozná JmhzOrdinaryEvidenceBuilder.
                ...(($row['creditor_is_employer'] ?? null) === null ? [] : [
                    'creditor_is_employer' => (int) $row['creditor_is_employer'] === 1,
                    ...(($row['jmhz_target'] ?? null) === null
                        ? []
                        : ['jmhz_target' => (string) $row['jmhz_target']]),
                ]),
            ],
            $rows,
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function payoutRules(array $rows): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'allocation_reference' => (string) $row['allocation_reference'],
                'destination_kind' => (string) $row['destination_kind'],
                'destination_reference' => $row['destination_reference'],
                'allocation_kind' => (string) $row['allocation_kind'],
                'amount_minor' => $row['amount_minor'] === null
                    ? null
                    : (int) $row['amount_minor'],
                'basis_points' => $row['basis_points'] === null
                    ? null
                    : (int) $row['basis_points'],
                'priority_no' => (int) $row['priority_no'],
                'row_version' => (int) $row['row_version'],
            ],
            $rows,
        );
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function payoutAccounts(array $rows): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
                'bank_account_hash' => (string) $row['bank_account_hash'],
                'bank_account_masked' => (string) $row['bank_account_masked'],
                'allocation_basis_points' =>
                    (int) $row['allocation_basis_points'],
                'effective_from' => (string) $row['effective_from'],
                'effective_to' => $row['effective_to'],
                'row_version' => (int) $row['row_version'],
                'verification_source' => $row['verification_source'],
                'verified_on' => $row['verified_on'],
                'verified_by' => $row['verified_by'] === null
                    ? null
                    : (int) $row['verified_by'],
            ],
            $rows,
        );
    }
}
