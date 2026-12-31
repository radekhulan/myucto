<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

use DateTimeImmutable;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollAnnualSettlementRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorRepository;
use MyInvoice\Repository\Payroll\PayrollStatutoryAccumulatorUnavailableException;
use MyInvoice\Service\Payroll\Document\AnnualSettlementPdfRenderer;
use MyInvoice\Service\Payroll\Document\AnnualSettlementSnapshotBuilder;
use MyInvoice\Service\Payroll\Document\PayrollDocumentService;
use MyInvoice\Service\Payroll\IncomeTax\ExternalEmployerTaxCertificate;
use MyInvoice\Service\Payroll\IncomeTax\TaxCreditKind;
use MyInvoice\Service\Payroll\IncomeTax\TaxDeclarationStatus;
use MyInvoice\Service\Payroll\IncomeTax\TaxEvidenceStatus;
use MyInvoice\Service\Payroll\Migration\PayrollEmploymentMonths;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverCoverage;
use MyInvoice\Service\Payroll\Migration\PayrollTakeoverTaxEvidence;
use MyInvoice\Service\Payroll\PayrollChildReference;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetYearCoverage;

/**
 * Roční zúčtování záloh a daňového zvýhodnění — § 38ch ZDP.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Dvě operace, schválně oddělené
 * ─────────────────────────────────────────────────────────────────────────────
 *  - `preview()` posoudí podmínky a spočítá výsledek, ale NIC neuloží. Je to
 *    to, co uživatel vidí, než se rozhodne. Smí se volat kolikrát chce.
 *  - `settle()` udělá totéž a výsledek zmrazí do dokladu. Je idempotentní:
 *    druhé spuštění vrátí ten původní výsledek, nezaloží druhý.
 *
 * Kdyby to byla jedna metoda, nešlo by se podívat, jak by to dopadlo, aniž by
 * se tím rovnou provedl právní úkon plátce daně.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * Odmítnutí je taky výsledek
 * ─────────────────────────────────────────────────────────────────────────────
 * Nesplněné podmínky nevyhazují výjimku — vracejí `AnnualSettlementResult`
 * s `performed = false` a seznamem překážek. Volající tak vždycky dostane
 * odpověď na otázku „co s tím", ne jen „nepovedlo se". Výjimka je vyhrazená pro
 * rozbitý podklad (`AnnualSettlementUnavailableException`).
 */
final class AnnualTaxSettlementService implements AnnualSettlementPerformer
{
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollAnnualSettlementRepository $settlements,
        private readonly PayrollStatutoryAccumulatorRepository $accumulators,
        private readonly PayrollRulesetProvider $rulesets,
        private readonly AnnualSettlementEligibility $eligibility,
        private readonly AnnualSettlementClaimMonths $claimMonths,
        private readonly AnnualSettlementEvidenceMonths $evidenceMonths,
        private readonly AnnualTaxSettlementCalculator $calculator,
        private readonly AnnualSettlementSnapshotBuilder $snapshots,
        private readonly AnnualSettlementPdfRenderer $renderer,
        private readonly PayrollDocumentService $documents,
        private readonly AnnualSettlementClaimsService $claims,
    ) {}

    /**
     * @return array{
     *   result:AnnualSettlementResult,
     *   request:array<string,mixed>,
     *   credit_rows:list<array{label:string,amount_minor_units:int}>,
     *   child_rows:list<array{label:string,months:int,amount_minor_units:int}>,
     *   certificates:list<array<string,mixed>>,
     *   annual_claims:array<string,mixed>,
     *   already_settled:?array<string,mixed>
     * }
     */
    public function preview(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        ?DateTimeImmutable $today = null,
    ): array {
        return $this->assess($supplierId, $employeeId, $taxYear, $today ?? new DateTimeImmutable());
    }

    /**
     * Zapíše potvrzení od předchozích plátců daně (§ 38ch odst. 3).
     *
     * Celý seznam za rok najednou — potvrzení dávají smysl jen jako úplná sada
     * („doklady … od VŠECH předchozích plátců daně"), a ukládat je po jednom by
     * dovolilo stav, kdy je půlka roku doložená a druhá se ztratila.
     *
     * Neúplné potvrzení se uložit SMÍ. Rozpracovanou evidenci nemá smysl
     * blokovat; úplnost je podmínka provedení zúčtování, ne podmínka existence
     * záznamu, a posuzuje se až ve výpočtu.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function saveCertificates(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        array $rows,
        ?int $actorUserId,
    ): array {
        // Validace přes doménový typ, ne přes vlastní pravidla — jinak by šlo
        // uložit něco, co pak výpočet odmítne přijmout.
        $seen = [];
        $prepared = [];
        foreach ($rows as $row) {
            $certificate = self::certificateFromInput($row);
            $key = mb_strtolower($certificate->certificateReference);
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException(
                    'Potvrzení se stejným označením je v seznamu dvakrát.',
                );
            }
            $seen[$key] = true;
            $prepared[] = [
                'certificate_reference' => $certificate->certificateReference,
                'payer_name' => $certificate->payerName,
                'payer_tax_identification' => $certificate->payerTaxIdentification,
                'received_on' => $certificate->receivedOn,
                'employment_from' => $certificate->employmentFrom,
                'employment_to' => $certificate->employmentTo,
                'gross_income_minor' => $certificate->grossIncomeMinorUnits,
                'advance_base_minor' => $certificate->advanceBaseMinorUnits,
                'advance_tax_minor' => $certificate->advanceTaxMinorUnits,
                'credit_35ba_minor' => $certificate->nonRefundableCreditMinorUnits,
                'credit_35c_minor' => $certificate->childCreditMinorUnits,
                'tax_bonus_minor' => $certificate->taxBonusMinorUnits,
                'evidence_status' => $certificate->evidenceStatus->value,
                'evidence_reference' => $certificate->evidenceReference,
                'note' => self::text($row['note'] ?? null),
            ];
        }

        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        try {
            $this->settlements->replaceCertificates(
                $supplierId,
                $employeeId,
                $taxYear,
                $prepared,
                $actorUserId,
            );
            if ($owns) {
                $pdo->commit();
            }
        } catch (\Throwable $exception) {
            if ($owns) {
                $this->rollbackIfOpen($pdo);
            }
            throw $exception;
        }

        return self::certificateRows(
            $this->externalCertificates($supplierId, $employeeId, $taxYear),
        );
    }

    /** @param array<string,mixed> $row */
    private static function certificateFromInput(array $row): ExternalEmployerTaxCertificate
    {
        foreach (['received_on', 'employment_from', 'employment_to'] as $field) {
            if (!IsoDate::isValidOptional($row[$field] ?? null)) {
                throw new \InvalidArgumentException("Neplatné datum {$field} na potvrzení.");
            }
        }
        foreach ([
            'certificate_reference' => 200,
            'payer_name' => 255,
            'payer_tax_identification' => 30,
            'evidence_reference' => 500,
            'note' => 1000,
        ] as $field => $limit) {
            if (isset($row[$field]) && (!is_string($row[$field]) || mb_strlen(trim($row[$field])) > $limit)) {
                throw new \InvalidArgumentException("Údaj {$field} na potvrzení musí být text do {$limit} znaků.");
            }
        }

        return new ExternalEmployerTaxCertificate(
            trim($row['certificate_reference'] ?? ''),
            self::inputAmount($row, 'advance_base_minor_units'),
            self::inputAmount($row, 'advance_tax_minor_units'),
            TaxEvidenceStatus::tryFrom((string) ($row['evidence_status'] ?? ''))
                ?? TaxEvidenceStatus::Unverified,
            self::text($row['evidence_reference'] ?? null),
            self::inputAmount($row, 'gross_income_minor_units'),
            self::inputAmount($row, 'non_refundable_credit_minor_units'),
            self::inputAmount($row, 'child_credit_minor_units'),
            self::inputAmount($row, 'tax_bonus_minor_units'),
            self::text($row['payer_name'] ?? null),
            self::text($row['payer_tax_identification'] ?? null),
            self::isoDate($row['received_on'] ?? null),
            self::isoDate($row['employment_from'] ?? null),
            self::isoDate($row['employment_to'] ?? null),
        );
    }

    /**
     * Prázdný řetězec i chybějící klíč znamenají „nevyplněno", tedy `null`.
     * Nula se pošle jako `0`, ne jako `""` — jinak by se nedalo odlišit
     * „na potvrzení je nula" od „na potvrzení to není".
     *
     * @param array<string,mixed> $row
     */
    private static function inputAmount(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if ((!is_int($value) && !(is_string($value) && preg_match('~^\d{1,15}$~D', $value) === 1))
            || (int) $value < 0 || (int) $value > 999_999_999_999_999
        ) {
            throw new \InvalidArgumentException(
                "Údaj {$key} na potvrzení musí být nezáporné celé číslo s nejvýše 15 číslicemi.",
            );
        }

        return (int) $value;
    }

    /**
     * Provede roční zúčtování a zmrazí ho do dokladu.
     *
     * @return array{
     *   result:AnnualSettlementResult,
     *   outcome:?array<string,mixed>,
     *   document:?array<string,mixed>,
     *   created:bool
     * }
     */
    public function settle(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        ?int $actorUserId,
        ?DateTimeImmutable $today = null,
    ): array {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException(
                'Roční zúčtování musí vlastnit databázovou transakci.',
            );
        }
        $today ??= new DateTimeImmutable();

        // Posouzení běží mimo transakci jen jako rychlá odpověď „nemá cenu
        // začínat". Uvnitř transakce se opakuje, aby mezi posouzením a zápisem
        // nemohl nikdo změnit evidenci.
        $preflight = $this->assess($supplierId, $employeeId, $taxYear, $today);
        if (!$preflight['result']->performed) {
            return [
                'result' => $preflight['result'],
                'outcome' => $preflight['already_settled'],
                'document' => null,
                'created' => false,
            ];
        }

        $scope = $this->documents->beginStorageScope();
        $pdo->beginTransaction();
        try {
            $assessment = $this->assess($supplierId, $employeeId, $taxYear, $today, true);
            $result = $assessment['result'];
            if (!$result->performed) {
                $pdo->rollBack();
                $this->documents->cleanupStorageScope($supplierId, $scope);

                return [
                    'result' => $result,
                    'outcome' => $assessment['already_settled'],
                    'document' => null,
                    'created' => false,
                ];
            }

            $prepared = $this->snapshots->build(
                $supplierId,
                $employeeId,
                $taxYear,
                $result,
                $today->format('Y-m-d'),
                $assessment['credit_rows'],
                $assessment['child_rows'],
                $actorUserId,
            );
            $revisionId = (int) $prepared['revision']['id'];

            $stored = $this->settlements->insertOutcome(
                $supplierId,
                $employeeId,
                $taxYear,
                [
                    'annual_revision_id' => $revisionId,
                    'outcome' => $result->outcome?->value,
                    'tax_difference_minor' => $result->taxDifferenceMinorUnits,
                    'bonus_difference_minor' => $result->bonusDifferenceMinorUnits,
                    'settlement_difference_minor' => $result->settlementDifferenceMinorUnits,
                    'payable_minor' => $result->payableMinorUnits,
                    'payout_threshold_minor' =>
                        $result->trace['rates']['payout_threshold_minor_units']
                            ?? AnnualSettlementStatute::PAYOUT_THRESHOLD_MINOR_UNITS,
                    'settled_on' => $today->format('Y-m-d'),
                ],
                $actorUserId,
            );

            $artifact = $this->renderer->render($prepared['document']);
            $document = $this->documents->archiveAnnualPdf(
                $supplierId,
                $revisionId,
                $employeeId,
                $artifact,
                'annual-settlement:' . hash('sha256', implode("\0", [
                    (string) $supplierId,
                    (string) $employeeId,
                    (string) $taxYear,
                    $artifact->sourceSnapshotHash,
                    $artifact->rendererVersion,
                ])),
                $actorUserId,
                $scope,
            );

            $pdo->commit();
            $this->documents->commitStorageScope($scope);

            return [
                'result' => $result,
                'outcome' => $stored['outcome'],
                'document' => $document,
                'created' => $stored['created'],
            ];
        } catch (\Throwable $exception) {
            $this->rollbackIfOpen($pdo);
            try {
                $this->documents->cleanupStorageScope($supplierId, $scope);
            } catch (\Throwable $cleanup) {
                throw new \RuntimeException(
                    'Roční zúčtování selhalo a osiřelý soubor se nepodařilo uklidit.',
                    previous: $cleanup,
                );
            }
            throw $exception;
        }
    }

    /**
     * Zruší provedené zúčtování, dokud se jeho doplatek nedostal do mzdy. Po
     * výplatě se chyba opravuje v běžné mzdě podle § 38i ZDP, ne novým zúčtováním.
     *
     * @return array<string,mixed> zrušený výsledek
     */
    public function cancel(int $supplierId, int $employeeId, int $taxYear, int $outcomeId): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $outcome = $this->settlements->findOutcome($supplierId, $employeeId, $taxYear, true);
            if ($outcome === null || (int) $outcome['id'] !== $outcomeId) {
                throw new \DomainException('Provedené roční zúčtování se mezitím změnilo. Obnovte stránku.');
            }
            if ($outcome['payout_run_id'] !== null) {
                throw new \DomainException(sprintf(
                    'Doplatek ze zúčtování je součástí mzdy za %s. Pokud mzda ještě není schválená, zahoďte její výpočet '
                    . 'a zúčtování zrušte potom. Po výplatě se chyba opravuje v některé z dalších mezd (§ 38i zákona o daních z příjmů).',
                    (new DateTimeImmutable((string) $outcome['payout_period_start']))->format('n/Y'),
                ));
            }
            if (!$this->settlements->deleteUnpaidOutcome($supplierId, $employeeId, $taxYear, $outcomeId)) {
                throw new \DomainException('Roční zúčtování se nepodařilo zrušit. Obnovte stránku.');
            }
            $pdo->commit();

            return $outcome;
        } catch (\Throwable $exception) {
            $this->rollbackIfOpen($pdo);
            throw $exception;
        }
    }

    /**
     * Posouzení podmínek plus výpočet. Sdílené jádro obou operací — kdyby
     * existovalo dvakrát, mohl by náhled ukázat jiné číslo, než jaké se pak
     * zapíše do dokladu.
     *
     * @return array{
     *   result:AnnualSettlementResult,
     *   request:array<string,mixed>,
     *   credit_rows:list<array{label:string,amount_minor_units:int}>,
     *   child_rows:list<array{label:string,months:int,amount_minor_units:int}>,
     *   certificates:list<array<string,mixed>>,
     *   annual_claims:array<string,mixed>,
     *   already_settled:?array<string,mixed>
     * }
     */
    private function assess(
        int $supplierId,
        int $employeeId,
        int $taxYear,
        DateTimeImmutable $today,
        bool $lockOutcome = false,
    ): array {
        [$request, $requestRow] = $this->loadRequest($supplierId, $employeeId, $taxYear);
        $requestPayload = [
            ...$request->toArray(),
            // Formulář i ukládací endpoint pracují s `request_status`; samotné
            // `status` z domény nechávalo výběr stavu po načtení prázdný.
            'request_status' => $request->status->value,
            'other_household_caregiver_status' =>
                (string) ($requestRow['other_household_caregiver_status'] ?? 'unknown'),
            'other_household_caregivers' => is_array(
                $requestRow['other_household_caregivers'] ?? null,
            ) ? array_values($requestRow['other_household_caregivers']) : [],
        ];
        $blockers = [];

        $settled = $this->settlements->findOutcome(
            $supplierId,
            $employeeId,
            $taxYear,
            $lockOutcome,
        );
        if ($settled !== null) {
            $blockers[] = AnnualSettlementBlocker::AlreadySettled;
        }

        // Roční sazby jdou z rulesetu účinného pro celý rok. Nepokrývá-li ho
        // souvisle, roční částky odvodit nelze — a odhadovat je nebudeme.
        $rates = null;
        if (!PayrollRulesetYearCoverage::coversYear(
            $this->rulesets,
            PayrollRulesetDomain::IncomeTax,
            $taxYear,
        )) {
            $blockers[] = AnnualSettlementBlocker::RulesetYearNotCovered;
        } else {
            $rates = AnnualTaxRates::forRuleset($this->rulesets->forCalculation(
                PayrollRulesetDomain::IncomeTax,
                sprintf('%04d-12-01', $taxYear),
            ));
        }

        // Prohlášení a rezidentství se posuzují ZA OBDOBÍ, ve kterém u plátce
        // trval pracovní vztah — ne k jednomu dni. § 38k odst. 4 mluví o
        // prohlášení „na příslušné zdaňovací období", takže rozhodný je stav za
        // ten rok, ne dnešek; a § 38ch odst. 4 o úhrnu mezd za měsíce, které do
        // zúčtování vstupují. Čtení k 31. 12. dělalo z každého, kdo v průběhu
        // roku odešel, nedoloženého nerezidenta.
        $statutory = $this->settlements->statutoryEvidenceForYear(
            $supplierId,
            $employeeId,
            $taxYear,
        );
        $employments = $this->settlements->employmentPeriods($supplierId, $employeeId, $taxYear);
        $employmentMonths = PayrollEmploymentMonths::covered($employments, $taxYear);
        // § 38k odst. 7: k dodatečnému prohlášení se přihlíží až tady. Měsíční
        // evidence i schválené mzdy zůstávají, jak jsou.
        $declarations = $statutory['declarations'];
        $lateDeclaration = $request->lateDeclaration;
        if ($lateDeclaration !== null) {
            $lateBlockers = $lateDeclaration->blockers($taxYear, $today, $declarations, $employmentMonths);
            $blockers = [...$blockers, ...$lateBlockers];
            if ($lateBlockers === []) {
                $declarations = $lateDeclaration->applyTo($declarations, $taxYear);
            }
        }
        $evidence = $this->evidenceMonths->evaluate(
            $declarations,
            $statutory['residences'],
            $taxYear,
            $employmentMonths,
        );
        $declaration = $evidence['declaration'];
        $residence = $evidence['residence'];

        $credits = $this->claimMonths->credits(
            $this->settlements->creditClaimsForYear($supplierId, $employeeId, $taxYear),
            $taxYear,
            $declaration === TaxDeclarationStatus::Signed,
            $declarations,
        );
        $children = $this->claimMonths->children(
            $this->settlements->childClaimsForYear($supplierId, $employeeId, $taxYear),
            $taxYear,
        );
        $blockers = [...$blockers, ...$credits['blockers'], ...$children['blockers']];
        // Nárok na slevu, kterou ročník sazeb nezná (sleva na studenta před
        // rokem 2027), se nespočítá jako nula — zúčtování se zastaví.
        foreach ($credits['credits'] as $credit) {
            if ($rates !== null && !$rates->supportsCredit($credit->kind)) {
                $blockers[] = AnnualSettlementBlocker::CreditEvidenceUnverified;
            }
        }
        // Převzaté měsíce: počáteční stav nese uplatněné zvýhodnění, evidence
        // dětí nárok. Nesmí si odporovat, jinak by zúčtování vzalo zpět to, co
        // zaměstnanec u předchozího programu oprávněně dostal.
        $claimedChildMonths = [];
        foreach ($children['children'] as $child) {
            foreach ($child->claimedMonths as $month) {
                $claimedChildMonths[$month] = $month;
            }
        }
        if (PayrollTakeoverTaxEvidence::childMonthsWithoutClaim(
            PayrollTakeoverTaxEvidence::openingMonthRows(
                $this->accumulators->openingBalance($supplierId, $employeeId, $taxYear, 'income_tax'),
            ),
            array_values($claimedChildMonths),
        ) !== []) {
            $blockers[] = AnnualSettlementBlocker::TakeoverChildClaimMissing;
        }
        if (!$this->settlements->childJmhzEvidenceIsComplete(
            $supplierId,
            $employeeId,
            [
                ...array_map(
                    static fn (AnnualSettlementChildMonths $child): string => $child->childReference,
                    $children['children'],
                ),
                ...array_column($children['claimed_by_other'], 'child_reference'),
            ],
            $requestRow,
        )
            // Dítě „N" tvrdí, že zvýhodnění uplatňuje jiná osoba v téže
            // domácnosti — roční JMHZ (10453) ji pak musí jmenovat.
            || ($children['claimed_by_other'] !== []
                && ($requestRow['other_household_caregiver_status'] ?? null) !== 'present')
        ) {
            $blockers[] = AnnualSettlementBlocker::ChildJmhzEvidenceIncomplete;
        }

        // § 38h odst. 6: žádost a evidence ročních nároků si nesmí odporovat.
        // Rozpor se nerozhoduje za účetní ani jedním směrem.
        $annualClaims = $this->claims->load($supplierId, $employeeId, $taxYear);
        $hasAnnualClaims = $annualClaims['claims'] !== []
            || $annualClaims['spouse'] !== null
            || $annualClaims['preschool'] !== [];
        if (($request->annualClaims === AnnualSettlementAnnualClaims::Present && !$hasAnnualClaims)
            || ($hasAnnualClaims && in_array($request->annualClaims, [
                AnnualSettlementAnnualClaims::None,
                AnnualSettlementAnnualClaims::Unknown,
            ], true))
        ) {
            $blockers[] = AnnualSettlementBlocker::AnnualClaimsInconsistent;
        }
        $annualClaimsPayload = [
            'deductions' => $annualClaims['deductions'],
            'spouse' => $annualClaims['spouse_row'],
            'preschool' => $annualClaims['preschool_rows'],
            // Sleva za umístění dítěte existuje od zdaňovacího období 2027 (§ 35bd).
            'preschool_available' => AnnualPreschoolCreditStatute::isEffective($taxYear),
            'dependants' => $this->claims->dependants($supplierId, $employeeId),
            // Zákonné ocenění odběrů (§ 15 odst. 1) pro formulář — obrazovka si
            // ho nesmí držet natvrdo, je ročníkové.
            'statute' => ['counted_donation_values' => self::countedDonationValues()],
        ];

        try {
            $state = $this->accumulators->stateForYear(
                $supplierId,
                $employeeId,
                $taxYear,
                'income_tax',
            );
            $totals = is_array($state['totals'] ?? null) ? $state['totals'] : [];
        } catch (PayrollStatutoryAccumulatorUnavailableException) {
            $blockers[] = AnnualSettlementBlocker::AccumulatorMissing;
            $totals = null;
        }

        $certificates = $this->externalCertificates($supplierId, $employeeId, $taxYear);
        $lastSignature = min($today->format('Y-m-d'), AnnualSettlementStatute::requestDeadline($taxYear)->format('Y-m-d'));
        foreach ($statutory['declarations'] as $row) {
            if ($row['status'] === TaxDeclarationStatus::Signed->value && ($row['signed_on'] ?? '') > $lastSignature) {
                $blockers[] = AnnualSettlementBlocker::DeclarationUnverified;
                break;
            }
        }
        $signedMonths = AnnualSettlementDeclaredIncome::signedMonths($declarations, $taxYear);
        // § 38ch odst. 1 mluví o mzdě od plátců postupně. Souběh trvání dvou
        // vztahů vadí jen v měsíci, ve kterém tu byla zúčtovaná mzda, nebo za
        // který je tu dodatečné prohlášení (§ 38k odst. 6).
        $withoutConflict = $certificates !== [] && $totals !== null
            ? [
                ...AnnualSettlementDeclaredIncome::separateOnlyMonths($state, $signedMonths),
                ...array_diff(
                    AnnualSettlementDeclaredIncome::withoutIncomeMonths($state),
                    $lateDeclaration->months ?? [],
                ),
            ]
            : [];
        $priorBlockers = $this->eligibility->priorEmployerBlockers(
            $request, $certificates, $employments, $today, $withoutConflict,
        );
        $blockers = $this->eligibility->evaluate(
            $request,
            $declaration,
            $residence,
            $today,
            [...$blockers, ...$priorBlockers],
            $credits['credits'],
            $children['children'],
            enforcementCreditOnly: $annualClaims['spouse'] === null && $annualClaims['preschool'] === []
                && $annualClaims['claims'] !== [] && array_all($annualClaims['claims'],
                    static fn (AnnualNonTaxableClaim $claim): bool => $claim->kind === AnnualNonTaxableKind::EnforcementStop),
        );

        if ($rates === null || $totals === null) {
            return [
                'result' => AnnualSettlementResult::refused(
                    $taxYear,
                    $this->unique($blockers),
                    ['rates' => $rates?->toArray()],
                ),
                'request' => $requestPayload,
                'credit_rows' => [],
                'child_rows' => [],
                'certificates' => self::certificateRows($certificates),
                'annual_claims' => $annualClaimsPayload,
                'already_settled' => $settled,
            ];
        }

        $declaredIncome = null;
        if (($totals['withholding_base_minor_units'] ?? 0) > 0) {
            $declaredIncome = AnnualSettlementDeclaredIncome::fromState(
                $state,
                $signedMonths,
                $this->settlements->withholdingGroups(
                    $supplierId,
                    $employeeId,
                    array_column(array_filter(
                        $state['approved_results'],
                        static fn (array $row): bool => ($row['values']['withholding_base_minor_units'] ?? 0) > 0
                            && in_array((int) substr($row['period_start'], 5, 2), $signedMonths, true),
                    ), 'revision_id'),
                ),
            );
        }

        $input = new AnnualSettlementInput(
            $taxYear,
            (int) ($totals['completed_months'] ?? 0),
            (int) ($totals['advance_base_minor_units'] ?? 0),
            (int) ($totals['advance_tax_minor_units'] ?? 0),
            (int) ($totals['applied_non_refundable_credits_minor_units'] ?? 0),
            (int) ($totals['applied_child_credit_minor_units'] ?? 0),
            (int) ($totals['tax_bonus_minor_units'] ?? 0),
            (int) ($totals['bonus_qualifying_income_minor_units'] ?? 0),
            (int) ($totals['withholding_base_minor_units'] ?? 0),
            (int) ($totals['withholding_tax_minor_units'] ?? 0),
            $credits['credits'],
            $children['children'],
            $certificates,
            $annualClaims['claims'],
            $annualClaims['spouse'],
            $annualClaims['preschool'],
            $declaredIncome,
            $lateDeclaration,
        );

        $result = $this->calculator->calculate($input, $rates, $this->unique($blockers));
        $childRows = $this->childRows($result);
        if ($childRows !== []) {
            $childRows = [
                ...$childRows,
                ...$this->claimedByOtherChildRows($children['claimed_by_other']),
            ];
            // Děti „N" stojí podle svého pořadí nároku mezi ostatními.
            usort($childRows, static fn (array $a, array $b): int => PayrollChildReference::compareByClaimOrder(
                (int) $a['order'], (string) $a['child_reference'], (int) $b['order'], (string) $b['child_reference'],
            ));
        }

        return [
            'result' => $result,
            'request' => $requestPayload,
            'credit_rows' => $this->creditRows($result),
            'child_rows' => $childRows,
            'certificates' => self::certificateRows($certificates),
            'annual_claims' => $annualClaimsPayload,
            'already_settled' => $settled,
        ];
    }

    /** @return array<string,int> ocenění odběru podle druhu (§ 15 odst. 1) */
    private static function countedDonationValues(): array
    {
        $values = [];
        foreach (AnnualNonTaxableKind::cases() as $kind) {
            if ($kind->isCountedDonation()) {
                $values[$kind->value] = AnnualNonTaxableStatute::countedDonationValue($kind);
            }
        }

        return $values;
    }

    /**
     * Vrácení transakce, když ještě běží.
     *
     * Vlastní metoda kvůli statické analýze: v `catch` bloku je pro ni stav
     * transakce pořád ten, který platil na začátku metody, takže by přímou
     * podmínku označila za vždy nepravdivou. Stejný vzor má
     * `AnnualPayrollSheetService`.
     */
    private function rollbackIfOpen(\PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    /**
     * Potvrzení od předchozích plátců (§ 38ch odst. 3).
     *
     * Načítá se, co je v evidenci — VČETNĚ neúplných a nedoložených. Ty se do
     * úhrnu nezapočítají, ale musí se dostat až do výpočtu, aby z nich vznikla
     * překážka. Kdyby se odfiltrovaly tady, zúčtování by tiše proběhlo jen
     * z vlastních kumulací a poplatníkovi by vyšel přeplatek z neúplného úhrnu.
     *
     * @return list<ExternalEmployerTaxCertificate>
     */
    private function externalCertificates(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $rows = $this->settlements->certificatesForYear($supplierId, $employeeId, $taxYear);

        return array_map(
            static fn (array $row): ExternalEmployerTaxCertificate
                => new ExternalEmployerTaxCertificate(
                    (string) $row['certificate_reference'],
                    self::amount($row['advance_base_minor'] ?? null),
                    self::amount($row['advance_tax_minor'] ?? null),
                    TaxEvidenceStatus::tryFrom((string) ($row['evidence_status'] ?? ''))
                        ?? TaxEvidenceStatus::Unverified,
                    self::text($row['evidence_reference'] ?? null),
                    self::amount($row['gross_income_minor'] ?? null),
                    self::amount($row['credit_35ba_minor'] ?? null),
                    self::amount($row['credit_35c_minor'] ?? null),
                    self::amount($row['tax_bonus_minor'] ?? null),
                    self::text($row['payer_name'] ?? null),
                    self::text($row['payer_tax_identification'] ?? null),
                    self::isoDate($row['received_on'] ?? null),
                    self::isoDate($row['employment_from'] ?? null),
                    self::isoDate($row['employment_to'] ?? null),
                ),
            $rows,
        );
    }

    /**
     * @param list<ExternalEmployerTaxCertificate> $certificates
     * @return list<array<string,mixed>>
     */
    private static function certificateRows(array $certificates): array
    {
        return array_map(
            static fn (ExternalEmployerTaxCertificate $certificate): array
                => $certificate->jsonSerialize(),
            $certificates,
        );
    }

    /** `null` zůstává `null` — chybějící údaj se nesmí stát nulou. */
    private static function amount(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function isoDate(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }

    /** @return list<array{label:string,amount_minor_units:int}> */
    private function creditRows(AnnualSettlementResult $result): array
    {
        $credits = $result->trace['credits'] ?? [];
        if (!is_array($credits)) {
            return [];
        }
        $rows = [];
        foreach ($credits as $kindValue => $credit) {
            if (!is_array($credit)) {
                continue;
            }
            if ($kindValue === 'spouse') {
                $ztpPMonths = (int) ($credit['ztp_p_months'] ?? 0);
                $rows[] = [
                    'label' => sprintf(
                        'Sleva na manžela/manželku (%d měs.%s)',
                        (int) ($credit['months'] ?? 0),
                        $ztpPMonths > 0 ? sprintf(', z toho ZTP/P %d', $ztpPMonths) : '',
                    ),
                    'amount_minor_units' => (int) ($credit['amount_minor_units'] ?? 0),
                ];
                continue;
            }
            if ($kindValue === 'preschool') {
                $rows[] = [
                    'label' => sprintf(
                        'Sleva za umístění dítěte (počet dětí: %d)',
                        count(is_array($credit['children'] ?? null) ? $credit['children'] : []),
                    ),
                    'amount_minor_units' => (int) ($credit['amount_minor_units'] ?? 0),
                ];
                continue;
            }
            $kind = TaxCreditKind::tryFrom((string) $kindValue);
            if ($kind === null) {
                continue;
            }
            $rows[] = [
                'label' => self::creditLabel($kind, (int) ($credit['months'] ?? 0)),
                'amount_minor_units' => (int) ($credit['amount_minor_units'] ?? 0),
            ];
        }

        return $rows;
    }

    /** @return list<array{label:string,months:int,amount_minor_units:int}> */
    private function childRows(AnnualSettlementResult $result): array
    {
        $children = $result->trace['children'] ?? [];
        if (!is_array($children)) {
            return [];
        }
        $rows = [];
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $order = (int) ($child['order'] ?? 0);
            $orderByMonth = is_array($child['order_by_month'] ?? null) ? $child['order_by_month'] : [];
            $ztpPMonths = (int) ($child['ztp_p_months'] ?? 0);
            $rows[] = [
                'label' => sprintf(
                    '%s%s',
                    self::childOrderLabel($order, $orderByMonth),
                    $ztpPMonths > 0
                        ? sprintf(' (průkaz ZTP/P %d měs.)', $ztpPMonths)
                        : '',
                ),
                'child_reference' => (string) ($child['child_reference'] ?? ''),
                'order' => $order,
                'months' => (int) ($child['months'] ?? 0),
                'claimed_months' => is_array($child['claimed_months'] ?? null)
                    ? array_values($child['claimed_months'])
                    : [],
                'ztp_p_months' => $ztpPMonths,
                'ztp_p_claimed_months' => is_array(
                    $child['ztp_p_claimed_months'] ?? null,
                ) ? array_values($child['ztp_p_claimed_months']) : [],
                'amount_minor_units' => (int) ($child['amount_minor_units'] ?? 0),
                // Klíč jen při změně pořadí během roku, ať se bez ní doklad nemění.
                ...($orderByMonth === [] ? [] : ['order_by_month' => $orderByMonth]),
            ];
        }

        return $rows;
    }

    /** @param array<int,int> $orderByMonth */
    private static function childOrderLabel(int $order, array $orderByMonth): string
    {
        if ($orderByMonth === []) {
            return sprintf('%d. dítě', $order);
        }
        $parts = [];
        foreach (array_unique($orderByMonth) as $value) {
            $parts[] = sprintf(
                '%d. dítě v měsících %s',
                $value,
                str_replace('–', '-', PayrollTakeoverCoverage::monthRanges(array_keys($orderByMonth, $value, true))),
            );
        }

        return implode(', ', $parts);
    }

    /**
     * Děti „N" pro roční JMHZ: uvádí se u nich pořadí „N" ve všech měsících
     * (10451), aby pořadí uplatněných dětí netvořilo mezeru. Částka je nula
     * a do výpočtu nevstupují.
     *
     * @param list<array{child_reference:string,order:int,months:list<int>}> $children
     * @return list<array<string,mixed>>
     */
    private function claimedByOtherChildRows(array $children): array
    {
        $rows = [];
        foreach ($children as $child) {
            $rows[] = [
                'label' => sprintf(
                    '%d. dítě (zvýhodnění uplatňuje jiná osoba)',
                    $child['order'],
                ),
                'child_reference' => $child['child_reference'],
                'order' => $child['order'],
                'months' => 0,
                'claimed_months' => [],
                'ztp_p_months' => 0,
                'ztp_p_claimed_months' => [],
                'amount_minor_units' => 0,
                'credit_claimed' => false,
            ];
        }

        return $rows;
    }

    private static function creditLabel(TaxCreditKind $kind, int $months): string
    {
        $name = match ($kind) {
            // § 35ba odst. 3 dvanáctinovou úpravu na slevu na poplatníka
            // nevztahuje, proto se u ní počet měsíců neuvádí — vedlo by to
            // ke špatnému závěru, že se krátí.
            TaxCreditKind::Taxpayer => 'Základní sleva na poplatníka (§ 35ba odst. 1 písm. a)',
            TaxCreditKind::DisabilityBasic => 'Základní sleva na invaliditu (§ 35ba odst. 1 písm. c)',
            TaxCreditKind::DisabilityExtended => 'Rozšířená sleva na invaliditu (§ 35ba odst. 1 písm. d)',
            TaxCreditKind::ZtpP => 'Sleva na držitele průkazu ZTP/P (§ 35ba odst. 1 písm. e)',
            TaxCreditKind::Student => 'Sleva na studenta (§ 35ba odst. 1 písm. f)',
            TaxCreditKind::StudentDoctoral
                => 'Sleva na studenta, prezenční doktorské studium (§ 35ba odst. 1 písm. f)',
        };
        if ($kind === TaxCreditKind::Taxpayer) {
            return $name;
        }

        return sprintf('%s — %d měs.', $name, $months);
    }

    /** @return array{0:AnnualSettlementRequest,1:array<string,mixed>} */
    private function loadRequest(
        int $supplierId,
        int $employeeId,
        int $taxYear,
    ): array {
        $row = $this->settlements->findRequest($supplierId, $employeeId, $taxYear);
        if ($row === null) {
            return [AnnualSettlementRequest::unknown($taxYear), []];
        }

        return [new AnnualSettlementRequest(
            $taxYear,
            AnnualSettlementRequestStatus::from((string) $row['request_status']),
            self::date($row['requested_on'] ?? null),
            self::text($row['request_evidence_reference'] ?? null),
            AnnualSettlementPriorEmployers::from((string) $row['prior_employers']),
            self::date($row['prior_documents_received_on'] ?? null),
            AnnualSettlementFilingObligation::from((string) $row['filing_obligation']),
            self::text($row['filing_obligation_reason'] ?? null),
            AnnualSettlementAnnualClaims::from((string) $row['annual_claims']),
            self::text($row['annual_claims_note'] ?? null),
            self::text($row['note'] ?? null),
            (int) $row['row_version'],
            AnnualSettlementLateDeclaration::fromInput(
                self::date($row['late_declaration_signed_on'] ?? null),
                self::text($row['late_declaration_months_mask'] ?? null),
                self::text($row['late_declaration_evidence_reference'] ?? null),
            ),
        ), $row];
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date === false ? null : $date;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param list<AnnualSettlementBlocker> $blockers
     * @return list<AnnualSettlementBlocker>
     */
    private function unique(array $blockers): array
    {
        $unique = [];
        foreach ($blockers as $blocker) {
            $unique[$blocker->value] = $blocker;
        }
        ksort($unique);

        return array_values($unique);
    }
}
