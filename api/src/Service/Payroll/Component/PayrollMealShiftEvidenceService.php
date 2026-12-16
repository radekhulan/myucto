<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Component;

use MyInvoice\Repository\Payroll\PayrollMealShiftEvidenceRepository;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetDomain;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetException;
use MyInvoice\Service\Payroll\Ruleset\PayrollRulesetProvider;

/**
 * Kolik osvobozených příspěvků na stravování za měsíc VZNIKLO — a čím je to doložené.
 *
 * Doslovné znění § 6 odst. 9 písm. b) ZDP účinné pro rok 2026 dává tři podmínky
 * a dvě větve. Podmínky jsou:
 *
 *  1. příspěvek je poskytnut „za jednu směnu podle jiného právního předpisu",
 *  2. „během této směny zaměstnanec vykonával práci alespoň 3 hodiny",
 *  3. „nevznikl mu během této směny nárok na stravné v rámci cestovních náhrad".
 *
 * Druhý příspěvek téže směny má vlastní, stejně vysoký limit, ale jen tehdy,
 * „pokud její délka V ÚHRNU S PŘESTÁVKOU v práci povinně poskytovanou
 * zaměstnavatelem … je delší než 11 hodin". Nerovnost je tu OSTRÁ („delší než"),
 * na rozdíl od „alespoň 3 hodiny", které je neostré — a měří se HRUBÝ interval
 * směny, protože zákon přestávku výslovně přičítá.
 *
 * Druhá větev platí pro zaměstnance, „jejíž výkon není rozvržen na směny podle
 * jiného právního předpisu". Tam je jednotkou KALENDÁŘNÍ DEN a podmínka druhého
 * příspěvku zní jinak: „pokud během tohoto dne zaměstnanec vykonával práci
 * alespoň 11 hodin", tedy NEOSTŘE a o odpracované době, ne o délce intervalu.
 * Větev je explicitní vlastností pracovního vztahu. Absence publikovaného
 * rozvrhu sama o sobě nikdy nesmí změnit právní režim na kalendářní dny.
 *
 * ── Fail-closed ────────────────────────────────────────────────────────────────
 * Nárok se nikdy neodhaduje z úvazku ani z počtu pracovních dnů. Není-li docházka
 * měsíce UZAVŘENÁ, je počet nároků jen mezistav a {@see PayrollMealShiftEntitlement}
 * ho označí za nedoložený — schválení mzdového vstupu na něm stojí a hláška
 * pojmenuje, co chybí. Uzavřená docházka bez jediné odpracované směny naopak
 * doložený podklad JE: znamená nula nároků, tedy celý příspěvek zdanitelný.
 */
final class PayrollMealShiftEvidenceService
{
    /** Osoba u zaměstnavatele nemá jediný pracovní vztah. */
    public const MISSING_EMPLOYMENT = 'employment_missing';

    /** Docházka měsíce není uzavřená, počet směn tedy ještě není podklad. */
    public const MISSING_ATTENDANCE_MONTH = 'attendance_month_open';

    /**
     * Za období není evidovaná docházka VŮBEC — ani měsíc, ani směna, ani
     * odpracovaný čas. Nula nároků by tu byla tvrzení, ne zjištění.
     */
    public const MISSING_ATTENDANCE = 'attendance_missing';

    /** Měsíční souhrn nedokládá dobu jednotlivých směn ani dnů. */
    public const MANUAL_WORK_SOURCE_REQUIRES_REVIEW = 'manual_work_source_requires_review';

    /** Směnový režim má odpracovaný čas, ale chybí publikovaný rozvrh. */
    public const MISSING_SHIFT_SCHEDULE = 'shift_schedule_missing';

    /** Kalendářní režim je v rozporu s publikovanými směnami. */
    public const MEAL_BASIS_CONFLICT = 'meal_basis_conflict';

    /** Přestávku v intervalu přes půlnoc nelze bez další evidence přiřadit ke dni. */
    public const CALENDAR_DAY_BREAK_ALLOCATION_MISSING = 'calendar_day_break_allocation_missing';

    public function __construct(
        private readonly PayrollMealShiftEvidenceRepository $repository,
        private readonly PayrollRulesetProvider $rulesets,
    ) {}

    /**
     * @throws PayrollRulesetException když ruleset pro období netvrdí meze
     */
    public function forPeriod(
        int $supplierId,
        int $employeeId,
        string $periodStart,
    ): PayrollMealShiftEntitlement {
        $minimumWork = $this->minutes($periodStart, 'benefit_exemption.meal.minimum_work_minutes');
        $secondShift = $this->minutes(
            $periodStart,
            'benefit_exemption.meal.second_contribution_shift_minutes',
        );
        $secondDay = $this->minutes(
            $periodStart,
            'benefit_exemption.meal.second_contribution_day_minutes',
        );

        $employments = $this->repository->employments($supplierId, $employeeId, $periodStart);
        if ($employments === []) {
            return new PayrollMealShiftEntitlement(
                $periodStart,
                PayrollMealShiftEntitlement::BASIS_SHIFT,
                0,
                0,
                false,
                [self::MISSING_EMPLOYMENT],
            );
        }
        $ids = array_map(
            static fn (array $employment): int => $employment['employment_id'],
            $employments,
        );

        $shiftRows = $this->repository->shifts($supplierId, $ids, $periodStart);
        $shifts = $this->inPeriod($shiftRows, $periodStart);
        $overnightShifts = array_values(array_filter(
            $shiftRows,
            fn (array $shift): bool => $this->localDay($shift) < $periodStart,
        ));
        $worked = $this->repository->workedIntervals($supplierId, $ids, $periodStart);
        $trips = $this->repository->mealAllowanceTrips($supplierId, $ids, $periodStart);
        $companyMinimum = $this->repository->companyMinimumWorkMinutes($supplierId);
        $companyMinimum = $companyMinimum === null ? null : max($minimumWork, $companyMinimum);

        $qualifying = 0;
        $second = 0;
        $companyCount = 0;
        $bases = [];
        $missing = [];
        $conflictingEmployments = [];
        foreach ($employments as $employment) {
            $employmentId = $employment['employment_id'];
            $periodBasis = $this->basisOn($employment, max($periodStart, $employment['start_date']));
            $employmentBases = [$periodBasis => true];
            foreach ($employment['basis_versions'] as $version) {
                if ($version['from'] >= $periodStart) {
                    $employmentBases[$version['basis']] = true;
                }
            }
            $bases += $employmentBases;

            if ($employment['work_source'] === 'manual_summary') {
                $missing[self::MANUAL_WORK_SOURCE_REQUIRES_REVIEW] = true;
                continue;
            }

            $employmentShifts = $this->forEmployment($shifts, $employmentId);
            $employmentWorked = $this->forEmployment($worked, $employmentId);
            $mealInstants = $this->mealAllowanceInstants($this->forEmployment($trips, $employmentId));
            $shiftModeShifts = array_values(array_filter(
                $employmentShifts,
                fn (array $shift): bool => $this->basisOn($employment, $this->localDay($shift))
                    === PayrollMealShiftEntitlement::BASIS_SHIFT,
            ));
            if ($employment['month_status'] === null) {
                $missing[self::MISSING_ATTENDANCE] = true;
            } elseif ($employment['month_status'] !== 'approved') {
                $missing[self::MISSING_ATTENDANCE_MONTH] = true;
            }

            if (count($shiftModeShifts) !== count($employmentShifts)) {
                $conflictingEmployments[] = $employmentId;
                if ($employment['month_status'] !== null) {
                    $missing[self::MEAL_BASIS_CONFLICT] = true;
                }
            }
            if (isset($employmentBases[PayrollMealShiftEntitlement::BASIS_SHIFT])) {
                if ($employment['month_status'] !== null && $shiftModeShifts === []) {
                    foreach ($this->inPeriod($employmentWorked, $periodStart) as $entry) {
                        if ($this->basisOn($employment, $this->localDay($entry)) === PayrollMealShiftEntitlement::BASIS_SHIFT) {
                            $missing[self::MISSING_SHIFT_SCHEDULE] = true;
                            break;
                        }
                    }
                }
                [$first, $again, $company] = $this->byShift(
                    $shiftModeShifts,
                    $employmentWorked,
                    $mealInstants,
                    $minimumWork,
                    $secondShift,
                    $companyMinimum,
                );
                $qualifying += $first;
                $second += $again;
                $companyCount += $company;
            }
            if (isset($employmentBases[PayrollMealShiftEntitlement::BASIS_CALENDAR_DAY])) {
                if ($this->hasAmbiguousCalendarDayBreak($employment, $employmentWorked, $periodStart)) {
                    if ($employment['month_status'] !== null) {
                        $missing[self::CALENDAR_DAY_BREAK_ALLOCATION_MISSING] = true;
                    }
                    continue;
                }
                [$first, $again, $company] = $this->byCalendarDay(
                    $employment,
                    $employmentWorked,
                    $mealInstants,
                    [...$shiftModeShifts, ...$this->forEmployment($overnightShifts, $employmentId)],
                    $minimumWork,
                    $secondDay,
                    $periodStart,
                    $companyMinimum,
                );
                $qualifying += $first;
                $second += $again;
                $companyCount += $company;
            }
        }

        $basis = count($bases) === 1 ? (string) array_key_first($bases) : PayrollMealShiftEntitlement::BASIS_MIXED;

        return new PayrollMealShiftEntitlement(
            $periodStart,
            $basis,
            $qualifying,
            $second,
            $missing === [],
            array_keys($missing),
            $companyMinimum,
            $companyCount,
            $conflictingEmployments,
        );
    }

    /** @param array<string,mixed> $employment */
    private function basisOn(array $employment, string $day): string
    {
        foreach ($employment['basis_versions'] as $version) {
            if ($version['from'] <= $day && ($version['to'] === null || $version['to'] >= $day)) {
                return $version['basis'];
            }
        }

        return $employment['meal_entitlement_basis'];
    }

    /**
     * @template T of array{employment_id:int, ...}
     * @param list<T> $rows
     * @return list<T>
     */
    private function forEmployment(array $rows, int $employmentId): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['employment_id'] === $employmentId,
        ));
    }

    /**
     * Větev směn. Odpracovaná doba se směně přiřazuje PRŮNIKEM intervalů a
     * přestávka se odečítá celá — kdyby část přestávky ležela mimo směnu, výsledek
     * je nižší, tedy ve prospěch zdanění. Odhadovat opačným směrem se u osvobození
     * nesmí.
     *
     * @param list<array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}> $shifts
     * @param list<array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}> $worked
     * @param list<int> $mealInstants
     * @return array{int,int,int}
     */
    private function byShift(
        array $shifts,
        array $worked,
        array $mealInstants,
        int $minimumWork,
        int $secondShift,
        ?int $companyMinimum,
    ): array {
        $qualifying = 0;
        $second = 0;
        $companyCount = 0;
        foreach ($shifts as $shift) {
            [$start, $end] = $this->bounds($shift);
            if ($this->mealAllowanceArisesWithin($start, $end, $mealInstants)) {
                continue;
            }
            $intervals = [];
            foreach ($worked as $entry) {
                [$entryStart, $entryEnd] = $this->bounds($entry);
                $from = max($start, $entryStart);
                $to = min($end, $entryEnd);
                if ($to > $from) {
                    $intervals[] = [$from, $to, $entry['break_minutes'], $entryStart, $entryEnd];
                }
            }
            $minutes = $this->workedMinutes($intervals);
            if ($minutes < $minimumWork) {
                continue;
            }
            ++$qualifying;
            $hasSecond = intdiv($end - $start, 60) > $secondShift;
            $second += (int) $hasSecond;
            if ($companyMinimum !== null && $minutes >= $companyMinimum) {
                $companyCount += 1 + (int) $hasSecond;
            }
        }

        return [$qualifying, $second, $companyCount];
    }

    /**
     * Větev kalendářních dnů — výkon práce není rozvržen na směny.
     *
     * @param array<string,mixed> $employment
     * @param list<array{starts_at_utc:string, ends_at_utc:string}> $shifts
     * @param list<array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}> $worked
     * @param list<int> $mealInstants
     * @return array{int,int,int}
     */
    private function byCalendarDay(
        array $employment,
        array $worked,
        array $mealInstants,
        array $shifts,
        int $minimumWork,
        int $secondDay,
        string $periodStart,
        ?int $companyMinimum,
    ): array {
        /** @var array<string,list<array{int,int,int,int,int}>> $days */
        $days = [];
        /** @var array<string,bool> $tripDays */
        $tripDays = [];
        foreach ($worked as $entry) {
            [$entryStart, $entryEnd] = $this->bounds($entry);
            foreach ($this->calendarDaySegments($entry) as [$day, $start, $end]) {
                if (substr($day, 0, 7) !== substr($periodStart, 0, 7)
                    || $this->basisOn($employment, $day) !== PayrollMealShiftEntitlement::BASIS_CALENDAR_DAY
                ) {
                    continue;
                }
                foreach ($this->outsideShifts($start, $end, $shifts) as [$from, $to]) {
                    $days[$day][] = [$from, $to, $entry['break_minutes'], $entryStart, $entryEnd];
                }
                $dayStart = new \DateTimeImmutable($day, new \DateTimeZone($entry['timezone_name']));
                if ($this->mealAllowanceArisesWithin(
                    $dayStart->getTimestamp(),
                    $dayStart->modify('+1 day')->getTimestamp(),
                    $mealInstants,
                )) {
                    $tripDays[$day] = true;
                }
            }
        }
        $qualifying = 0;
        $second = 0;
        $companyCount = 0;
        foreach ($days as $day => $intervals) {
            $minutes = $this->workedMinutes($intervals);
            if (isset($tripDays[$day]) || $minutes < $minimumWork) {
                continue;
            }
            ++$qualifying;
            $hasSecond = $minutes >= $secondDay;
            $second += (int) $hasSecond;
            if ($companyMinimum !== null && $minutes >= $companyMinimum) {
                $companyCount += 1 + (int) $hasSecond;
            }
        }

        return [$qualifying, $second, $companyCount];
    }

    /**
     * @param list<array{starts_at_utc:string, ends_at_utc:string}> $shifts
     * @return list<array{int,int}>
     */
    private function outsideShifts(int $start, int $end, array $shifts): array
    {
        $segments = [[$start, $end]];
        foreach ($shifts as $shift) {
            [$shiftStart, $shiftEnd] = $this->bounds($shift);
            $remaining = [];
            foreach ($segments as [$from, $to]) {
                if ($to <= $shiftStart || $from >= $shiftEnd) {
                    $remaining[] = [$from, $to];
                    continue;
                }
                if ($from < $shiftStart) {
                    $remaining[] = [$from, $shiftStart];
                }
                if ($shiftEnd < $to) {
                    $remaining[] = [$shiftEnd, $to];
                }
            }
            $segments = $remaining;
        }

        return $segments;
    }

    /** @param list<array{int,int,int,int,int}> $intervals */
    private function workedMinutes(array $intervals): int
    {
        sort($intervals);
        $coveredSeconds = 0;
        $coveredTo = null;
        $breaks = [];
        foreach ($intervals as [$from, $to, $breakMinutes, $entryFrom, $entryTo]) {
            $coveredSeconds += max(0, $to - max($from, $coveredTo ?? $from));
            $coveredTo = max($coveredTo ?? $to, $to);
            $entryKey = $entryFrom . ':' . $entryTo;
            $breaks[$entryKey] = max($breaks[$entryKey] ?? 0, $breakMinutes);
        }

        return max(0, intdiv($coveredSeconds, 60) - array_sum($breaks));
    }

    /**
     * Rozpad jednoho UTC intervalu po místních kalendářních dnech.
     *
     * Interval přes půlnoc s přestávkou sem nesmí projít: bez přesnější evidence
     * nelze určit, kterému dni se má přestávka odečíst, a caller ho proto označí
     * jako nedoložený podklad.
     *
     * @param array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int} $entry
     * @return list<array{0:string,1:int,2:int}>
     */
    private function calendarDaySegments(array $entry): array
    {
        $zone = new \DateTimeZone($entry['timezone_name']);
        $utc = new \DateTimeZone('UTC');
        $cursor = (new \DateTimeImmutable($entry['starts_at_utc'], $utc))->setTimezone($zone);
        $end = (new \DateTimeImmutable($entry['ends_at_utc'], $utc))->setTimezone($zone);
        $segments = [];
        while ($cursor < $end) {
            $nextMidnight = $cursor->modify('tomorrow')->setTime(0, 0);
            $segmentEnd = $nextMidnight < $end ? $nextMidnight : $end;
            $startTimestamp = $cursor->getTimestamp();
            $endTimestamp = $segmentEnd->getTimestamp();
            $segments[] = [
                $cursor->format('Y-m-d'),
                $startTimestamp,
                $endTimestamp,
            ];
            $cursor = $segmentEnd;
        }

        return $segments;
    }

    /**
     * @param array<string,mixed> $employment
     * @param list<array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}> $worked
     */
    private function hasAmbiguousCalendarDayBreak(array $employment, array $worked, string $periodStart): bool
    {
        foreach ($worked as $entry) {
            if ($entry['break_minutes'] <= 0) {
                continue;
            }
            $segments = $this->calendarDaySegments($entry);
            if (count($segments) < 2) {
                continue;
            }
            foreach ($segments as [$day]) {
                if (substr($day, 0, 7) === substr($periodStart, 0, 7)
                    && $this->basisOn($employment, $day) === PayrollMealShiftEntitlement::BASIS_CALENDAR_DAY
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Zúžení na kalendářní měsíc podle MÍSTNÍHO začátku intervalu.
     *
     * Rozhoduje místní zóna uložená u záznamu, ne UTC — „směna" i „kalendářní den"
     * jsou v zákoně místní pojmy a noční směna z 31. na 1. patří do měsíce, ve
     * kterém začala.
     *
     * @param list<array{employment_id:int, starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}> $rows
     * @return list<array{employment_id:int, starts_at_utc:string, ends_at_utc:string, timezone_name:string, break_minutes:int}>
     */
    private function inPeriod(array $rows, string $periodStart): array
    {
        $period = substr($periodStart, 0, 7);

        return array_values(array_filter(
            $rows,
            fn (array $row): bool => substr($this->localDay($row), 0, 7) === $period,
        ));
    }

    /** @param array{starts_at_utc:string, timezone_name:string} $row */
    private function localDay(array $row): string
    {
        return (new \DateTimeImmutable($row['starts_at_utc'], new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($row['timezone_name']))
            ->format('Y-m-d');
    }

    /**
     * @param array{starts_at_utc:string, ends_at_utc:string} $row
     * @return array{0:int,1:int}
     */
    private function bounds(array $row): array
    {
        $utc = new \DateTimeZone('UTC');

        return [
            (new \DateTimeImmutable($row['starts_at_utc'], $utc))->getTimestamp(),
            (new \DateTimeImmutable($row['ends_at_utc'], $utc))->getTimestamp(),
        ];
    }

    /**
     * @param list<array{starts_at_utc:string, ends_at_utc:string, timezone_name:string, meal_days:mixed}> $trips
     * @return list<int>
     */
    private function mealAllowanceInstants(array $trips): array
    {
        $instants = [];
        foreach ($trips as $trip) {
            $days = $trip['meal_days'];
            if (!is_array($days) || $days === [] || !array_is_list($days)) {
                throw new PayrollMealAllocationException('Ve vyúčtování pracovní cesty chybí rozpis stravného po dnech.');
            }
            [$departure, $arrival] = $this->bounds($trip);
            $zone = new \DateTimeZone($trip['timezone_name']);
            $start = (new \DateTimeImmutable('@' . $departure))->setTimezone($zone);
            foreach ($days as $day) {
                $date = is_array($day) ? ($day['date'] ?? null) : null;
                $amount = is_array($day) ? ($day['entitlement_minor'] ?? null) : null;
                if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !is_int($amount) || $amount < 0) {
                    throw new PayrollMealAllocationException('Zkontrolujte rozpis stravného ve vyúčtování pracovní cesty.');
                }
                if ($amount === 0) {
                    continue;
                }
                $minutes = $this->minutes($date, 'meal_allowance.from_minutes', PayrollRulesetDomain::TravelAllowances);
                $from = $date === $start->format('Y-m-d') ? $start : new \DateTimeImmutable($date, $zone);
                $at = $from->modify("+{$minutes} minutes")->getTimestamp();
                if ($from->getTimestamp() < $departure || $at > $arrival) {
                    throw new PayrollMealAllocationException('Den vzniku nároku na stravné neodpovídá době pracovní cesty.');
                }
                $instants[] = $at;
            }
        }

        return $instants;
    }

    /** @param list<int> $mealInstants */
    private function mealAllowanceArisesWithin(int $start, int $end, array $mealInstants): bool
    {
        foreach ($mealInstants as $at) {
            if ($start <= $at && $at < $end) {
                return true;
            }
        }

        return false;
    }

    private function minutes(
        string $periodStart,
        string $key,
        PayrollRulesetDomain $domain = PayrollRulesetDomain::IncomeTax,
    ): int {
        $value = $this->rulesets
            ->forCalculation($domain, $periodStart)
            ->parameter($key)
            ->value;
        if (!is_int($value) || $value <= 0) {
            throw new PayrollRulesetException("Parametr {$key} není počet minut.");
        }

        return $value;
    }
}
