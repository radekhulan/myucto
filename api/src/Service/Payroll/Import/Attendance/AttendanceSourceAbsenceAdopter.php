<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Import\Attendance;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\Payroll\PayrollAbsenceConflictException;
use MyInvoice\Repository\Payroll\PayrollAbsenceOverlapException;
use MyInvoice\Repository\Payroll\PayrollAbsenceRepository;
use MyInvoice\Repository\Payroll\PayrollInputConflictException;
use MyInvoice\Repository\Payroll\PayrollTimeLockedException;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDayCapacity;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDecisionException;
use MyInvoice\Service\Payroll\Absence\PayrollAbsenceDecisionService;
use MyInvoice\Service\Payroll\Absence\PayrollImportAbsenceCompensationMaterializer;
use MyInvoice\Service\Payroll\Absence\PayrollObstacleKind;
use MyInvoice\Service\Payroll\PayrollAbsenceValidator;

final class AttendanceSourceAbsenceAdopter
{
    public const NOTE_PREFIX = 'Import docházky - schváleno ve zdroji, dávka ';

    private const TYPES = [
        'vacation_hours' => 'vacation',
        'doctor_hours' => PayrollObstacleKind::EMPLOYEE_SIDE_TYPE,
        'unpaid_leave_hours' => 'unpaid_leave',
        'unexcused_hours' => 'unexcused',
    ];

    private const COMPENSATION_CODES = [
        'vacation_hours' => 'NAHRADA_MZDY_DOVOLENA',
        'doctor_hours' => 'NAHRADA_MZDY_PREKAZKY_ZAMESTNANEC',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly PayrollAbsenceRepository $absences,
        private readonly PayrollAbsenceValidator $validator,
        private readonly PayrollAbsenceDayCapacity $capacity,
        private readonly PayrollAbsenceDecisionService $decisions,
    ) {}

    /**
     * @param list<array{person:array<string,mixed>,employment:array<string,mixed>}> $assigned
     * @param array<int,string> $summaryFailures
     * @return array{approved:int,entries:list<array<string,mixed>>}
     */
    public function adopt(int $supplierId, int $importId, string $periodStart, array $assigned, array $summaryFailures, ?int $userId): array
    {
        $period = substr($periodStart, 0, 7);
        $periodEnd = (new \DateTimeImmutable($periodStart))->modify('first day of next month')->format('Y-m-d');
        $result = ['approved' => 0, 'entries' => []];
        $employmentIds = array_values(array_diff(
            array_map(static fn (array $item): int => (int) $item['employment']['employment_id'], $assigned),
            array_keys($summaryFailures),
        ));
        $existing = $employmentIds === [] ? [] : $this->existing($supplierId, $periodStart, $periodEnd, $employmentIds);
        $compensations = $employmentIds === [] ? [] : $this->compensations($supplierId, $periodStart, $employmentIds);
        foreach ($assigned as $item) {
            $employmentId = (int) $item['employment']['employment_id'];
            $person = $item['person'];
            foreach (AttendanceMeaning::SOURCE_APPROVAL_ABSENCES as $meaning) {
                $metric = $person['_metrics'][$meaning] ?? null;
                if ($metric === null || ($metric['millihours'] ?? 0) <= 0) {
                    continue;
                }
                $entry = [
                    'employment_id' => $employmentId,
                    'person' => $person['display_name'],
                    'meaning' => $meaning,
                    'source' => $metric['source'],
                    'absence_id' => null,
                    'date' => null,
                ];
                $days = $metric['absence_days'] ?? [];
                $type = self::TYPES[$meaning] ?? null;
                $sum = array_sum(array_column($days, 'minutes'));
                $dates = array_column($days, 'date');
                if ($days === [] || $sum !== PayrollImportAbsenceCompensationMaterializer::minutes($metric['millihours'])
                    || count($dates) !== count(array_unique($dates))
                    || array_filter($dates, static fn (string $date): bool => !str_starts_with($date, $period . '-')) !== []
                ) {
                    $result['entries'][] = self::exception($entry, 'source_dates_missing', 'Podklad nedokládá všechny jednotlivé dny a jejich hodiny ve zvoleném období. Ověřte rozpis a zadejte nepřítomnost ručně.');
                    continue;
                }
                if ($type === null) {
                    $message = $meaning === 'sick_hours'
                        ? 'Ověřte typ a návaznost DPN, okno náhrady, účast na pojištění a vyloučení souběhu dávky.'
                        : 'Podklad neurčuje všechny podmínky nebo přesný typ nepřítomnosti pro automatické schválení.';
                    foreach ($days as $day) {
                        $result['entries'][] = self::exception(array_replace($entry, ['date' => $day['date'], 'source' => $day['source']]), 'source_type_requires_review', $message);
                    }
                    continue;
                }
                if (isset($summaryFailures[$employmentId])) {
                    $result['entries'][] = self::exception($entry, 'time_summary_failed', $summaryFailures[$employmentId]);
                    continue;
                }
                if (isset($compensations[$employmentId][self::COMPENSATION_CODES[$meaning] ?? ''])) {
                    $result['entries'][] = self::exception($entry, 'compensation_already_entered', 'V tomto měsíci je už zadaný nebo importovaný mzdový vstup pro tuto náhradu. Srovnejte jej s podkladem před zápisem nepřítomnosti.');
                    continue;
                }
                foreach ($days as $day) {
                    $detail = array_replace($entry, ['date' => $day['date'], 'source' => $day['source']]);
                    $prior = self::sameTypeOnDay($existing[$employmentId][$type] ?? [], $day['date']);
                    if ($prior !== null) {
                        if ($prior['status'] === 'approved' && $prior['date_from'] === $day['date']
                            && $prior['date_to'] === $day['date'] && (int) $prior['partial_first_minutes'] === $day['minutes']
                            && str_starts_with((string) $prior['note'], self::NOTE_PREFIX)
                        ) {
                            $result['entries'][] = array_replace($detail, ['absence_id' => (int) $prior['id']])
                                + ['status' => 'already_approved', 'code' => null, 'message' => 'Nepřítomnost už byla převzata a schválena.'];
                        } else {
                            $result['entries'][] = self::exception($detail, 'absence_overlap', 'V tento den je už evidována nepřítomnost stejného druhu. Ověřte její hodiny proti podkladu.');
                        }
                        continue;
                    }
                    try {
                        $id = $this->approveDay($supplierId, $importId, $employmentId, $type, $day, $userId);
                    } catch (PayrollAbsenceOverlapException|PayrollAbsenceConflictException|PayrollTimeLockedException|PayrollInputConflictException|\InvalidArgumentException|\DomainException $e) {
                        $code = match (true) {
                            $e instanceof PayrollAbsenceDecisionException => $e->reasonCode,
                            $e instanceof PayrollAbsenceOverlapException => 'absence_overlap',
                            default => 'absence_approval_failed',
                        };
                        $result['entries'][] = self::exception($detail, $code, $e->getMessage());
                        continue;
                    }
                    ++$result['approved'];
                    $result['entries'][] = array_replace($detail, ['absence_id' => $id])
                        + ['status' => 'approved', 'code' => null, 'message' => 'Nepřítomnost byla zapsána a schválena.'];
                }
            }
        }

        return $result;
    }

    /** @param array{date:string,minutes:int,fund:int,source:string} $day */
    private function approveDay(int $supplierId, int $importId, int $employmentId, string $type, array $day, ?int $userId): int
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SAVEPOINT payroll_attendance_source_day');
        try {
            $absence = $this->absences->create($supplierId, $this->validator->absence([
                'employment_id' => $employmentId,
                'absence_type' => $type,
                'obstacle_kind' => $type === PayrollObstacleKind::EMPLOYEE_SIDE_TYPE ? PayrollObstacleKind::MedicalExamination->value : null,
                'date_from' => $day['date'],
                'date_to' => $day['date'],
                'partial_first_minutes' => $day['minutes'],
                'note' => self::NOTE_PREFIX . $importId,
            ]), $userId);
            $fund = $this->capacity->planned($supplierId, $employmentId, [$day['date']])[$day['date']] ?? 0;
            if ($fund !== $day['fund'] || $day['minutes'] > $fund) {
                throw new \InvalidArgumentException('Doložené minuty neodpovídají dostupnému fondu dne. Zkontrolujte rozvrh a hodiny nepřítomnosti.');
            }
            $id = (int) $absence['id'];
            $this->decisions->decide($supplierId, $id, (int) $absence['row_version'], 'approved', [], $userId, true);
            $pdo->exec('RELEASE SAVEPOINT payroll_attendance_source_day');

            return $id;
        } catch (\Throwable $e) {
            if (!TransactionFailure::rollbackIfAborted($pdo, $e) && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK TO SAVEPOINT payroll_attendance_source_day');
                $pdo->exec('RELEASE SAVEPOINT payroll_attendance_source_day');
            }
            throw $e;
        }
    }

    /** @param list<int> $employmentIds @return array<int,array<string,list<array<string,mixed>>>> */
    private function existing(int $supplierId, string $periodStart, string $periodEnd, array $employmentIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($employmentIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, employment_id, absence_type, status, date_from, date_to, partial_first_minutes, note
               FROM payroll_absences
              WHERE supplier_id = ? AND employment_id IN ({$placeholders})
                AND date_from < ? AND date_to >= ? AND status IN ('requested', 'approved')
              FOR UPDATE",
        );
        $stmt->execute([$supplierId, ...$employmentIds, $periodEnd, $periodStart]);
        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['employment_id']][$row['absence_type']][] = $row;
        }

        return $result;
    }

    /** @param list<int> $employmentIds @return array<int,array<string,true>> */
    private function compensations(int $supplierId, string $periodStart, array $employmentIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($employmentIds), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT input.employment_id, component.code
               FROM payroll_inputs input
               JOIN payroll_component_definitions component ON component.supplier_id = input.supplier_id AND component.id = input.component_id
              WHERE input.supplier_id = ? AND input.period_start = ? AND input.employment_id IN ({$placeholders})
                AND input.status <> 'cancelled' AND (input.source_kind <> 'absence' OR input.external_id LIKE ?)
                AND component.code IN (?, ?)
              FOR UPDATE",
        );
        $stmt->execute([$supplierId, $periodStart, ...$employmentIds, PayrollImportAbsenceCompensationMaterializer::EXTERNAL_ID_PREFIX . '%', ...array_values(self::COMPENSATION_CODES)]);
        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['employment_id']][$row['code']] = true;
        }

        return $result;
    }

    /** @param list<array<string,mixed>> $absences @return array<string,mixed>|null */
    private static function sameTypeOnDay(array $absences, string $day): ?array
    {
        foreach ($absences as $absence) {
            if ($absence['date_from'] <= $day && $absence['date_to'] >= $day) {
                return $absence;
            }
        }

        return null;
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private static function exception(array $entry, string $code, string $message): array
    {
        return $entry + ['status' => 'error', 'code' => $code, 'message' => $message];
    }
}
