<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollAbsenceRepository;
use MyInvoice\Repository\Payroll\PayrollAverageEarningRepository;
use MyInvoice\Repository\Payroll\PayrollLeaveRepository;
use MyInvoice\Repository\Payroll\PayrollSicknessRepository;
use MyInvoice\Service\Payroll\Employment\PayrollOpenAgreements;
use MyInvoice\Service\Payroll\PayrollAbsenceValidator;
use MyInvoice\Service\Payroll\Submission\Sickness\SicknessCaseFromAbsenceService;
use MyInvoice\Infrastructure\Database\TransactionFailure;

final class PayrollAbsenceDecisionService
{
    /** @param array<string,mixed> $absence */
    private function missingShifts(array $absence): PayrollAbsenceShiftsMissingException
    {
        return new PayrollAbsenceShiftsMissingException(
            (int) $absence['employment_id'],
            (string) $absence['date_from'],
            (string) $absence['date_to'],
        );
    }

    /** @param array<string,mixed> $absence */
    private function usesCalendarScheduleThroughout(array $absence, ?string $from = null, ?string $to = null): bool
    {
        return $this->absences->usesCalendarScheduleThroughout(
            (int) $absence['supplier_id'],
            (int) $absence['employment_id'],
            $from ?? (string) $absence['date_from'],
            $to ?? (string) $absence['date_to'],
        );
    }

    private const SAVEPOINT = 'payroll_absence_decision';

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollAbsenceRepository $absences,
        private readonly PayrollAverageEarningRepository $averages,
        private readonly PayrollLeaveRepository $leave,
        private readonly PayrollSicknessRepository $sickness,
        private readonly PayrollAbsenceValidator $validator,
        private readonly SicknessCompensationCalculator $sicknessCalculator,
        private readonly PayrollSicknessInputMaterializer $sicknessInputs,
        private readonly PayrollLeaveInputMaterializer $leaveInputs,
        private readonly PayrollObstacleInputMaterializer $obstacleInputs,
        private readonly SicknessCaseFromAbsenceService $sicknessCases,
        private readonly PayrollAbsenceApprovalWarnings $approvalWarnings,
    ) {}

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function decide(
        int $supplierId,
        int $id,
        int $version,
        string $decision,
        array $body,
        ?int $userId,
        bool $strict = false,
    ): array {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('Rozhodnutí absence není platné.');
        }
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }
        try {
            $absence = $this->absences->lockForDecision($supplierId, $id, $version);
            $calculation = null;
            $sicknessCase = null;
            $approvedAverageId = null;
            /*
             * Průměr se kontroluje TADY, ne při ukládání absence. Zápis
             * nepřítomnosti je evidence, schválení je peníze — teprve z něj
             * vzniká mzdový vstup. Hláška proto říká, co chybí a kde se to
             * doplní; dřív se tahle podmínka tvářila jako chyba formuláře
             * a absenci nešlo vůbec uložit.
             */
            // Neschopnost si průměr hlídá sama níž: navazující část ho bere z první
            // části, DPN bez nároku a část za vyčerpaným oknem ho nepotřebují.
            if ($decision === 'approved'
                && in_array(
                    $absence['absence_type'],
                    PayrollAbsenceValidator::TYPES_REQUIRING_AVERAGE,
                    true,
                )
                && !PayrollAbsenceRepository::isSickness($absence)
                && $absence['average_snapshot_id'] === null
            ) {
                $approvedAverageId = (int) $this->approvedAverageForAbsence($supplierId, $absence)['id'];
            }
            /*
             * Placená překážka se bez druhu neschválí: jen druh říká, jaká
             * náhrada přísluší a do které kolonky hlášení patří. Překážky
             * zapsané před zavedením druhu (migrace 1927) se proto musí
             * zapsat znovu — jinak by se schválením mzda zkrátila a náhrada
             * nevznikla, přesně ta chyba, kterou druh odstraňuje.
             */
            if ($decision === 'approved'
                && PayrollObstacleKind::isObstacleType($absence['absence_type'])
                && $absence['obstacle_kind'] === null
            ) {
                throw new \InvalidArgumentException(
                    'U překážky v práci chybí druh (lékař, svatba, prostoj…), podle kterého se '
                    . 'určí náhrada mzdy. Nepřítomnost zrušte a zapište znovu s vybraným druhem.',
                );
            }
            if ($decision === 'approved' && $absence['absence_type'] === 'vacation') {
                // § 219 odst. 1 ZP — svátek uvnitř dovolené se nečerpá.
                $segments = $this->absences->publishedShiftSegments(
                    $absence,
                    false,
                    AbsenceHolidayTreatment::ExcludeFromLeave,
                    requireCalendarCoverage: true,
                );
                $minutes = array_sum(array_column($segments, 'eligible_minutes'));
                if ($minutes === 0) {
                    if ($this->usesCalendarScheduleThroughout($absence)) {
                        throw new \InvalidArgumentException('Dovolenou lze čerpat pouze v rozvržené pracovní době. Ve zvolených dnech není podle rozvrhu co čerpat.');
                    }
                    throw $this->missingShifts($absence);
                }
                $calculation = $this->leave->recordTaken(
                    $absence,
                    $minutes,
                    $userId,
                    $this->boolean($body['overdraw_confirmed'] ?? false),
                );
            }
            $sicknessEligible = null;
            if ($decision === 'approved' && PayrollAbsenceRepository::isSickness($absence)) {
                if ($strict && !$this->boolean($body['conflicting_benefit_excluded'] ?? false)) {
                    throw new PayrollAbsenceDecisionException(
                        'sickness_confirmation_required',
                        'DPN nebo karanténa vyžaduje potvrzení účasti na pojištění a vyloučení souběhu dávky.',
                    );
                }
                [$absence, $version, $calculation, $sicknessEligible, $approvedAverageId] = $this->approveSickness(
                    $supplierId,
                    $absence,
                    $version,
                    $body,
                    $userId,
                    $strict,
                );
            }
            if ($decision === 'approved') {
                $this->approvalWarnings->assertNoWorkConflict($supplierId, $absence);
            }
            $absence = $this->absences->decide(
                $supplierId,
                $id,
                $version,
                $decision,
                $userId,
                $approvedAverageId,
            );
            // Mzdový vstup vzniká jen z kladné náhrady: DPN bez nároku, část za
            // vyčerpaným oknem ani náhrada snížená na nulu do mzdy nic nepřidávají.
            if ($decision === 'approved'
                && $sicknessEligible === true
                && is_array($calculation)
                && (int) $calculation['compensation_minor'] > 0
            ) {
                $this->sicknessInputs->materialize(
                    $supplierId,
                    (int) $calculation['id'],
                    $userId,
                );
            }
            // § 222 odst. 1 ZP — kniha dovolené odepsala hodiny, tohle je
            // jejich peněžní půlka. Bez ní by se ze základní mzdy odečetly
            // hodiny, které by nic nenahradilo.
            if ($decision === 'approved' && $absence['absence_type'] === 'vacation') {
                $this->leaveInputs->materialize(
                    $supplierId,
                    $absence,
                    $userId,
                );
            }
            // § 199, § 207 až § 209 ZP — krácení mzdy dobu překážky ze
            // mzdy vyjme (titul PaidObstacle), tohle je náhrada za ni.
            if ($decision === 'approved' && PayrollObstacleKind::isObstacleType($absence['absence_type'])) {
                $calculation = $this->obstacleInputs->materialize(
                    $supplierId,
                    $absence,
                    $userId,
                );
                if ($strict && ($calculation['warning'] ?? null) === 'obstacle_without_published_shifts'
                    && !$this->usesCalendarScheduleThroughout($absence)
                ) {
                    throw $this->missingShifts($absence);
                }
            }
            // § 97 zák. č. 187/2006 Sb.: lhůta NEMPRI běží od události, ne
            // od toho, kdy si jí někdo všimne. Schválená absence, ze které
            // plyne dávka, proto rovnou založí (nebo prodlouží) případ.
            // DPN bez nároku dávku nezakládá, případ NEMPRI proto nevzniká.
            if ($decision === 'approved' && $sicknessEligible !== false) {
                $sicknessCase = $this->sicknessCases->onApproved(
                    $supplierId,
                    $absence,
                    $userId,
                );
            }
            $warnings = $decision === 'approved' ? $this->approvalWarnings->forApproved($supplierId, $absence) : [];
            if ($ownsTransaction) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction() && !TransactionFailure::aborted($e)) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                } else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
                    $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
                }
            } elseif ($ownsTransaction) {
                TransactionFailure::rollbackIfAborted($pdo, $e);
            }
            throw $e;
        }

        return [
            'absence' => $absence,
            'calculation' => $calculation,
            'sickness_case' => $sicknessCase,
            'warnings' => $warnings,
        ];
    }

    /**
     * Výpočet náhrady mzdy při schválení DPN nebo karantény (§ 192 ZP).
     *
     * - Navazující část téže neschopnosti nedostane nové okno (DPN-01): vyčerpané dny
     *   určí řetěz schválených předchozích částí ({@see PayrollAbsenceRepository::sicknessChain()})
     *   a zapíšou se k části, takže z nich čte krácení mzdy i hlášení. Pravidla
     *   (redukční hranice, sazba) jsou z první části; průměr z první části platí do konce
     *   jejího čtvrtletí, dny okna v dalším čtvrtletí berou jeho průměr (§ 354 odst. 1 ZP).
     * - DPN bez nároku na nemocenské (§ 15a zák. č. 187/2006 Sb., DPN-02) se schválí
     *   s nulovou náhradou: mzda se krátí, mzdový vstup ani případ NEMPRI nevzniká.
     * - Snížení náhrady podle § 192 odst. 4 a 5 ZP (DPN-03) jde do výpočtu i do důkazu.
     *
     * @param array<string,mixed> $absence
     * @param array<string,mixed> $body
     * @return array{0:array<string,mixed>,1:int,2:array<string,mixed>,3:bool,4:?int}
     */
    private function approveSickness(
        int $supplierId,
        array $absence,
        int $version,
        array $body,
        ?int $userId,
        bool $strict,
    ): array {
        $firstWorked = $this->boolean($body['first_day_fully_worked'] ?? false);
        $eligible = $this->sicknessEligibility($body);
        $noConflict = $this->boolean($body['conflicting_benefit_excluded'] ?? false);
        if ($eligible && !$noConflict) {
            throw new \InvalidArgumentException(
                'Potvrďte, že za dny neschopnosti nenáleží souběžná dávka (vyloučení souběhu). '
                . 'Bez toho se náhrada mzdy nespočítá.',
            );
        }
        $reduction = $this->validator->sicknessReduction($body);
        if (!$eligible && !$reduction->isNone()) {
            throw new \InvalidArgumentException(
                'DPN bez nároku na nemocenské nemá náhradu mzdy, kterou by šlo snížit.',
            );
        }

        $chain = $this->absences->sicknessChain($supplierId, $absence);
        if ($chain['pending_predecessor'] !== null) {
            throw new PayrollAbsenceDecisionException('sickness_predecessor_pending', sprintf(
                'Tahle neschopnost navazuje na část %s – %s, o které se ještě nerozhodlo. '
                . 'Schvalte nejdřív ji: okno náhrady mzdy (§ 192 ZP) běží od začátku celé neschopnosti.',
                PayrollOpenAgreements::czechDate((string) $chain['pending_predecessor']['date_from']),
                PayrollOpenAgreements::czechDate((string) $chain['pending_predecessor']['date_to']),
            ));
        }
        $successor = $this->absences->approvedSicknessSuccessor($supplierId, $absence);
        if ($successor !== null) {
            throw new PayrollAbsenceDecisionException('sickness_successor_approved', sprintf(
                'Na tuto neschopnost už navazuje schválená část %s – %s, jejíž náhrada mzdy se '
                . 'počítala bez ní. Zrušte navazující část, schvalte tuto a navazující zapište znovu.',
                PayrollOpenAgreements::czechDate((string) $successor['date_from']),
                PayrollOpenAgreements::czechDate((string) $successor['date_to']),
            ));
        }

        if ($strict && (
            ($chain['chain_start'] !== null && $chain['chain_start_event'] === null
                && PayrollAbsenceRepository::carriedWindowDays($chain['chain_start']) === 0
                && !($chain['chain_start']['sickness_window_carried_confirmed'] ?? false))
            || ($chain['chain_start'] === null
                && substr((string) $absence['date_from'], 8) === '01'
                && PayrollAbsenceRepository::carriedWindowDays($absence) === 0
                && !($absence['sickness_window_carried_confirmed'] ?? false))
        )) {
            throw new PayrollAbsenceDecisionException(
                'sickness_window_unknown',
                'Chybí podklad o začátku neschopnosti nebo o vyčerpaných dnech okna náhrady. '
                . 'Doplňte okno náhrady a ověřte navazující části, nebo nepřítomnost schvalte jednotlivě.',
            );
        }

        $rulesDate = (string) $absence['date_from'];
        $averageSource = $absence;
        $approvedAverageId = null;
        $start = $chain['chain_start'];
        if ($start !== null) {
            if ($firstWorked) {
                throw new \InvalidArgumentException(sprintf(
                    'Odpracovaný první den lze potvrdit jen u první části neschopnosti (od %s). '
                    . 'Tahle část na ni navazuje.',
                    PayrollOpenAgreements::czechDate((string) $start['date_from']),
                ));
            }
            $startEvent = $chain['chain_start_event'];
            if ($startEvent !== null && $startEvent['insurance_eligibility_confirmed'] !== $eligible) {
                throw new \InvalidArgumentException(sprintf(
                    'Navazující část neschopnosti musí mít stejný nárok na náhradu jako její první část '
                    . '(od %s), ta byla schválena %s.',
                    PayrollOpenAgreements::czechDate((string) $start['date_from']),
                    $startEvent['insurance_eligibility_confirmed'] ? 's nárokem' : 'bez nároku',
                ));
            }
            if ($chain['carried_days'] > PayrollAbsenceRepository::carriedWindowDays($absence)) {
                $absence = $this->absences->setSicknessWindowCarriedDays(
                    $supplierId,
                    (int) $absence['id'],
                    $chain['carried_days'],
                    $version,
                );
                $version = (int) $absence['row_version'];
            }
            $rulesDate = (string) $start['date_from'];
            if ($start['average_snapshot_id'] !== null) {
                $averageSource = $start;
            }
        }
        $absence['average_snapshot_id'] = $averageSource['average_snapshot_id'];

        if (!$eligible) {
            $result = $this->sicknessCalculator->withoutCompensation($rulesDate, 'not_eligible');
        } else {
            // § 192 odst. 1 ZP — za svátek v okně náhrada náleží i bez směny.
            $segments = $this->absences->publishedShiftSegments(
                $absence,
                $firstWorked,
                AbsenceHolidayTreatment::CompensateSickness,
                requireCalendarCoverage: true,
            );
            $tail = ($segments === [] || $strict)
                ? $this->absences->publishedShiftSegmentsBeyondSicknessWindow($absence, $firstWorked, requireCalendarCoverage: true)
                : [];
            if ($segments === []) {
                $bounds = $this->absences->absenceBounds($absence, $firstWorked);
                $windowEmpty = $bounds['window_to'] < $bounds['from'];
                if (!$windowEmpty
                    && $tail === []
                    && !$this->usesCalendarScheduleThroughout($absence, $bounds['from']->format('Y-m-d'), $bounds['to']->format('Y-m-d'))
                ) {
                    throw $this->missingShifts($absence);
                }
                if (!$reduction->isNone()) {
                    throw new \InvalidArgumentException(
                        'V okně náhrady mzdy (§ 192 ZP) tahle část nemá žádnou zameškanou směnu, '
                        . 'náhrada je nulová a není co snížit.',
                    );
                }
                $result = $this->sicknessCalculator->withoutCompensation(
                    $rulesDate,
                    $windowEmpty ? 'window_exhausted' : 'no_shift_in_window',
                );
            } else {
                if ($averageSource['average_hourly_minor'] === null) {
                    $average = $this->approvedAverageForAbsence($supplierId, $averageSource);
                    $averageSource['average_hourly_minor'] = (int) $average['average_hourly_minor'];
                    $absence['average_snapshot_id'] = (int) $average['id'];
                    if ($averageSource['id'] === $absence['id']) {
                        $approvedAverageId = $absence['average_snapshot_id'];
                    }
                }
                $segments = $this->withQuarterAverages($supplierId, $absence, (string) $averageSource['date_from'], $segments);
                $segments = $this->withHourlyAverageFloors($supplierId, $absence, (int) $averageSource['average_hourly_minor'], $segments);
                $result = $this->sicknessCalculator->calculate(
                    $rulesDate,
                    (int) $averageSource['average_hourly_minor'],
                    $segments,
                    $reduction,
                );
            }
        }
        $calculation = $this->sickness->record(
            $absence,
            $firstWorked,
            $eligible,
            $noConflict,
            $result,
            $userId,
        );

        return [$absence, $version, $calculation, $eligible, $approvedAverageId];
    }

    /**
     * Nárok na náhradu mzdy při DPN: `confirmed` (účast na pojištění potvrzena), nebo
     * `not_eligible` (DPN bez nároku, § 15a zák. č. 187/2006 Sb.). Starší klient posílá
     * jen `insurance_eligibility_confirmed`; jeho `false` NENÍ volba „bez nároku" —
     * nezaškrtnuté políčko by jinak tiše schválilo neschopnost bez náhrady.
     *
     * @param array<string,mixed> $body
     */
    private function sicknessEligibility(array $body): bool
    {
        $value = $body['insurance_eligibility'] ?? null;
        if ($value === 'confirmed') {
            return true;
        }
        if ($value === 'not_eligible') {
            return false;
        }
        if ($value !== null && $value !== '') {
            throw new \InvalidArgumentException('Nárok na náhradu mzdy musí být „confirmed“, nebo „not_eligible“.');
        }
        if ($this->boolean($body['insurance_eligibility_confirmed'] ?? false)) {
            return true;
        }

        throw new \InvalidArgumentException(
            'Potvrďte účast na nemocenském pojištění, nebo zvolte, že zaměstnanec nárok na náhradu '
            . 'nemá (DPN bez nároku, § 15a zák. č. 187/2006 Sb.).',
        );
    }

    /**
     * Směny okna § 192 ZP v dalším kalendářním čtvrtletí než začátek neschopnosti dostanou
     * průměr toho čtvrtletí: průměrný výdělek se zjišťuje k prvnímu dni čtvrtletí a platí
     * po celé čtvrtletí (§ 351 a § 354 odst. 1 ZP). Redukční hranice bere
     * kalkulátor podle roku, do kterého směna patří (§ 192 odst. 2 ZP).
     *
     * Průměr dalšího čtvrtletí vzniká až ze mzdy posledního měsíce toho předchozího,
     * takže neschopnost schválená před jeho schválením by na něj čekala. Dokud schválený
     * není, zůstává průměr čtvrtletí, kdy neschopnost začala.
     *
     * @param array<string,mixed> $absence
     * @param list<array<string,mixed>> $segments
     * @return list<array<string,mixed>>
     */
    private function withQuarterAverages(int $supplierId, array $absence, string $startDate, array $segments): array
    {
        $startKey = substr($startDate, 0, 4) . '-' . (intdiv((int) substr($startDate, 5, 2) - 1, 3) + 1);
        $byQuarter = [];
        foreach ($segments as $i => $segment) {
            $date = (string) $segment['local_date'];
            $year = (int) substr($date, 0, 4);
            $quarter = intdiv((int) substr($date, 5, 2) - 1, 3) + 1;
            if ("{$year}-{$quarter}" === $startKey) {
                continue;
            }
            if (!array_key_exists("{$year}-{$quarter}", $byQuarter)) {
                $average = $this->averages->findApproved($supplierId, (int) $absence['employment_id'], $year, $quarter);
                $byQuarter["{$year}-{$quarter}"] = $average !== null && ($average['support_status'] ?? null) === 'supported'
                    && is_int($average['average_hourly_minor'] ?? null) && $average['average_hourly_minor'] > 0
                    ? $average['average_hourly_minor']
                    : null;
            }
            if ($byQuarter["{$year}-{$quarter}"] !== null) {
                $segments[$i]['average_hourly_minor'] = $byQuarter["{$year}-{$quarter}"];
            }
        }

        return $segments;
    }

    /** @param array<string,mixed> $absence @param list<array<string,mixed>> $segments @return list<array<string,mixed>> */
    private function withHourlyAverageFloors(int $supplierId, array $absence, int $approvedAverage, array $segments): array
    {
        if ($segments === []) return [];
        $dates = array_column($segments, 'local_date');
        $employmentId = (int) $absence['employment_id'];
        $intervals = (new \MyInvoice\Service\Payroll\PayrollHourlyAverageFloorResolver($this->db))
            ->forMany($supplierId, [$employmentId], min($dates), max($dates), true)[$employmentId] ?? [];
        foreach ($segments as &$segment) {
            $adjusted = \MyInvoice\Service\Payroll\PayrollHourlyAverageFloorResolver::apply(
                $intervals, (string) $segment['local_date'], (int) ($segment['average_hourly_minor'] ?? $approvedAverage),
            );
            if ($adjusted['hourly_proof'] !== null) {
                $segment['average_hourly_minor'] = $adjusted['hourly_minor'];
                $segment['hourly_minimum_proof'] = $adjusted['hourly_proof'];
            }
        }
        unset($segment);
        return $segments;
    }

    /**
     * @param array<string,mixed> $absence
     * @return array<string,mixed>
     */
    private function approvedAverageForAbsence(int $supplierId, array $absence): array
    {
        $date = new \DateTimeImmutable((string) $absence['date_from']);
        $average = $this->averages->findApproved(
            $supplierId,
            (int) $absence['employment_id'],
            (int) $date->format('Y'),
            intdiv((int) $date->format('n') - 1, 3) + 1,
        );
        if ($average === null || ($average['support_status'] ?? null) !== 'supported'
            || (int) ($average['average_hourly_minor'] ?? 0) <= 0
        ) {
            throw self::missingAverage($absence);
        }
        return $average;
    }

    /** @param array<string,mixed> $absence */
    private static function missingAverage(array $absence): \InvalidArgumentException
    {
        return new PayrollAbsenceDecisionException(
            'absence_average_missing',
            'Schválení téhle nepřítomnosti počítá náhradu z průměrného '
            . 'výdělku; doplňte schválený průměr za čtvrtletí, do kterého '
            . 'spadá ' . $absence['date_from'] . ' (záložka Průměry). '
            . 'Absence zůstává uložená, nic se neztratí.',
        );
    }

    private function boolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}
