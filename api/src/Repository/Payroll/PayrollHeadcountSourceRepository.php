<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Podklady mzdové evidence pro průměrný přepočtený počet zaměstnanců
 * ({@see \MyInvoice\Service\Accounting\Reports\AverageEmployeesCalculator}): vztahy, jejich
 * úvazky, mateřská/rodičovská a neplacené volno, měsíční hlášení převzatých měsíců a měsíce
 * se mzdami spočtenými v MyÚčtu. Vše omezené na firmu a období.
 */
final class PayrollHeadcountSourceRepository
{
    public function __construct(private readonly Connection $db) {}

    /** Vede firma mzdovou evidenci v MyÚčtu (alespoň jeden pracovněprávní vztah)? */
    public function hasEmployments(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM payroll_employments WHERE supplier_id = ? LIMIT 1');
        $stmt->execute([$supplierId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{
     *     employments:list<array{id:int,code:string,relation_type:string,status:string,start:?string,end:?string,start_estimated:bool}>,
     *     terms:array<int,list<array{from:string,to:?string,workload_basis_points:int}>>,
     *     absences:array<int,list<array{type:string,from:string,to:string}>>,
     *     takeover:array<string,array<int,array{insurance_days:int,excluded_days:int,gross_minor:int}>>,
     *     native_months:list<string>
     * }
     */
    public function load(int $supplierId, string $from, string $to): array
    {
        $pdo = $this->db->pdo();

        // Plánovaný nebo předregistrovaný vztah do stavu započte jen skutečný nástup.
        $stmt = $pdo->prepare(
            "SELECT id, code, relation_type, status, start_date, actual_start_date, end_date, archived_at, start_estimated
               FROM payroll_employments
              WHERE supplier_id = ?
                AND (start_date <= ? OR actual_start_date <= ?)
                AND (end_date IS NULL OR end_date >= ?)
              ORDER BY id"
        );
        $stmt->execute([$supplierId, $to, $to, $from]);
        $employments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notStarted = in_array($row['status'], ['planned', 'preregistered'], true);
            $start = $row['actual_start_date'] ?? ($notStarted ? null : $row['start_date']);
            // Archivovaný vztah bez data skončení netrvá déle než do archivace.
            $end = $row['end_date'] ?? ($row['status'] === 'archived' && $row['archived_at'] !== null
                ? substr((string) $row['archived_at'], 0, 10)
                : null);
            $employments[] = [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'relation_type' => (string) $row['relation_type'],
                'status' => (string) $row['status'],
                'start' => $start === null ? null : (string) $start,
                'end' => $end === null ? null : (string) $end,
                'start_estimated' => (bool) $row['start_estimated'],
            ];
        }
        if ($employments === []) {
            return ['employments' => [], 'terms' => [], 'absences' => [], 'takeover' => [], 'native_months' => []];
        }
        $ids = array_column($employments, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare(
            "SELECT employment_id, effective_from, effective_to, workload_basis_points
               FROM payroll_employment_terms
              WHERE supplier_id = ? AND employment_id IN ({$in})
              ORDER BY employment_id, effective_from"
        );
        $stmt->execute([$supplierId, ...$ids]);
        $terms = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $terms[(int) $row['employment_id']][] = [
                'from' => (string) $row['effective_from'],
                'to' => $row['effective_to'] === null ? null : (string) $row['effective_to'],
                'workload_basis_points' => (int) $row['workload_basis_points'],
            ];
        }

        $stmt = $pdo->prepare(
            "SELECT employment_id, absence_type, date_from, date_to
               FROM payroll_absences
              WHERE supplier_id = ? AND date_to >= ? AND date_from <= ?
                AND absence_type IN ('ppm','parental','unpaid_leave')
                AND status NOT IN ('rejected','cancelled')
              ORDER BY employment_id, date_from"
        );
        $stmt->execute([$supplierId, $from, $to]);
        $absences = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $absences[(int) $row['employment_id']][] = [
                'type' => (string) $row['absence_type'],
                'from' => (string) $row['date_from'],
                'to' => (string) $row['date_to'],
            ];
        }

        // Převzaté měsíce období a poslední převzatý měsíc před ním: jeho stav se přenáší
        // do měsíců, za které v MyÚčtu mzdy ještě neproběhly.
        $fromMonth = substr($from, 0, 7) . '-01';
        $stmt = $pdo->prepare(
            'SELECT MAX(period_start) FROM payroll_migration_reference_totals
              WHERE supplier_id = ? AND period_start < ?'
        );
        $stmt->execute([$supplierId, $fromMonth]);
        $previous = $stmt->fetchColumn();
        $lower = is_string($previous) ? $previous : $fromMonth;
        $stmt = $pdo->prepare(
            'SELECT employment_id, period_start,
                    MAX(insurance_days) AS insurance_days, MAX(excluded_days) AS excluded_days,
                    MAX(gross_minor) AS gross_minor
               FROM payroll_migration_reference_totals
              WHERE supplier_id = ? AND period_start >= ? AND period_start <= ?
              GROUP BY period_start, employment_id'
        );
        $stmt->execute([$supplierId, $lower, $to]);
        $takeover = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $month = substr((string) $row['period_start'], 0, 7);
            $takeover[$month] ??= [];
            if ($row['employment_id'] === null) {
                continue;
            }
            $takeover[$month][(int) $row['employment_id']] = [
                'insurance_days' => (int) $row['insurance_days'],
                'excluded_days' => (int) $row['excluded_days'],
                'gross_minor' => (int) $row['gross_minor'],
            ];
        }

        $stmt = $pdo->prepare(
            "SELECT DISTINCT period_start FROM payroll_runs
              WHERE supplier_id = ? AND period_start >= ? AND period_start <= ?
                AND run_kind = 'calculated' AND status <> 'cancelled'"
        );
        $stmt->execute([$supplierId, $lower, $to]);
        $native = array_map(static fn ($v): string => substr((string) $v, 0, 7), $stmt->fetchAll(PDO::FETCH_COLUMN));

        return [
            'employments' => $employments,
            'terms' => $terms,
            'absences' => $absences,
            'takeover' => $takeover,
            'native_months' => $native,
        ];
    }
}
