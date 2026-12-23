<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

final class BankTransactionPostingScope
{
    public const MIGRATION_REVIEW_REASON = 'migration_review';

    public static function requiresMigrationReview(array $transaction): bool
    {
        return ($transaction['match_reason'] ?? null) === self::MIGRATION_REVIEW_REASON;
    }

    public static function noMigrationReviewSql(string $transactionAlias): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $transactionAlias)) {
            throw new \InvalidArgumentException('Neplatný alias bankovního pohybu.');
        }
        return "({$transactionAlias}.match_reason IS NULL OR {$transactionAlias}.match_reason <> '"
            . self::MIGRATION_REVIEW_REASON . "')";
    }

    public static function unevaluatedSql(bool $currentRead = false): string
    {
        $lock = $currentRead ? ' FOR UPDATE' : '';
        return "bt.source = 'statement' AND bt.match_status <> 'ignored'
                AND " . self::noMigrationReviewSql('bt') . "
                AND NOT " . self::existsSql('bs.supplier_id', 'bt.id', $currentRead) . "
                AND NOT EXISTS (SELECT 1 FROM bank_posting_suggestions bps
                                 WHERE bps.supplier_id = bs.supplier_id AND bps.bank_transaction_id = bt.id
                                   AND bps.status IN ('pending', 'needs_input', 'blocked', 'approved', 'auto_posted'){$lock})
                AND EXISTS (SELECT 1 FROM accounting_periods ap
                             WHERE ap.supplier_id = bs.supplier_id AND ap.status = 'open'
                               AND bt.posted_at BETWEEN ap.starts_on AND ap.ends_on{$lock})
                AND NOT EXISTS (SELECT 1 FROM accounting_supplier_settings aset
                                 WHERE aset.supplier_id = bs.supplier_id AND aset.locked_until IS NOT NULL
                                   AND bt.posted_at <= aset.locked_until{$lock})";
    }

    public static function existsSql(int|string $supplierId, string $transactionIdSql, bool $currentRead = false): string
    {
        if ((!is_int($supplierId) && !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*$/D', $supplierId))
            || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*$/D', $transactionIdSql)
        ) {
            throw new \InvalidArgumentException('Neplatný alias účetní vazby banky.');
        }
        $lock = $currentRead ? ' FOR UPDATE' : '';
        return "(EXISTS (
            SELECT 1 FROM journal_entries bank_entry
             WHERE bank_entry.supplier_id = $supplierId
               AND bank_entry.source_type = 'bank' AND bank_entry.source_id = $transactionIdSql
               AND bank_entry.reversed_by IS NULL{$lock}
        ) OR EXISTS (
            SELECT 1 FROM payroll_payment_matches bank_payroll_match
              JOIN journal_entries payroll_entry
                ON payroll_entry.supplier_id = bank_payroll_match.supplier_id
               AND payroll_entry.source_type = 'payroll_payment'
               AND payroll_entry.source_id = bank_payroll_match.id
               AND payroll_entry.reversed_by IS NULL
             WHERE bank_payroll_match.supplier_id = $supplierId
               AND bank_payroll_match.bank_transaction_id = $transactionIdSql
               AND " . self::payrollFullyPostedSql('bank_payroll_match.supplier_id', $transactionIdSql) . "{$lock}))";
    }

    public static function payrollFullyPostedSql(string $supplierIdSql, string $transactionIdSql): string
    {
        foreach ([$supplierIdSql, $transactionIdSql] as $reference) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*$/D', $reference)) {
                throw new \InvalidArgumentException('Neplatný alias účetní vazby banky.');
            }
        }
        return "(COALESCE((
            SELECT SUM(ABS(coverage_match.amount_minor))
              FROM payroll_payment_matches coverage_match
              JOIN journal_entries coverage_entry
                ON coverage_entry.supplier_id = coverage_match.supplier_id
               AND coverage_entry.source_type = 'payroll_payment'
               AND coverage_entry.source_id = coverage_match.id
               AND coverage_entry.reversed_by IS NULL AND coverage_entry.posted_at IS NOT NULL
             WHERE coverage_match.supplier_id = $supplierIdSql
               AND coverage_match.bank_transaction_id = $transactionIdSql
        ), 0) = (
            SELECT ROUND(ABS(coverage_transaction.amount) * 100)
              FROM bank_transactions coverage_transaction WHERE coverage_transaction.id = $transactionIdSql
        ))";
    }
}
