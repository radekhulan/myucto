<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Time;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollAttendanceImportRepository;
use MyInvoice\Repository\Payroll\PayrollTimeConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeLockedException;
use MyInvoice\Service\Payroll\Import\Attendance\AttendanceMeaning;
use MyInvoice\Service\Payroll\Absence\AverageEarningBatchService;
use MyInvoice\Service\Payroll\PayrollHourlyEvidenceService;
use PDO;

/** @phpstan-type AdoptionIssue array{employment_id:int,name:string,employment_code:string,code:string,message:string} */
final class PayrollTimeImportHourlyAgreementService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollAttendanceImportRepository $imports,
        private readonly PayrollWorkedTimeEvidence $evidence,
        private readonly PayrollTimeService $time,
        private readonly PayrollHourlyEvidenceService $hourlyEvidence,
        private readonly PayrollJmhzWorkMonthSummaryBuilder $workSummary,
        private readonly AverageEarningBatchService $averages,
    ) {}

    public function approveConvertedMonth(int $supplierId, int $employmentId, string $period, string $periodStart, string $reason, ?int $userId): void
    {
        $this->approveOrdinaryMonth($supplierId, $employmentId, $period, $periodStart, $reason, $reason, null, $userId);
    }

    /** @return array{adopted:int,already_adopted:int,approved:int,already_approved:int,employment_ids:list<int>,already_adopted_ids:list<int>,exceptions:list<AdoptionIssue>} */
    public function adopt(int $supplierId, int $importId, ?int $userId, bool $confirmOrdinaryMonths = false): array
    {
        $batch = $this->imports->batch($supplierId, $importId);
        if ($batch === null || $batch['source_system'] !== AttendanceMeaning::SOURCE_SYSTEM) {
            throw new \OutOfBoundsException('Dávka importu docházky nebyla nalezena.');
        }
        $period = (string) $batch['period'];
        $periodStart = $period . '-01';
        $periodEnd = (new \DateTimeImmutable($periodStart))->modify('last day of this month')->format('Y-m-d');
        $people = [];
        $sourceAbsenceEmployments = [];
        foreach ($this->imports->batchRows($supplierId, $importId) as $row) {
            if ($batch['source_approval_mode'] && ($row['quantity_millihours'] ?? 0) > 0
                && in_array($row['meaning'], AttendanceMeaning::SOURCE_APPROVAL_ABSENCES, true)
            ) {
                $sourceAbsenceEmployments[$row['employment_id']] = true;
            }
            $people[$row['employment_id']] = [
                'name' => $row['employee_name'],
                'employment_code' => $row['employment_code'],
            ];
        }
        $terms = $this->agreementTerms($supplierId, array_keys($people), $periodStart, $periodEnd);
        $ids = array_keys($terms);
        $months = $this->evidence->loadMany($supplierId, $ids, $periodStart);
        $result = ['adopted' => 0, 'already_adopted' => 0, 'approved' => 0, 'already_approved' => 0,
            'employment_ids' => $ids, 'already_adopted_ids' => [], 'exceptions' => []];
        $reason = "Hromadné převzetí odpracovaných hodin z dávky importu docházky #{$importId}";
        $ordinaryReason = $reason . ' bez příplatků a nepřítomností, potvrzeno účetní';
        $previousImports = $this->adoptedImports($supplierId, $importId, $ids, $periodStart, $reason, $ordinaryReason);

        foreach ($terms as $employmentId => $conditions) {
            if (isset($sourceAbsenceEmployments[$employmentId])) {
                $result['exceptions'][] = [
                    'employment_id' => $employmentId, ...$people[$employmentId], 'code' => 'hourly_separate_evidence',
                    'message' => 'Podklady dohody zahrnují nepřítomnosti. Zkontrolujte protokol importu a doplňte podklady u konkrétní dohody.',
                ];
                continue;
            }
            $month = $months[$employmentId] ?? null;
            $alreadyAdopted = isset($previousImports[$employmentId])
                && self::sameImportedHours($previousImports[$employmentId], $month);
            if ($alreadyAdopted) {
                ++$result['already_adopted'];
                $result['already_adopted_ids'][] = $employmentId;
            }
            if ($alreadyAdopted && ($month['status'] ?? null) === 'approved') {
                ++$result['already_approved'];
                continue;
            }
            $takeHours = fn (): ?array => $alreadyAdopted ? null : $this->adoptAgreement(
                $supplierId, $period, $periodStart, $periodEnd, $employmentId, $conditions, $month, $importId, $reason, $userId, $confirmOrdinaryMonths,
            );
            try {
                $exception = !$confirmOrdinaryMonths ? $takeHours() : $this->transactional(function () use ($takeHours, $supplierId, $employmentId, $period, $periodStart, $reason, $ordinaryReason, $month, $alreadyAdopted, $userId): ?array {
                    $error = $takeHours();
                    if ($error === null) {
                        $this->approveOrdinaryMonth($supplierId, $employmentId, $period, $periodStart, $reason, $ordinaryReason, $alreadyAdopted ? $month : null, $userId);
                    }

                    return $error;
                });
            } catch (PayrollTimeLockedException|PayrollTimeConflictException|PayrollJmhzWorkSummaryConflictException|\InvalidArgumentException|\DomainException $e) {
                $exception = ['hourly_approval_refused', $e->getMessage()];
            }
            if ($exception === null) {
                if (!$alreadyAdopted) {
                    ++$result['adopted'];
                }
                if ($confirmOrdinaryMonths) {
                    ++$result['approved'];
                    $this->averages->ensureProbableFromRateAfterTimeChange($supplierId, $employmentId, $periodStart, $userId);
                }
                continue;
            }
            [$code, $message] = $exception;
            $result['exceptions'][] = ['employment_id' => $employmentId, ...$people[$employmentId], 'code' => $code, 'message' => $message];
        }

        return $result;
    }

    /**
     * @param list<array<string,mixed>> $conditions
     * @param array<string,mixed>|null $month
     * @return array{string,string}|null
     */
    private function adoptAgreement(
        int $supplierId,
        string $period,
        string $periodStart,
        string $periodEnd,
        int $employmentId,
        array $conditions,
        ?array $month,
        int $importId,
        string $reason,
        ?int $userId,
        bool $confirmOrdinaryMonths,
    ): ?array {
        if (($month['status'] ?? null) === 'approved') {
            return ['hourly_month_approved', 'Pracovní měsíc je již schválený. Změnu zdroje lze provést až po jeho auditovaném otevření.'];
        }
        $summary = $month['import_summary'] ?? null;
        if (($month['work_source'] ?? null) === 'manual_summary' || !is_array($summary) || $summary['attendance_import_id'] !== $importId) {
            return ['hourly_other_source', 'Aktuální pracovní měsíc nemá souhrn z této dávky. Zkontrolujte zdroj hodin v docházce.'];
        }
        if (count($conditions) !== 1) {
            return ['hourly_multiple_terms', 'V měsíci platí více verzí podmínek. Rozdělte hodiny mezi jednotlivé úseky v rychlém měsíčním vstupu.'];
        }
        $term = $conditions[0];
        $start = max($periodStart, (string) $term['started_on']);
        $end = min($periodEnd, (string) ($term['end_date'] ?? $periodEnd));
        if ($term['started_on'] === null || $start > $end || $term['effective_from'] > $start
            || ($term['effective_to'] !== null && $term['effective_to'] < $end) || (int) $term['hourly_rate_minor'] <= 0) {
            return ['hourly_terms_incomplete', 'Pro celou dobu trvání dohody v měsíci chybí účinné podmínky s platnou hodinovou sazbou.'];
        }
        $worked = PayrollWorkedTimeSource::fromImportSummary($summary);
        if ($worked['issues'] !== []) {
            return [$worked['issues'][0]['code'], $worked['issues'][0]['message']];
        }
        if (($worked['overtime_duration_units'] ?? 0) > 0) {
            return ['hourly_agreement_overtime_invalid', 'Souhrn uvádí přesčas. Zkontrolujte klasifikaci hodin dohody v původních podkladech.'];
        }
        foreach ($summary['values'] as $meaning => $units) {
            if ($units > 0 && !in_array($meaning, ['worked_hours', 'overtime_hours', 'fund_hours'], true)) {
                return ['hourly_separate_evidence', 'Souhrn obsahuje další údaje o pracovní době, například nepřítomnost nebo příplatek. Doplňte je s příslušnými podklady u konkrétní dohody.'];
            }
        }

        try {
            $this->time->saveManualSummary($supplierId, $period, [
                'employment_id' => $employmentId,
                'row_version' => (int) $month['row_version'],
                'reason' => $reason,
                'replace_source' => true,
                'import_source_sha256' => $summary['content_sha256'],
                'segments' => [[
                    'date_from' => $start,
                    'date_to' => $end,
                    'worked_duration_units' => $worked['worked_duration_units'],
                    'overtime_duration_units' => $worked['overtime_duration_units'] ?? ($confirmOrdinaryMonths ? 0 : null),
                    'worked_days' => $worked['worked_days'],
                ]],
            ], $userId);
        } catch (PayrollTimeLockedException|PayrollTimeConflictException|\InvalidArgumentException|\DomainException $e) {
            return ['hourly_adoption_refused', $e->getMessage()];
        }

        return null;
    }

    /** @param array<string,mixed>|null $previousMonth */
    private function approveOrdinaryMonth(int $supplierId, int $employmentId, string $period, string $periodStart, string $reason, string $ordinaryReason, ?array $previousMonth, ?int $userId): void
    {
        $lockEmployment = $this->db->pdo()->prepare('SELECT id FROM payroll_employments WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $lockEmployment->execute([$supplierId, $employmentId]);
        $month = $this->evidence->loadMany($supplierId, [$employmentId], $periodStart, true)[$employmentId] ?? null;
        if (($month['status'] ?? null) !== 'open' || ($month['manual_summary']['reason'] ?? null) !== $reason
            || ($previousMonth !== null && $previousMonth['row_version'] !== $month['row_version'])) {
            throw new \DomainException('Aktuální souhrn hodin nebyl převzatý z této dávky nebo se mezitím změnil.');
        }
        $segments = $month['manual_summary']['segments'];
        if ($previousMonth !== null && count($segments) === 1 && $segments[0]['overtime_duration_units'] === null) {
            $segments[0]['overtime_duration_units'] = 0;
            $saved = $this->time->saveManualSummary($supplierId, $period, [
                'employment_id' => $employmentId,
                'row_version' => (int) $month['row_version'],
                'reason' => $ordinaryReason,
                'segments' => $segments,
            ], $userId);
            $month['row_version'] = $saved['month']['row_version'];
        }
        $preview = $this->workSummary->preview($supplierId, $employmentId, $periodStart);
        $suggestions = $preview['suggestions'];
        if ($preview['issues'] !== [] || $preview['absence_types'] !== [] || ($suggestions['unworked_hours_occurred'] ?? null) === true
            || ($suggestions['work_obstacles_occurred'] ?? null) === true) {
            $issue = $preview['issues'][0]['message'] ?? 'Pracovní měsíc má evidovanou nepřítomnost. Zkontrolujte a schvalte jej jednotlivě.';
            throw new \DomainException($issue);
        }
        $confirmation = [];
        foreach (['standard_fund_hours', 'agreed_fund_hours', 'weekly_work_hours', 'worked_hours'] as $field) {
            if (!is_string($suggestions[$field] ?? null) || trim($suggestions[$field]) === '') {
                throw new \DomainException('Z podkladů nelze sestavit úplný pracovní souhrn. Zkontrolujte ho v docházce.');
            }
            $confirmation[$field] = $suggestions[$field];
        }
        $state = $this->hourlyEvidence->view($supplierId, $employmentId, $periodStart);
        $segments = $state['segments_suggested'];
        if ($state['work_source'] !== 'manual_summary' || !$state['can_write'] || $state['work_source_hash'] === ''
            || count($segments) !== 1 || $segments[0]['overtime_duration_units'] !== 0 || $state['options']['time_off_absences'] !== []) {
            throw new \DomainException('Hodiny nebo nepřítomnost vyžadují doplnění individuálních podkladů.');
        }
        if ($state['row_version'] !== 0) {
            throw new \DomainException('Měsíc již má vlastní záznam příplatků. Zkontrolujte a schvalte jej jednotlivě.');
        }
        $this->hourlyEvidence->save($supplierId, $employmentId, $periodStart, [
            'row_version' => 0,
            'work_source_hash' => $state['work_source_hash'],
            'reason' => $ordinaryReason,
            'premium_segments' => [[
                'date_from' => $segments[0]['date_from'], 'date_to' => $segments[0]['date_to'],
                'night_duration_units' => 0, 'weekend_duration_units' => 0, 'holiday_work_duration_units' => 0,
                'holiday_work_days' => [], 'overtime_work_days' => [], 'difficult_exposures' => [],
            ]],
            'nonworked_holidays' => null,
            'holiday_time_off_grants' => null,
            'overtime_time_off_allocations' => null,
        ], $userId);
        $this->time->approve($supplierId, $period, [
            'employment_id' => $employmentId,
            'row_version' => (int) $month['row_version'],
            'jmhz_work_summary' => $confirmation + [
                'source_snapshot_sha256' => $preview['source_snapshot_sha256'],
                'unworked_hours_occurred' => false,
                'work_obstacles_occurred' => false,
                'confirmation_note' => $ordinaryReason,
            ],
        ], $userId);
    }

    /** @param list<int> $ids @return array<int,array<string,mixed>> */
    private function adoptedImports(int $supplierId, int $importId, array $ids, string $periodStart, string $reason, string $ordinaryReason): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT month.employment_id, origin.values_json, origin.worked_days, month.revision_no
               FROM payroll_time_months month
               JOIN payroll_time_month_import_summaries origin
                 ON origin.supplier_id = month.supplier_id AND origin.time_month_id = month.id
                AND origin.time_month_revision_no + 1 <= month.revision_no
                AND origin.time_month_revision_no + 2 >= month.revision_no
                AND origin.attendance_import_id = ?
               JOIN payroll_time_month_events adoption
                 ON adoption.supplier_id = month.supplier_id AND adoption.time_month_id = month.id
                AND adoption.revision_no = origin.time_month_revision_no + 1 AND adoption.action = 'changed'
                AND adoption.reason = CONCAT('Import docházky #', origin.attendance_import_id, ', podklad #', origin.id,
                                             '. Zdroj import_summary → manual_summary: ', ?)
              WHERE month.supplier_id = ? AND month.period_start = ? AND month.employment_id IN ({$in})
                AND month.work_source = 'manual_summary'
                AND (month.revision_no = adoption.revision_no OR EXISTS (
                    SELECT 1 FROM payroll_time_month_events confirmed
                    WHERE confirmed.supplier_id = month.supplier_id AND confirmed.time_month_id = month.id
                      AND confirmed.revision_no = month.revision_no AND confirmed.action = 'changed' AND confirmed.reason = ?
                ))",
        );
        $stmt->execute([$importId, $reason, $supplierId, $periodStart, ...$ids, $ordinaryReason]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['employment_id']] = [
                'revision_no' => (int) $row['revision_no'],
                'values' => json_decode($row['values_json'], true, flags: JSON_THROW_ON_ERROR),
                'worked_days' => $row['worked_days'] === null ? null : (int) $row['worked_days'],
            ];
        }

        return $result;
    }

    /** @param array<string,mixed> $source @param array<string,mixed>|null $month */
    private static function sameImportedHours(array $source, ?array $month): bool
    {
        $segments = $month['manual_summary']['segments'] ?? [];
        if (($month['revision_no'] ?? null) !== $source['revision_no'] || count($segments) !== 1) {
            return false;
        }
        $worked = PayrollWorkedTimeSource::fromImportSummary($source);

        return $worked['issues'] === [] && $worked['worked_duration_units'] === $segments[0]['worked_duration_units']
            && $worked['worked_days'] === $segments[0]['worked_days']
            && ($worked['overtime_duration_units'] === $segments[0]['overtime_duration_units']
                || ($worked['overtime_duration_units'] === null && $segments[0]['overtime_duration_units'] === 0));
    }

    /** @param callable():?array{string,string} $callback @return array{string,string}|null */
    private function transactional(callable $callback): ?array
    {
        $pdo = $this->db->pdo();
        $savepoint = $pdo->inTransaction() ? 'attendance_hourly_agreement_' . bin2hex(random_bytes(6)) : null;
        $savepoint === null ? $pdo->beginTransaction() : $pdo->exec("SAVEPOINT {$savepoint}");
        try {
            $result = $callback();
            $savepoint === null ? $pdo->commit() : $pdo->exec("RELEASE SAVEPOINT {$savepoint}");

            return $result;
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $pdo->inTransaction()) {
                if ($savepoint === null) {
                    $pdo->rollBack();
                } else {
                    $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                    $pdo->exec("RELEASE SAVEPOINT {$savepoint}");
                }
            }
            throw $e;
        }
    }

    /** @param list<int> $employmentIds @return array<int,list<array<string,mixed>>> */
    private function agreementTerms(int $supplierId, array $employmentIds, string $start, string $end): array
    {
        if ($employmentIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($employmentIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT terms.employment_id, terms.effective_from, terms.effective_to, terms.remuneration_type,
                    terms.hourly_rate_minor, COALESCE(employment.actual_start_date, employment.start_date) AS started_on,
                    employment.end_date
               FROM payroll_employment_terms terms
               JOIN payroll_employments employment ON employment.supplier_id = terms.supplier_id AND employment.id = terms.employment_id
              WHERE terms.supplier_id = ? AND terms.employment_id IN ({$in})
                AND employment.relation_type IN ('dpp', 'dpc')
                AND terms.effective_from <= ? AND (terms.effective_to IS NULL OR terms.effective_to >= ?)
              ORDER BY terms.employment_id, terms.effective_from",
        );
        $stmt->execute([$supplierId, ...$employmentIds, $end, $start]);
        $groups = $hourly = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['employment_id'];
            $groups[$id][] = $row;
            if ($row['remuneration_type'] === 'hourly') {
                $hourly[$id] = true;
            }
        }

        return array_intersect_key($groups, $hourly);
    }
}
