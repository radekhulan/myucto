<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

final class PayrollLiabilityBalance
{
    /** Rozdíly revizí se vyrovnají od nejnovějšího. Dřívější úhrady zůstávají doložené. */
    public static function withBalances(string $scope): string
    {
        return "WITH liability_scope AS (
                    {$scope}
                ), outstanding AS (
                    SELECT liability_scope.*,
                           amount_minor - settled_minor AS remaining_minor
                      FROM liability_scope
                ), totals AS (
                    SELECT outstanding.*,
                           SUM(IF(direction = 'incoming', remaining_minor, 0)) OVER (PARTITION BY
                               run_id, employee_id, liability_kind, liability_reference, recipient_reference, currency_code
                           ) AS incoming_minor,
                           SUM(IF(direction = 'outgoing', remaining_minor, 0)) OVER (PARTITION BY
                               run_id, employee_id, liability_kind, liability_reference, recipient_reference, currency_code
                           ) AS outgoing_minor,
                           SUM(remaining_minor) OVER (PARTITION BY
                               run_id, employee_id, liability_kind, liability_reference, recipient_reference, currency_code, direction
                               ORDER BY revision_no DESC, id DESC
                               ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                           ) AS newer_remaining_minor
                      FROM outstanding
                ), balances AS (
                    SELECT totals.*,
                           remaining_minor - LEAST(remaining_minor, GREATEST(0,
                               IF(direction = 'incoming', outgoing_minor, incoming_minor)
                               - COALESCE(newer_remaining_minor, 0)
                           )) AS uncovered_minor
                      FROM totals
                )";
    }

    public static function scope(string $runCondition): string
    {
        return 'SELECT liability.id, liability.supplier_id, revision.run_id, revision.revision_no,
                       run.period_start, liability.employee_id, liability.currency_code,
                       liability.liability_kind, liability.direction, liability.amount_minor, liability.due_on,
                       liability.liability_reference, liability.recipient_reference,
                       ' . self::settlementSum() . ' AS settled_minor
                  FROM payroll_runs run
                  JOIN payroll_run_revisions revision
                    ON revision.supplier_id = run.supplier_id AND revision.run_id = run.id
                  JOIN payroll_payment_liabilities liability
                    ON liability.supplier_id = revision.supplier_id AND liability.revision_id = revision.id
                 WHERE run.supplier_id = ? AND ' . $runCondition;
    }

    /** @param non-empty-list<int> $runIds @return array<int,int> */
    public static function reductionsForRuns(\PDO $pdo, int $supplierId, array $runIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($runIds), '?'));
        $statement = $pdo->prepare(
            self::withBalances(self::scope("run.id IN ({$placeholders})"))
            . ' SELECT id, remaining_minor - uncovered_minor FROM balances WHERE remaining_minor > uncovered_minor',
        );
        $statement->execute([$supplierId, ...$runIds]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public static function settlementSum(): string
    {
        return '(
            SELECT COALESCE(SUM(payment_match.amount_minor), 0)
              FROM payroll_payment_matches payment_match
             WHERE payment_match.supplier_id = liability.supplier_id
               AND payment_match.liability_id = liability.id
        )';
    }
}
