<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollAbsenceOverlapException;
use MyInvoice\Service\Payroll\Time\CzechHolidayCalendar;
use MyInvoice\Service\Payroll\Time\PayrollWorkCalendarSchedule;
use PDO;

final readonly class PayrollAbsenceApprovalWarnings
{
    public function __construct(private Connection $db) {}

    /**
     * @param array<string,mixed> $absence schválená nepřítomnost
     * @return list<array{code:string,message:string,path:string}>
     */
    public function forApproved(int $supplierId, array $absence): array
    {
        $employmentId = (int) ($absence['employment_id'] ?? 0);
        $from = (string) ($absence['date_from'] ?? '');
        $to = (string) ($absence['date_to'] ?? $from);
        if ($employmentId <= 0 || $from === '') {
            return [];
        }
        $warnings = [];

        $manual = $this->db->pdo()->prepare(
            "SELECT period_start FROM payroll_time_months FORCE INDEX (uq_payroll_time_month_period)
              WHERE supplier_id = ? AND employment_id = ? AND period_start >= ? AND period_start <= ?
                AND work_source = 'manual_summary'",
        );
        $manual->execute([$supplierId, $employmentId, substr($from, 0, 7) . '-01', substr($to, 0, 7) . '-01']);
        $manualPeriods = array_fill_keys($manual->fetchAll(PDO::FETCH_COLUMN), true);
        if ($manualPeriods !== []) {
            $warnings[] = [
                'code' => 'absence_manual_work_time_unverifiable',
                'message' => 'Ruční měsíční souhrn neuvádí odpracované dny. Souběh nepřítomnosti a práce ověřte podle podkladů.',
                'path' => '/payroll/time?employment=' . $employmentId . '&period=' . substr($from, 0, 7),
            ];
        }

        $days = array_map(
            static fn (string $day): string => (new \DateTimeImmutable($day))->format('j. n.'),
            $this->workConflictDays($supplierId, $absence),
        );
        if ($days !== []) {
            $warnings[] = [
                'code' => 'absence_overlaps_worked_time',
                'message' => sprintf(
                    'Zapsaná práce a nepřítomnost na %s se nevejdou do fondu směny. '
                    . 'Opravte docházku (Mzdy → Pracovní doba) nebo rozsah nepřítomnosti.',
                    implode(', ', $days),
                ),
                'path' => '/payroll/time?employment=' . $employmentId . '&period=' . substr($from, 0, 7),
            ];
        }

        // DPN-04: náhrada mzdy podle § 192 ZP je povinnost zaměstnavatele v trvajícím
        // vztahu. Okno se koncem vztahu ořízne samo, účetní to ale musí vědět, protože
        // za další dny už nic nevyplácí ani nehlásí.
        if (in_array($absence['absence_type'] ?? null, ['dpn', 'quarantine'], true)) {
            $end = $this->db->pdo()->prepare(
                'SELECT end_date, employee_id FROM payroll_employments WHERE supplier_id = ? AND id = ?',
            );
            $end->execute([$supplierId, $employmentId]);
            $employment = $end->fetch(PDO::FETCH_ASSOC);
            $endDate = is_array($employment) ? $employment['end_date'] : null;
            if (is_string($endDate) && $endDate < $to) {
                $warnings[] = [
                    'code' => 'sickness_beyond_employment_end',
                    'message' => sprintf(
                        'Neschopnost trvá i po skončení pracovního vztahu (%s). Náhrada mzdy se počítá '
                        . 'nejvýš do tohoto dne; za další dny ji zaměstnavatel neposkytuje.',
                        (new \DateTimeImmutable($endDate))->format('j. n. Y'),
                    ),
                    'path' => '/payroll/people/' . (int) $employment['employee_id'],
                ];
            }
        }

        $runs = $this->db->pdo()->prepare(
            "SELECT DISTINCT DATE_FORMAT(run.period_start, '%Y-%m') AS period
               FROM payroll_runs run
              WHERE run.supplier_id = ?
                AND run.status <> 'cancelled'
                AND run.period_start BETWEEN DATE_FORMAT(?, '%Y-%m-01') AND ?
                AND EXISTS (
                    SELECT 1 FROM payroll_run_revisions revision
                     WHERE revision.supplier_id = run.supplier_id AND revision.run_id = run.id
                       AND revision.status = 'approved'
                )
                AND NOT EXISTS (
                    SELECT 1 FROM payroll_run_revisions open_revision
                     WHERE open_revision.supplier_id = run.supplier_id AND open_revision.run_id = run.id
                       AND open_revision.status NOT IN ('approved', 'superseded', 'abandoned')
                )
              ORDER BY period",
        );
        $runs->execute([$supplierId, $from, $to]);
        foreach ($runs->fetchAll(PDO::FETCH_COLUMN) as $period) {
            [$year, $month] = explode('-', (string) $period);
            $warnings[] = [
                'code' => 'absence_in_approved_run',
                'message' => sprintf(
                    'Mzdový běh za %d/%s je už schválený. Nepřítomnost se do výplaty promítne až opravnou '
                    . 'revizí: v Mzdových bězích otevřete opravu, obnovte podklady a přepočítejte.',
                    (int) $month,
                    $year,
                ),
                'path' => '/payroll/runs?period=' . $period,
            ];
        }

        return $warnings;
    }

    /** @param array<string,mixed> $absence */
    public function assertNoWorkConflict(int $supplierId, array $absence): void
    {
        $days = $this->workConflictDays($supplierId, $absence, true);
        if ($days !== []) {
            throw new PayrollAbsenceOverlapException(
                message: 'Zapsaná práce a nepřítomnost se nevejdou do fondu směny (' . implode(', ', $days) . '). '
                    . 'Zkontrolujte docházku a rozsah nepřítomnosti. U DPN ověřte, zda byl první den odpracován celý.',
            );
        }
    }

    /** @param array<string,mixed> $absence @return list<string> */
    private function workConflictDays(int $supplierId, array $absence, bool $lock = false): array
    {
        $employmentId = (int) $absence['employment_id'];
        $capacity = new PayrollAbsenceDayCapacity($this->db);
        $worked = $capacity->worked($supplierId, $employmentId, $absence['date_from'], $absence['date_to'], $lock);
        if ($worked === []) {
            return [];
        }

        if (($absence['absence_type'] ?? null) === 'vacation') {
            $worked = array_diff_key($worked, PayrollWorkCalendarSchedule::holidaysBetween(
                new CzechHolidayCalendar(),
                $absence['date_from'],
                $absence['date_to'],
            ));
        }
        if (in_array($absence['absence_type'] ?? null, ['dpn', 'quarantine'], true) && isset($absence['id'])) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT first_day_fully_worked FROM payroll_sickness_events WHERE supplier_id = ? AND absence_id = ?',
            );
            $stmt->execute([$supplierId, $absence['id']]);
            if ((int) $stmt->fetchColumn() === 1) {
                unset($worked[$absence['date_from']]);
            }
        }

        $partialDays = array_intersect_key(PayrollAbsenceDayCapacity::partialDays($absence), $worked);
        $fund = $capacity->planned($supplierId, $employmentId, array_keys($partialDays), $lock);
        $conflicts = [];
        foreach ($worked as $day => $work) {
            if ($work <= 0) {
                continue;
            }
            if (!isset($partialDays[$day])) {
                $conflicts[] = $day;
                continue;
            }
            $absent = 0;
            $hasCurrent = false;
            foreach ($capacity->activeOnDay($supplierId, $employmentId, $day) as $active) {
                $absent += PayrollAbsenceDayCapacity::partialMinutes($active, $day) ?? ($fund[$day] ?? 0);
                $hasCurrent = $hasCurrent || (int) ($active['id'] ?? 0) === (int) ($absence['id'] ?? -1);
            }
            if (!$hasCurrent) {
                $absent += $partialDays[$day];
            }
            if ($absent + $work > ($fund[$day] ?? 0)) {
                $conflicts[] = $day;
            }
        }
        sort($conflicts);
        return $conflicts;
    }

}
