<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use PDO;

/** Spárování mzdového závazku s bankovním pohybem pro testy úhrad (syntetická data, bez výpočtu mzdy). */
trait InsertsPayrollPaymentMatch
{
    /** Mzdový běh neexistuje, volající proto na dobu zápisu vypíná `foreign_key_checks`. */
    private function insertPayrollPaymentMatch(PDO $pdo, int $supplierId, ?int $tx, int $runId, string $paidOn, ?int $cash = null, int $amountMinor = 10000): int
    {
        $exec = static function (string $sql, array $params) use ($pdo): int {
            $pdo->prepare($sql)->execute($params);
            return (int) $pdo->lastInsertId();
        };
        $revision = $exec("INSERT INTO payroll_run_revisions (supplier_id, run_id, revision_no, status, schema_version, ruleset_manifest_hash, input_snapshot_json,
                input_snapshot_hash, result_snapshot_json, result_snapshot_hash, idempotency_key_hash) VALUES (?, ?, 1, 'approved', 'test', ?, '{}', ?, '{}', ?, ?)",
            [$supplierId, $runId, hash('sha256', 'm'), hash('sha256', 'i'), hash('sha256', 'r'), random_bytes(32)]);
        $liability = $exec("INSERT INTO payroll_payment_liabilities (supplier_id, revision_id, liability_reference, liability_kind, direction, recipient_reference, due_on,
                currency_code, amount_minor, source_snapshot_json, source_snapshot_hash, idempotency_key_hash, previous_liability_id)
            VALUES (?, ?, 'other.synthetic', 'other', 'incoming', 'recipient:synthetic', ?, 'CZK', 10000, '{}', ?, ?, NULL)",
            [$supplierId, $revision, $paidOn, hash('sha256', '{}'), random_bytes(32)]);
        $statement = $pdo->prepare('SELECT statement_id FROM bank_transactions WHERE id = ?');
        $statement->execute([$tx]);
        return $exec("INSERT INTO payroll_payment_matches (supplier_id, liability_id, bank_statement_id, bank_transaction_id, cash_document_id, event_kind, amount_minor, idempotency_key_hash)
                      VALUES (?, ?, ?, ?, ?, 'matched', ?, ?)", [$supplierId, $liability, $tx !== null ? (int) $statement->fetchColumn() : null, $tx, $cash, $amountMinor, random_bytes(32)]);
    }

    /** Úhrada jednoho závazku po částech stejným pohybem; `$amounts` jsou haléře (závazek je 100 Kč). @return list<int> */
    private function insertSplitPayrollPaymentMatches(PDO $pdo, int $supplierId, int $tx, int $runId, string $paidOn, array $amounts): array
    {
        $first = $this->insertPayrollPaymentMatch($pdo, $supplierId, $tx, $runId, $paidOn, null, array_shift($amounts));
        $row = $pdo->query("SELECT liability_id, bank_statement_id FROM payroll_payment_matches WHERE id = {$first}")->fetch(PDO::FETCH_NUM);
        return [$first, ...array_map(static function (int $amount) use ($pdo, $supplierId, $tx, $row): int {
            $pdo->prepare("INSERT INTO payroll_payment_matches (supplier_id, liability_id, bank_statement_id, bank_transaction_id, event_kind, amount_minor, idempotency_key_hash) VALUES (?, ?, ?, ?, 'matched', ?, ?)")
                ->execute([$supplierId, $row[0], $row[1], $tx, $amount, random_bytes(32)]);
            return (int) $pdo->lastInsertId();
        }, $amounts)];
    }

    /** Vrácení celé spárované částky jiným pohybem opačného směru. */
    private function reversePayrollPaymentMatch(PDO $pdo, int $matchId, int $tx): int
    {
        // Údaje předem: spoušť zapisuje do bank_transactions, INSERT … SELECT z ní proto skončí chybou 1442.
        $source = $pdo->prepare('SELECT m.supplier_id, m.liability_id, (SELECT statement_id FROM bank_transactions WHERE id = ?) AS statement_id, m.amount_minor FROM payroll_payment_matches m WHERE m.id = ?');
        $source->execute([$tx, $matchId]);
        [$supplierId, $liability, $statement, $amount] = $source->fetch(PDO::FETCH_NUM);
        $pdo->prepare("INSERT INTO payroll_payment_matches (supplier_id, liability_id, bank_statement_id, bank_transaction_id, event_kind, source_match_id, amount_minor, idempotency_key_hash)
                       VALUES (?, ?, ?, ?, 'reversed', ?, ?, ?)")
            ->execute([$supplierId, $liability, $statement, $tx, $matchId, -(int) $amount, random_bytes(32)]);
        return (int) $pdo->lastInsertId();
    }
}
