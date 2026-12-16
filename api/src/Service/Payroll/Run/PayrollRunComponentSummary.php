<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Run;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Payroll\PayrollRunPeopleRepository;
use PDO;

final class PayrollRunComponentSummary
{
    public function __construct(
        private readonly Connection $db,
        private readonly PayrollRunPeopleRepository $runs,
    ) {}

    /** @return array<string,mixed>|null */
    public function forRun(int $supplierId, int $runId): ?array
    {
        $revision = $this->runs->currentRevision($supplierId, $runId);
        if ($revision === null) {
            return null;
        }
        $rows = [];
        if ($revision['revision_id'] !== null && $revision['has_result']) {
            $stmt = $this->db->pdo()->prepare(
                "WITH component_amounts AS (
                    SELECT calculated.component_code AS code,
                           COUNT(DISTINCT run_person.employee_id) AS employee_count,
                           COUNT(*) AS input_count,
                           SUM(calculated.amount_minor) AS amount_minor
                      FROM payroll_run_employments run_person
                      JOIN JSON_TABLE(run_person.result_json, '$.inputs[*]' COLUMNS (
                          component_code VARCHAR(96) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PATH '$.component_code',
                          amount_minor BIGINT PATH '$.totals.source_amount_minor'
                      )) calculated ON calculated.component_code IS NOT NULL AND calculated.amount_minor IS NOT NULL
                     WHERE run_person.supplier_id = ? AND run_person.revision_id = ? AND run_person.status = 'calculated'
                     GROUP BY calculated.component_code
                ), frozen_names AS (
                    SELECT source.component_code AS code, MIN(NULLIF(source.component_name, '')) AS name
                      FROM payroll_run_employments run_person
                      JOIN JSON_TABLE(run_person.input_json, '$.inputs[*]' COLUMNS (
                          component_code VARCHAR(96) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PATH '$.component.code',
                          component_name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$.component.name'
                      )) source ON source.component_code IS NOT NULL
                     WHERE run_person.supplier_id = ? AND run_person.revision_id = ? AND run_person.status = 'calculated'
                     GROUP BY source.component_code
                )
                SELECT amounts.code, COALESCE(frozen_names.name, amounts.code) AS name,
                       amounts.employee_count, amounts.input_count, amounts.amount_minor
                  FROM component_amounts amounts
                  LEFT JOIN frozen_names ON frozen_names.code = amounts.code
                 ORDER BY amounts.code",
            );
            $stmt->execute([$supplierId, $revision['revision_id'], $supplierId, $revision['revision_id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[] = [
                    'code' => (string) $row['code'],
                    'name' => (string) $row['name'],
                    'employee_count' => (int) $row['employee_count'],
                    'input_count' => (int) $row['input_count'],
                    'amount_minor' => (int) $row['amount_minor'],
                ];
            }
        }

        return $revision + ['items' => $rows, 'total_minor' => array_sum(array_column($rows, 'amount_minor'))];
    }
}
