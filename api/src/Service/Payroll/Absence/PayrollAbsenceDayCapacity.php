<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Time\CzechHolidayCalendar;
use MyInvoice\Service\Payroll\Time\PayrollWorkCalendarSchedule;
use PDO;

final readonly class PayrollAbsenceDayCapacity
{
    private const WORK_CATEGORIES = ['regular', 'overtime'];

    public function __construct(private Connection $db) {}

    /** @param array<string,mixed> $absence */
    public static function partialMinutes(array $absence, string $date): ?int
    {
        $first = $date === $absence['date_from'] ? ($absence['partial_first_minutes'] ?? null) : null;
        $last = $date === $absence['date_to'] ? ($absence['partial_last_minutes'] ?? null) : null;
        if ($first !== null && $last !== null) {
            return min((int) $first, (int) $last);
        }
        return $first !== null || $last !== null ? (int) ($first ?? $last) : null;
    }

    /** @param array<string,mixed> $absence @return array<string,int> */
    public static function partialDays(array $absence): array
    {
        $result = [];
        foreach (array_unique([$absence['date_from'], $absence['date_to']]) as $day) {
            $minutes = self::partialMinutes($absence, $day);
            if ($minutes !== null) {
                $result[$day] = $minutes;
            }
        }
        return $result;
    }

    /** @param list<string> $dates @return array<string,int> */
    public function planned(int $supplierId, int $employmentId, array $dates, bool $lock = false): array
    {
        if ($dates === []) {
            return [];
        }
        $shiftMinutes = [];
        foreach ($this->entries($supplierId, $employmentId, min($dates), max($dates), true, $lock) as $shift) {
            $date = self::localDate($shift);
            if (in_array($date, $dates, true)) {
                $length = strtotime($shift['ends_at_utc'] . ' UTC') - strtotime($shift['starts_at_utc'] . ' UTC');
                $shiftMinutes[$date] = ($shiftMinutes[$date] ?? 0)
                    + max(0, intdiv($length, 60) - (int) $shift['break_minutes']);
            }
        }
        $missing = array_values(array_diff($dates, array_keys($shiftMinutes)));
        $calendar = new PayrollWorkCalendarSchedule($this->db);
        return $shiftMinutes + $calendar->plannedMinutes($supplierId, $employmentId, $missing, true, $lock);
    }

    /** @return array<string,int> */
    public function worked(int $supplierId, int $employmentId, string $from, string $to, bool $lock = false): array
    {
        $manual = $this->db->pdo()->prepare(
            "SELECT period_start FROM payroll_time_months
              WHERE supplier_id = ? AND employment_id = ? AND period_start BETWEEN ? AND ?
                AND work_source <> 'entries'" . ($lock ? ' FOR UPDATE' : ''),
        );
        $manual->execute([$supplierId, $employmentId, substr($from, 0, 7) . '-01', substr($to, 0, 7) . '-01']);
        $archived = array_fill_keys($manual->fetchAll(PDO::FETCH_COLUMN), true);
        return array_filter(
            self::workedByDay($this->entries($supplierId, $employmentId, $from, $to, false, $lock)),
            static fn (string $date): bool => $from <= $date && $date <= $to && !isset($archived[substr($date, 0, 7) . '-01']),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @param list<array<string,mixed>> $entries @return array<string,int> */
    public static function workedByDay(array $entries): array
    {
        $intervalsByDay = [];
        foreach ($entries as $entry) {
            if (!in_array($entry['category'], self::WORK_CATEGORIES, true)) {
                continue;
            }
            $start = strtotime($entry['starts_at_utc'] . ' UTC');
            $end = strtotime($entry['ends_at_utc'] . ' UTC');
            $key = $start . ':' . $end;
            $date = self::localDate($entry);
            $break = max((int) ($entry['break_minutes'] ?? 0), $intervalsByDay[$date][$key][2] ?? 0);
            $intervalsByDay[$date][$key] = [$start, $end, $break];
        }
        $result = [];
        foreach ($intervalsByDay as $date => $intervals) {
            sort($intervals);
            $minutes = 0;
            [$start, $end, $break] = reset($intervals);
            foreach (array_slice($intervals, 1) as [$nextStart, $nextEnd, $nextBreak]) {
                if ($nextStart >= $end) {
                    $minutes += intdiv($end - $start, 60) - $break;
                    [$start, $end, $break] = [$nextStart, $nextEnd, $nextBreak];
                    continue;
                }
                $end = max($end, $nextEnd);
                // Umístění přestávky v překryvu se neeviduje, takže ji nelze bezpečně odečíst.
                $break = 0;
            }
            $result[$date] = $minutes + intdiv($end - $start, 60) - $break;
        }
        return $result;
    }

    /** @param array<string,mixed> $entry */
    public static function localDate(array $entry): string
    {
        return (new \DateTimeImmutable((string) $entry['starts_at_utc'], new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone((string) $entry['timezone_name']))
            ->format('Y-m-d');
    }

    /** @return list<array<string,mixed>> */
    private function entries(int $supplierId, int $employmentId, string $from, string $to, bool $shifts, bool $lock): array
    {
        $table = $shifts ? 'payroll_shifts' : 'payroll_time_entries';
        $category = $shifts ? '' : ', category';
        $status = $shifts
            ? "status = 'published'"
            : "status IN ('draft', 'approved') AND category IN ('regular', 'overtime')";
        $stmt = $this->db->pdo()->prepare(
            "SELECT starts_at_utc, ends_at_utc, timezone_name, break_minutes{$category}
               FROM {$table}
              WHERE supplier_id = ? AND employment_id = ? AND {$status}
                AND starts_at_utc >= ? AND starts_at_utc < ?
              ORDER BY starts_at_utc" . ($lock ? ' FOR UPDATE' : ''),
        );
        $stmt->execute([
            $supplierId,
            $employmentId,
            (new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d'),
            (new \DateTimeImmutable($to))->modify('+2 days')->format('Y-m-d'),
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function activeOnDay(int $supplierId, int $employmentId, string $day): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT absence.id, absence.absence_type, absence.status, absence.date_from, absence.date_to,
                    absence.partial_first_minutes, absence.partial_last_minutes,
                    event.first_day_fully_worked
               FROM payroll_absences absence
               LEFT JOIN payroll_sickness_events event
                 ON event.supplier_id = absence.supplier_id AND event.absence_id = absence.id
              WHERE absence.supplier_id = ? AND absence.employment_id = ?
                AND absence.status IN ('requested', 'approved') AND absence.date_from <= ? AND absence.date_to >= ?
              FOR UPDATE",
        );
        $stmt->execute([$supplierId, $employmentId, $day, $day]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function assertAbsenceDayAllowsWork(int $supplierId, int $employmentId, string $day): void
    {
        $partial = 0;
        $full = false;
        foreach ($this->activeOnDay($supplierId, $employmentId, $day) as $absence) {
            if ($absence['date_from'] === $day && (int) $absence['first_day_fully_worked'] === 1) {
                continue;
            }
            if ($absence['absence_type'] === 'vacation'
                && isset((new CzechHolidayCalendar())->forYear((int) substr($day, 0, 4))[$day])
            ) {
                continue;
            }
            $minutes = self::partialMinutes($absence, $day);
            $full = $full || ($minutes === null && $absence['status'] === 'approved');
            $partial += $minutes ?? 0;
        }
        if ($partial === 0 && !$full) {
            return;
        }
        $worked = $this->worked($supplierId, $employmentId, $day, $day, true)[$day] ?? 0;
        $fund = $this->planned($supplierId, $employmentId, [$day], true)[$day] ?? 0;
        $absenceMinutes = $full ? max($fund, $partial) : $partial;
        if ($absenceMinutes + $worked > $fund) {
            throw new \InvalidArgumentException(self::exceededMessage($day, $fund, $absenceMinutes, $worked));
        }
    }

    public static function exceededMessage(string $date, int $fund, int $absence, int $worked): string
    {
        return sprintf(
            'Dne %s je fond směny %d min, nepřítomnosti %d min a práce %d min. '
            . 'Upravte rozsah nepřítomností nebo docházku.',
            $date,
            $fund,
            $absence,
            $worked,
        );
    }
}
