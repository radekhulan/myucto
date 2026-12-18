<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Time;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Kolik by zaměstnanec podle rozvrhu v daný den odpracoval.
 *
 * Odpověď na tuhle otázku potřebují dvě různá místa (svátek v absenci podle
 * § 219 a § 192 ZP, svátek jako výkon práce pro nárok na dovolenou podle § 348
 * odst. 1 písm. d) ZP) a musí ji dostat stejnou — jinak by tentýž svátek jednou
 * dovolenou nespotřeboval o osm hodin a podruhé do nároku přidal o šest.
 *
 * Zdrojem je týdenní rozvrh kalendáře, ne `payroll_calendar_days`: fond pracovní
 * doby ukládá svátku plánovaných nula minut právě proto, že se ve svátek
 * nepracuje, takže délku odpadlé směny drží jen rozvrh. Kde rozvrh není, vrací
 * se pro daný den nula a volající den vynechá — vymyslet si směnu je horší než
 * ji přiznat až po doplnění kalendáře.
 */
final class PayrollWorkCalendarSchedule
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<string> $dates ISO data (Y-m-d)
     * @return array<string,int> datum => plánované minuty (jen kladné)
     */
    public function plannedMinutes(int $supplierId, int $employmentId, array $dates, bool $dailyOverrides = false, bool $lock = false): array
    {
        if ($dates === [] || !$this->db->hasTable('payroll_work_calendars')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, valid_from, valid_to, week_pattern
               FROM payroll_work_calendars
              WHERE supplier_id = ? AND employment_id = ?
                AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
              ORDER BY valid_from DESC, id DESC' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $employmentId, max($dates), min($dates)]);
        $versions = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $overrides = [];
        if ($dailyOverrides && $versions !== []) {
            $ids = array_column($versions, 'id');
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $days = $this->db->pdo()->prepare(
                "SELECT calendar_id, day_date, planned_minutes
                   FROM payroll_calendar_days
                  WHERE supplier_id = ? AND calendar_id IN ({$placeholders})
                    AND day_date BETWEEN ? AND ? AND day_kind <> 'holiday'" . ($lock ? ' FOR UPDATE' : ''),
            );
            $days->execute([$supplierId, ...$ids, min($dates), max($dates)]);
            foreach ($days->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $overrides[$row['calendar_id']][$row['day_date']] = (int) $row['planned_minutes'];
            }
        }
        foreach ($versions as &$version) {
            $version['week_pattern'] = json_decode($version['week_pattern'], true);
        }
        unset($version);

        $minutes = [];
        foreach ($dates as $date) {
            foreach ($versions as $version) {
                if ($date < $version['valid_from'] || ($version['valid_to'] !== null && $date > $version['valid_to'])) {
                    continue;
                }
                $weekday = (int) (new \DateTimeImmutable($date))->format('N');
                $planned = $overrides[$version['id']][$date] ?? $version['week_pattern'][$weekday] ?? 0;
                if (is_int($planned) && ($planned > 0 || $dailyOverrides)) {
                    $minutes[$date] = $planned;
                }
                break;
            }
        }

        return $minutes;
    }

    /**
     * @param list<string> $dates
     * @param array<string,mixed> $holidays
     * @return array<string,array{work:int,holiday:int}> datum => minuty, včetně volna
     */
    public function regularDays(int $supplierId, int $employmentId, array $dates, array $holidays): array
    {
        if ($dates === [] || !$this->db->hasTable('payroll_work_calendars')) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, valid_from, valid_to, week_pattern, schedule_type
               FROM payroll_work_calendars
              WHERE supplier_id = ? AND employment_id = ?
                AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
              ORDER BY valid_from DESC, id DESC'
        );
        $stmt->execute([$supplierId, $employmentId, max($dates), min($dates)]);
        $versions = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if ($versions === []) {
            return [];
        }

        $ids = array_column($versions, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT calendar_id, day_date, day_kind, planned_minutes
               FROM payroll_calendar_days
              WHERE supplier_id = ? AND calendar_id IN ({$placeholders})
                AND day_date BETWEEN ? AND ?"
        );
        $stmt->execute([$supplierId, ...$ids, min($dates), max($dates)]);
        $overrides = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $overrides[$row['calendar_id']][$row['day_date']] = $row;
        }
        foreach ($versions as &$version) {
            $version['week_pattern'] = json_decode($version['week_pattern'], true);
        }
        unset($version);

        $days = [];
        foreach ($dates as $date) {
            foreach ($versions as $version) {
                if ($date < $version['valid_from'] || ($version['valid_to'] !== null && $date > $version['valid_to'])) {
                    continue;
                }
                if ($version['schedule_type'] !== 'regular') {
                    break;
                }
                $weekday = (int) (new \DateTimeImmutable($date))->format('N');
                $planned = (int) ($version['week_pattern'][$weekday] ?? 0);
                $override = $overrides[$version['id']][$date] ?? null;
                $holiday = isset($holidays[$date]);
                $kind = $override['day_kind'] ?? ($holiday ? 'holiday' : 'workday');
                $minutes = (int) ($override['planned_minutes'] ?? $planned);
                $days[$date] = [
                    'work' => $kind === 'workday' ? $minutes : 0,
                    'holiday' => $holiday && $kind === 'holiday' ? $planned : 0,
                ];
                break;
            }
        }

        return $days;
    }

    /**
     * Svátky v uzavřeném rozsahu dat.
     *
     * @return array<string,array{code:string,name:string}>
     */
    public static function holidaysBetween(
        CzechHolidayCalendar $calendar,
        string $from,
        string $to,
    ): array {
        if ($to < $from) {
            return [];
        }
        $holidays = [];
        for ($year = (int) substr($from, 0, 4); $year <= (int) substr($to, 0, 4); $year++) {
            foreach ($calendar->forYear($year) as $date => $holiday) {
                if ($date >= $from && $date <= $to) {
                    $holidays[$date] = $holiday;
                }
            }
        }
        ksort($holidays);

        return $holidays;
    }
}
