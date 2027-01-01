<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Payroll\Time\CzechHolidayCalendar;
use PDO;

/**
 * Návrh průměrného ročního přepočteného počtu zaměstnanců (JMHZ 10038) podle § 15
 * vyhlášky č. 518/2004 Sb.
 *
 * Počítají se JEN zaměstnanci v pracovním poměru (odst. 1). Jednatel, společník ani dohody
 * (DPP, DPČ) do něj nepatří. Každý pracovní den bez svátku přispěje podílem úvazku na
 * stanovené týdenní době; nepřítomnosti, které vyhláška k odpracované době nepřičítá
 * (neplacené volno, mateřská a rodičovská, neomluvená absence), den vyřadí (odst. 2).
 *
 * Je to návrh k potvrzení: přesčasy, nepřítomnost na část dne a zaměstnance, kteří odešli
 * před převodem mezd do aplikace, nezná.
 */
final readonly class AverageHeadcountEstimator
{
    /** Do tohoto počtu (včetně) se souhrn OZP do hlášení neuvádí (§ 81 zákona č. 435/2004 Sb.). */
    public const REPORTED_ABOVE_HUNDREDTHS = 2_500;

    private const STANDARD_WEEKLY_HOURS = 40.0;

    private const RELATIONS = ['employment', 'small_scale_employment'];

    private const EXCLUDED_ABSENCES = ['ppm', 'paternity', 'parental', 'unpaid_leave', 'unexcused', 'employee_obstacle_unpaid', 'long_term_care'];

    public function __construct(private Connection $db, private CzechHolidayCalendar $holidays) {}

    /** @return array{average_headcount_hundredths:int, employees:int, other_relations:int} */
    public function estimate(int $supplierId, int $year): array
    {
        $from = $year . '-01-01';
        $to = $year . '-12-31';
        $pdo = $this->db->pdo();
        $query = $pdo->prepare(
            "SELECT id, employee_id, relation_type, actual_start_date, end_date FROM payroll_employments
              WHERE supplier_id = ? AND actual_start_date <= ? AND (end_date IS NULL OR end_date >= ?)
                AND status NOT IN ('planned', 'no_show')",
        );
        $query->execute([$supplierId, $to, $from]);
        $counted = [];
        $other = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (in_array($row['relation_type'], self::RELATIONS, true)) {
                $counted[(int) $row['id']] = $row;
            } else {
                $other[(int) $row['employee_id']] = true;
            }
        }
        $terms = [];
        $absences = [];
        if ($counted !== []) {
            $query = $pdo->prepare('SELECT employment_id, effective_from, effective_to, weekly_hours FROM payroll_employment_terms
                WHERE supplier_id = ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY effective_from');
            $query->execute([$supplierId, $to, $from]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $terms[(int) $row['employment_id']][] = $row;
            }
            $query = $pdo->prepare("SELECT employment_id, date_from, date_to FROM payroll_absences
                WHERE supplier_id = ? AND status = 'approved' AND date_from <= ? AND date_to >= ?
                  AND absence_type IN ('" . implode("','", self::EXCLUDED_ABSENCES) . "')");
            $query->execute([$supplierId, $to, $from]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $absences[(int) $row['employment_id']][] = $row;
            }
        }
        $days = $this->workdays($year);
        $total = 0.0;
        $employees = [];
        foreach ($counted as $id => $employment) {
            $employees[(int) $employment['employee_id']] = true;
            foreach ($days as $day) {
                if ($day < $employment['actual_start_date'] || ($employment['end_date'] !== null && $day > $employment['end_date'])
                    || array_any($absences[$id] ?? [], static fn (array $a): bool => $day >= $a['date_from'] && $day <= $a['date_to'])) {
                    continue;
                }
                $term = array_find($terms[$id] ?? [], static fn (array $t): bool =>
                    $day >= $t['effective_from'] && ($t['effective_to'] === null || $day <= $t['effective_to']));
                $total += (float) ($term['weekly_hours'] ?? self::STANDARD_WEEKLY_HOURS) / self::STANDARD_WEEKLY_HOURS;
            }
        }

        return [
            'average_headcount_hundredths' => (int) round($total / count($days) * 100),
            'employees' => count($employees),
            'other_relations' => count(array_diff_key($other, $employees)),
        ];
    }

    /** @return non-empty-list<string> */
    private function workdays(int $year): array
    {
        $holidays = $this->holidays->forYear($year);
        $days = [];
        for ($day = new \DateTimeImmutable($year . '-01-01'); (int) $day->format('Y') === $year; $day = $day->modify('+1 day')) {
            if ((int) $day->format('N') < 6 && !isset($holidays[$day->format('Y-m-d')])) {
                $days[] = $day->format('Y-m-d');
            }
        }

        return $days;
    }
}
