<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

/**
 * Průměrný přepočtený počet zaměstnanců za období podle metodiky ČSÚ (§ 1d odst. 6 ZoÚ).
 *
 * Bez přístupu k databázi: podklady načte {@see \MyInvoice\Repository\Payroll\PayrollHeadcountSourceRepository},
 * jediným vstupním bodem pro kategorizaci, přílohu závěrky i DPPO je {@see AverageEmployeesService}.
 *
 * Pravidla:
 *  - započítává se jen pracovní poměr (`employment`, `small_scale_employment`); dohody (DPP, DPČ),
 *    smlouva o výkonu funkce a společník se závislou činností se nepočítají,
 *  - denní stav = úvazek z podmínek vztahu platných v daný den (podíl sjednané a stanovené
 *    týdenní doby, `workload_basis_points`), nejvýš 1,
 *  - dny mateřské (`ppm`) a rodičovské dovolené (`parental`) a neplacené volno delší než
 *    4 týdny se nepočítají,
 *  - měsíční průměr = součet denních stavů / kalendářní dny měsíce (v krajním měsíci období
 *    jen dny uvnitř období), průměr za období = součet měsíčních průměrů / počet měsíců období.
 *
 * Měsíce převzaté z jiného mzdového programu nemají mzdové výsledky ani nepřítomnosti, mají
 * ale měsíční hlášení každého vztahu (`payroll_migration_reference_totals`):
 *  - vztah, který v hlášení měsíce chybí, v tom měsíci netrval,
 *  - vztah bez dnů pojištění s vyloučenými dny je celý měsíc na rodičovské (mateřské) dovolené,
 *  - měsíce po posledním převzatém měsíci, za které v MyÚčtu ještě neproběhly mzdy, přebírají
 *    stav posledního převzatého měsíce (trvající rodičovská, vztah, který v hlášeních skončil).
 */
final class AverageEmployeesCalculator
{
    public const COUNTED_RELATIONS = ['employment', 'small_scale_employment'];

    /** Neplacené volno delší než 4 týdny vyřazuje z evidenčního počtu (metodika ČSÚ). */
    public const LONG_UNPAID_LEAVE_DAYS = 28;

    private const FULL_WORKLOAD = 10_000;

    /**
     * @param list<array{id:int,code:string,relation_type:string,status:string,start:?string,end:?string,start_estimated?:bool}> $employments
     * @param array<int,list<array{from:string,to:?string,workload_basis_points:int}>> $terms
     * @param array<int,list<array{type:string,from:string,to:string}>> $absences
     * @param array<string,array<int,array{insurance_days:int,excluded_days:int,gross_minor?:int}>> $takeover měsíc `Y-m` → vztah → hlášení
     * @param list<string> $nativeMonths měsíce `Y-m` se mzdami spočtenými v MyÚčtu
     * @return array{
     *     from:string, to:string, months:int, value:float, exact:string, rounded:int,
     *     monthly:list<array{month:string,days:int,source:string,reference_month:?string,fte:float,headcount:int}>,
     *     employments:list<array{id:int,code:string,relation_type:string,counted:bool,average:float,months:array<string,float>,notes:list<string>}>,
     *     notes:list<string>
     * }
     */
    public static function compute(
        string $from,
        string $to,
        array $employments,
        array $terms = [],
        array $absences = [],
        array $takeover = [],
        array $nativeMonths = [],
    ): array {
        if ($from > $to) {
            throw new \InvalidArgumentException('Začátek období nesmí být po jeho konci.');
        }
        $months = self::months($from, $to);
        $takeoverMonths = array_keys($takeover);
        sort($takeoverMonths);
        $native = array_fill_keys($nativeMonths, true);

        $monthly = [];
        $perEmployment = [];
        foreach ($employments as $employment) {
            $perEmployment[$employment['id']] = [
                'id' => $employment['id'],
                'code' => $employment['code'],
                'relation_type' => $employment['relation_type'],
                'counted' => in_array($employment['relation_type'], self::COUNTED_RELATIONS, true),
                'average' => 0.0,
                'months' => [],
                'notes' => [],
            ];
        }

        foreach ($months as [$month, $monthStart, $monthEnd]) {
            $days = self::days($monthStart, $monthEnd);
            [$source, $reference] = self::source($month, $takeover, $takeoverMonths, $native);
            $fteDays = 0.0;
            $headcount = 0;
            foreach ($employments as $employment) {
                $id = $employment['id'];
                $active = self::activeRange($employment, $monthStart, $monthEnd);
                if ($active === null) {
                    continue;
                }
                if (!$perEmployment[$id]['counted']) {
                    $perEmployment[$id]['notes']['relation_not_counted'] = true;
                    continue;
                }
                $value = match ($source) {
                    'takeover', 'carried' => self::takeoverFteDays(
                        $employment,
                        $active,
                        $takeover[$reference][$id] ?? null,
                        $source === 'carried',
                        $terms[$id] ?? [],
                        $perEmployment[$id]['notes'],
                        $days,
                    ),
                    default => self::nativeFteDays($active, $terms[$id] ?? [], $absences[$id] ?? [], $perEmployment[$id]['notes']),
                };
                if (!empty($employment['start_estimated'])) {
                    $perEmployment[$id]['notes']['start_estimated'] = true;
                }
                $share = $value / $days;
                $perEmployment[$id]['months'][$month] = round($share, 4);
                $fteDays += $value;
                if ($value > 0) {
                    $headcount++;
                }
            }
            $monthly[] = [
                'month' => $month,
                'days' => $days,
                'source' => $source,
                'reference_month' => $reference !== $month ? $reference : null,
                'fte' => round($fteDays / $days, 4),
                'headcount' => $headcount,
            ];
        }

        $count = count($months);
        $sum = 0.0;
        foreach ($monthly as $row) {
            $sum += $row['fte'];
        }
        $average = $sum / $count;

        $rows = [];
        foreach ($perEmployment as $row) {
            if ($row['months'] === [] && $row['notes'] === []) {
                continue;
            }
            $row['average'] = round(array_sum($row['months']) / $count, 4);
            $row['notes'] = array_keys($row['notes']);
            $rows[] = $row;
        }

        return [
            'from' => $from,
            'to' => $to,
            'months' => $count,
            'value' => round($average, 1),
            'exact' => number_format($average, 4, '.', ''),
            'rounded' => self::roundForReturn($average),
            'monthly' => $monthly,
            'employments' => $rows,
            'notes' => $takeoverMonths === [] ? [] : ['takeover_months_used'],
        ];
    }

    /**
     * Celé číslo do přiznání (pokyny k DPPO, tabulka K ř. 2): běžné zaokrouhlení, nula
     * zůstává nulou.
     */
    public static function roundForReturn(float|int|string $value): int
    {
        return max(0, (int) round((float) $value, 0, PHP_ROUND_HALF_UP));
    }

    /**
     * @param array<string,array<int,mixed>> $takeover
     * @param list<string> $takeoverMonths
     * @param array<string,true> $native
     * @return array{0:string,1:string}
     */
    private static function source(string $month, array $takeover, array $takeoverMonths, array $native): array
    {
        if (isset($takeover[$month])) {
            return ['takeover', $month];
        }
        if (isset($native[$month])) {
            return ['payroll', $month];
        }
        $last = null;
        foreach ($takeoverMonths as $candidate) {
            if ($candidate < $month) {
                $last = $candidate;
            }
        }
        if ($last === null) {
            return ['employment', $month];
        }
        foreach (array_keys($native) as $nativeMonth) {
            if ($nativeMonth > $last && $nativeMonth < $month) {
                return ['employment', $month];
            }
        }
        return ['carried', $last];
    }

    /**
     * @param array{start:?string,end:?string,status:string} $employment
     * @return array{0:string,1:string}|null
     */
    private static function activeRange(array $employment, string $from, string $to): ?array
    {
        if ($employment['status'] === 'no_show' || $employment['start'] === null) {
            return null;
        }
        $start = max($employment['start'], $from);
        $end = $employment['end'] === null ? $to : min($employment['end'], $to);
        return $start > $end ? null : [$start, $end];
    }

    /**
     * @param array{0:string,1:string} $active
     * @param list<array{from:string,to:?string,workload_basis_points:int}> $terms
     * @param list<array{type:string,from:string,to:string}> $absences
     * @param array<string,true> $notes
     */
    private static function nativeFteDays(array $active, array $terms, array $absences, array &$notes): float
    {
        $sum = 0.0;
        foreach (self::eachDay($active[0], $active[1]) as $day) {
            $off = false;
            foreach ($absences as $absence) {
                if ($day < $absence['from'] || $day > $absence['to']) {
                    continue;
                }
                if ($absence['type'] === 'ppm' || $absence['type'] === 'parental') {
                    $off = true;
                    $notes['maternity_or_parental_leave'] = true;
                    break;
                }
                if ($absence['type'] === 'unpaid_leave'
                    && self::days($absence['from'], $absence['to']) > self::LONG_UNPAID_LEAVE_DAYS) {
                    $off = true;
                    $notes['long_unpaid_leave'] = true;
                    break;
                }
            }
            if (!$off) {
                $sum += self::workload($terms, $day, $notes);
            }
        }
        return $sum;
    }

    /**
     * @param array{start_estimated?:bool} $employment
     * @param array{0:string,1:string} $active
     * @param array{insurance_days:int,excluded_days:int,gross_minor?:int}|null $report
     * @param list<array{from:string,to:?string,workload_basis_points:int}> $terms
     * @param array<string,true> $notes
     */
    private static function takeoverFteDays(
        array $employment,
        array $active,
        ?array $report,
        bool $carried,
        array $terms,
        array &$notes,
        int $monthDays,
    ): float {
        if ($report === null) {
            $notes[$carried ? 'carried_not_reported' : 'not_in_takeover_report'] = true;
            return 0.0;
        }
        if ($report['insurance_days'] === 0 && $report['excluded_days'] > 0) {
            $notes[$carried ? 'carried_parental_leave' : 'takeover_parental_leave'] = true;
            return 0.0;
        }
        if ($carried) {
            $notes['carried_from_takeover'] = true;
        } elseif ($report['excluded_days'] >= $monthDays && ($report['gross_minor'] ?? 1) === 0) {
            $notes['takeover_long_absence_review'] = true;
        }
        $sum = 0.0;
        foreach (self::eachDay($active[0], $active[1]) as $day) {
            $sum += self::workload($terms, $day, $notes);
        }
        return $sum;
    }

    /**
     * Úvazek v daný den. Podmínky platné k tomu dni, jinak nejbližší starší, jinak první
     * známé (převzatý vztah mívá podmínky až od převzetí); bez podmínek plný úvazek.
     *
     * @param list<array{from:string,to:?string,workload_basis_points:int}> $terms
     * @param array<string,true> $notes
     */
    private static function workload(array $terms, string $day, array &$notes): float
    {
        if ($terms === []) {
            $notes['no_terms_full_time'] = true;
            return 1.0;
        }
        $chosen = null;
        foreach ($terms as $term) {
            if ($term['from'] <= $day && ($term['to'] === null || $term['to'] >= $day)) {
                $chosen = $term;
                break;
            }
            if ($term['from'] <= $day && ($chosen === null || $term['from'] > $chosen['from'])) {
                $chosen = $term;
            }
        }
        $chosen ??= $terms[0];
        $points = max(0, min(self::FULL_WORKLOAD, $chosen['workload_basis_points']));
        return $points / self::FULL_WORKLOAD;
    }

    /** @return list<array{0:string,1:string,2:string}> */
    private static function months(string $from, string $to): array
    {
        $out = [];
        $cursor = new \DateTimeImmutable(substr($from, 0, 7) . '-01');
        $end = new \DateTimeImmutable($to);
        while ($cursor <= $end) {
            $monthStart = max($cursor->format('Y-m-d'), $from);
            $monthEnd = min($cursor->format('Y-m-t'), $to);
            $out[] = [$cursor->format('Y-m'), $monthStart, $monthEnd];
            $cursor = $cursor->modify('first day of next month');
        }
        return $out;
    }

    private static function days(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
    }

    /** @return \Generator<string> */
    private static function eachDay(string $from, string $to): \Generator
    {
        $day = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        while ($day <= $end) {
            yield $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }
    }
}
