<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

/**
 * Čtení a zápis kolem účetního protizápisu spárované platby (Ú-16).
 *
 * Vlastní třída, ne další metody v {@see PayrollPaymentMatchRepository}: ta drží
 * platební knihu (alokace, důkazy, idempotenci) a nemá o účetnictví vědět nic.
 * Tenhle repozitář naopak sahá i mimo mzdy — na `journal_entries`, na pokladnu
 * a na banku — a je jediným místem, kde se ty dva světy potkávají.
 *
 * Predikát firmy je v KAŽDÉM dotazu doslova, ne skládaný interpolací.
 */
final class PayrollPaymentPostingRepository
{
    /**
     * Mzdový závazek, který platba vypořádává.
     *
     * @return array{
     *   id:int,
     *   revision_id:int,
     *   run_id:int,
     *   employee_id:?int,
     *   liability_kind:string,
     *   liability_reference:string,
     *   direction:string,
     *   currency_code:string,
     *   recipient_reference:string
     * }|null
     */
    public function liability(int $supplierId, int $liabilityId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT liability.id, liability.revision_id, revision.run_id, liability.employee_id,
                    liability.liability_reference,
                    liability.liability_kind, liability.direction, liability.currency_code, liability.recipient_reference
               FROM payroll_payment_liabilities liability
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = liability.supplier_id AND revision.id = liability.revision_id
              WHERE liability.supplier_id = ? AND liability.id = ?',
        );
        $statement->execute([$supplierId, $liabilityId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'revision_id' => (int) $row['revision_id'],
            'run_id' => (int) $row['run_id'],
            'employee_id' => $row['employee_id'] === null
                ? null
                : (int) $row['employee_id'],
            'liability_reference' => (string) $row['liability_reference'],
            'liability_kind' => (string) $row['liability_kind'],
            'direction' => (string) $row['direction'],
            'currency_code' => (string) $row['currency_code'],
            'recipient_reference' => (string) $row['recipient_reference'],
        ];
    }

    /**
     * ZMRAZENÝ vstupní snapshot revize, ze kterého závazek vznikl.
     *
     * Protizápis musí trefit TÝŽ účet, který mzdový můstek u té revize
     * kreditoval — ne ten, který má firma nastavený dnes. Kdyby se bral dnešní,
     * úhrada by odúčtovala jiný účet, než na kterém závazek visí, a obě salda
     * by se rozešla. Zdroj je proto stejný jako u samotného zaúčtování mzdy:
     * `payroll_run_revisions.input_snapshot_json`, klíč `employer.accounting_accounts`.
     *
     * @return array<string,mixed>|null
     */
    public function revisionSnapshot(int $supplierId, int $revisionId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT input_snapshot_json
               FROM payroll_run_revisions
              WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$supplierId, $revisionId]);
        $json = $statement->fetchColumn();
        if (!is_string($json) || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    public function lockNetWageRun(int $supplierId, string $referenceKind, int $referenceId): void
    {
        $liabilityId = match ($referenceKind) {
            'liability' => '?',
            'allocation' => '(SELECT allocation.liability_id FROM payroll_payment_allocations allocation
                                WHERE allocation.supplier_id = ? AND allocation.id = ?)',
            'match' => '(SELECT matched.liability_id FROM payroll_payment_matches matched
                           WHERE matched.supplier_id = ? AND matched.id = ?)',
        };
        $statement = $this->db->pdo()->prepare(
            'SELECT run.id
               FROM payroll_runs run
              WHERE run.supplier_id = ? AND run.id = (
                    SELECT revision.run_id
                      FROM payroll_payment_liabilities liability
                      JOIN payroll_run_revisions revision
                        ON revision.supplier_id = liability.supplier_id AND revision.id = liability.revision_id
                     WHERE liability.supplier_id = ? AND liability.liability_kind IN ("net_wage", "social_insurance", "health_insurance")
                       AND liability.id = ' . $liabilityId . '
              )
              FOR UPDATE',
        );
        $statement->execute([
            $supplierId, $supplierId,
            ...($referenceKind === 'liability' ? [] : [$supplierId]),
            $referenceId,
        ]);
        $statement->closeCursor();
    }

    public function insurancePosting(int $supplierId, array $liability): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT revision.id AS revision_id, batch.id AS batch_id, batch.status, entry.reversed_by, entry.posted_at,
                    SUM(IF(liability.direction = "incoming", -CAST(liability.amount_minor AS SIGNED), liability.amount_minor))
                        OVER () AS target_minor
               FROM payroll_run_revisions revision
               LEFT JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = revision.supplier_id AND liability.revision_id = revision.id
                AND liability.liability_reference = ? AND liability.liability_kind = ?
               LEFT JOIN payroll_posting_batches batch
                 ON batch.supplier_id = revision.supplier_id AND batch.revision_id = revision.id AND batch.run_id = revision.run_id
               LEFT JOIN journal_entries entry
                 ON entry.supplier_id = batch.supplier_id AND entry.id = batch.journal_entry_id
              WHERE revision.supplier_id = ? AND revision.run_id = ?
                AND (batch.id IS NOT NULL OR liability.id IS NOT NULL)
              ORDER BY revision.revision_no DESC LIMIT 1 FOR UPDATE',
        );
        $statement->execute([
            $liability['liability_reference'], $liability['liability_kind'], $supplierId, $liability['run_id'],
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function revisionResult(int $supplierId, int $revisionId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT result_snapshot_json FROM payroll_run_revisions WHERE supplier_id = ? AND id = ?',
        );
        $statement->execute([$supplierId, $revisionId]);
        $result = json_decode((string) $statement->fetchColumn(), true);

        return is_array($result) ? $result : null;
    }

    public function insuranceAllocations(int $supplierId, int $batchId, string $kind): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT allocation_key, account_code, signed_minor
               FROM payroll_posting_allocations
              WHERE supplier_id = ? AND batch_id = ?
                AND (allocation_key = ? OR allocation_key LIKE ?)',
        );
        $statement->execute([
            $supplierId, $batchId, "employer-insurance:{$kind}:credit",
            $kind === 'social' ? 'employee:%:social-insurance:%' : 'employee:%:health-insurance:%liability',
        ]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function insuranceMovementBalances(int $supplierId, array $liability, int $matchId, ?int $sourceMatchId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT account.account_code,
                    IF(posting.posting_status = "posted_elsewhere" AND ABS(matched.amount_minor) < matched.evidence_amount_minor,
                       IF(liability.direction = "incoming", -matched.amount_minor, matched.amount_minor),
                       SUM(IF(line.side = "debit", line.signed_amount, -line.signed_amount) * 100)) AS signed_minor
               FROM payroll_run_revisions revision
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = revision.supplier_id AND liability.revision_id = revision.id
                AND liability.liability_reference = ? AND liability.liability_kind = ?
               JOIN payroll_payment_matches matched
                 ON matched.supplier_id = liability.supplier_id AND matched.liability_id = liability.id
               JOIN payroll_payment_match_postings posting
                 ON posting.supplier_id = matched.supplier_id AND posting.match_id = matched.id
                AND posting.posting_status IN ("posted", "posted_elsewhere")
               JOIN journal_entries entry
                 ON entry.supplier_id = posting.supplier_id AND entry.id = posting.journal_entry_id
                AND entry.posted_at IS NOT NULL
                AND (entry.reversed_by IS NULL OR (matched.cash_document_id IS NOT NULL AND matched.id = ?))
               JOIN journal_entry_lines line ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE revision.supplier_id = ? AND revision.run_id = ? AND matched.id <> ?
                AND account.account_code NOT LIKE "221%" AND account.account_code NOT LIKE "211%"
                ' . ($sourceMatchId === null ? '' : 'AND (matched.id = ? OR matched.source_match_id = ?)') . '
              GROUP BY matched.id, account.account_code, posting.posting_status, liability.direction, matched.amount_minor, matched.evidence_amount_minor
              FOR UPDATE',
        );
        $statement->execute([
            $liability['liability_reference'], $liability['liability_kind'], $sourceMatchId,
            $supplierId, $liability['run_id'], $matchId,
            ...($sourceMatchId === null ? [] : [$sourceMatchId, $sourceMatchId]),
        ]);
        $balances = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = $row['account_code'];
            $balances[$code] = ($balances[$code] ?? 0) + (int) $row['signed_minor'];
        }

        return array_filter($balances);
    }

    /** @return array{id:int,revision_id:int}|null */
    public function wagePostingBatch(int $supplierId, int $runId): ?array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT batch.id, batch.revision_id
               FROM payroll_posting_batches batch
               JOIN payroll_run_revisions revision
                 ON revision.supplier_id = batch.supplier_id AND revision.id = batch.revision_id
               LEFT JOIN journal_entries entry
                 ON entry.supplier_id = batch.supplier_id AND entry.id = batch.journal_entry_id
              WHERE batch.supplier_id = ? AND batch.run_id = ?
                AND (batch.status = "no_change" OR (batch.status = "posted" AND entry.reversed_by IS NULL))
              ORDER BY revision.revision_no DESC
              LIMIT 1
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $runId]);
        $batch = $statement->fetch(PDO::FETCH_ASSOC);

        return $batch === false ? null : ['id' => (int) $batch['id'], 'revision_id' => (int) $batch['revision_id']];
    }

    /**
     * @param list<int> $employmentIds
     * @return list<array{allocation_key:string,account_code:string,signed_minor:int}>
     */
    public function wagePostingAllocations(int $supplierId, int $batchId, int $employeeId, array $employmentIds): array
    {
        $prefixes = ["employee:{$employeeId}:%"];
        foreach ($employmentIds as $employmentId) {
            $prefixes[] = "gross:employment:{$employmentId}:%";
            $prefixes[] = "travel-advance:employment:{$employmentId}:%";
        }
        $predicates = implode(' OR ', array_fill(0, count($prefixes), 'allocation_key LIKE ?'));
        $statement = $this->db->pdo()->prepare(
            'SELECT allocation_key, account_code, signed_minor
               FROM payroll_posting_allocations
              WHERE supplier_id = ? AND batch_id = ? AND (' . $predicates . ')',
        );
        $statement->execute([$supplierId, $batchId, ...$prefixes]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> */
    public function wageMovementBalances(
        int $supplierId,
        int $runId,
        int $employeeId,
        int $matchId,
        ?int $sourceMatchId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT account.account_code,
                    SUM(IF(line.side = "debit", line.signed_amount, -line.signed_amount) * 100) AS signed_minor
               FROM payroll_run_revisions revision
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = revision.supplier_id AND liability.revision_id = revision.id
                AND liability.employee_id = ? AND liability.liability_kind = "net_wage"
               JOIN payroll_payment_matches matched
                 ON matched.supplier_id = liability.supplier_id AND matched.liability_id = liability.id
                AND matched.id <> ?
               JOIN payroll_payment_match_postings posting
                 ON posting.supplier_id = matched.supplier_id AND posting.match_id = matched.id
                AND (posting.posting_status = "posted"
                  OR (posting.posting_status = "posted_elsewhere" AND ABS(matched.amount_minor) = matched.evidence_amount_minor))
               JOIN journal_entries entry
                 ON entry.supplier_id = posting.supplier_id AND entry.id = posting.journal_entry_id
                AND entry.reversed_by IS NULL
               JOIN journal_entry_lines line ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE revision.supplier_id = ? AND revision.run_id = ?
                AND line.side = IF((liability.direction = "outgoing") = (matched.amount_minor > 0), "debit", "credit")
                ' . ($sourceMatchId === null ? '' : 'AND (matched.id = ? OR matched.source_match_id = ?)') . '
              GROUP BY account.account_code
              FOR UPDATE',
        );
        $statement->execute([
            $employeeId, $matchId, $supplierId, $runId,
            ...($sourceMatchId === null ? [] : [$sourceMatchId, $sourceMatchId]),
        ]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Bankovní pohyb, o který se platba opírá — číslo VLASTNÍHO účtu výpisu
     * (kvůli analytice 221) a to, jestli už pohyb zaúčtoval bankovní modul.
     *
     * Vlastní účet nese HLAVIČKA výpisu (`bank_statements.account_number` /
     * `bank_code`), ne řádek pohybu — tam je protistrana. Pojmenování
     * `recipient_*` je převzaté z {@see \MyInvoice\Service\Accounting\Bank\BankPostingService::loadTx()},
     * aby {@see \MyInvoice\Service\Accounting\Bank\BankAnalyticResolver} dostal
     * přesně ten tvar, na který je stavěný.
     *
     * `reversed_by IS NULL` je podstatné: stornovaný bankovní zápis pohyb
     * neblokuje, protože v knihách po sobě nenechal zůstatek.
     *
     * `evidence_source` je zdroj pohybu (`statement` = oficiální výpis,
     * `email_notice`/`idoklad` = provizorní avízo). Mzdová strana ho potřebuje
     * ze stejného důvodu jako {@see \MyInvoice\Service\Accounting\Bank\BankPostingService}:
     * z avíza se neúčtuje, protože týž pohyb ještě jednou dorazí výpisem.
     *
     * @return array{
     *   recipient_account:?string,
     *   recipient_bank:?string,
     *   evidence_source:string,
     *   bank_entry_id:?int
     * }|null
     */
    public function bankEvidence(
        int $supplierId,
        int $bankStatementId,
        int $bankTransactionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT statement.account_number AS recipient_account,
                    statement.bank_code AS recipient_bank,
                    bank_tx.source AS evidence_source,
                    (SELECT entry.id
                       FROM journal_entries entry
                      WHERE entry.supplier_id = ?
                        AND entry.source_type = "bank"
                        AND entry.source_id = bank_tx.id
                        AND entry.reversed_by IS NULL
                      LIMIT 1 FOR UPDATE) AS bank_entry_id
               FROM bank_statements statement
               JOIN bank_transactions bank_tx
                 ON bank_tx.statement_id = statement.id
                AND bank_tx.id = ?
              WHERE statement.supplier_id = ? AND statement.id = ?',
        );
        $statement->execute([
            $supplierId,
            $bankTransactionId,
            $supplierId,
            $bankStatementId,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'recipient_account' => $row['recipient_account'] === null
                ? null
                : (string) $row['recipient_account'],
            'recipient_bank' => $row['recipient_bank'] === null
                ? null
                : (string) $row['recipient_bank'],
            'evidence_source' => (string) ($row['evidence_source'] ?? 'statement'),
            'bank_entry_id' => $row['bank_entry_id'] === null
                ? null
                : (int) $row['bank_entry_id'],
        ];
    }

    /**
     * Zápis pokladního dokladu, o který se platba opírá.
     *
     * Pokladní doklad se BEZ zaúčtování vůbec nestane platebním důkazem —
     * {@see \MyInvoice\Service\Payroll\Payment\PayrollPaymentReconciliationService::assertEvidence()}
     * vyžaduje `status='posted'` (u storna `reversed`). Účetně je tedy pohyb
     * vždycky pokrytý pokladnou a mzdy do něj nesahají; hledá se jen ID zápisu,
     * aby šla vazba poznamenat.
     */
    public function cashEntryId(int $supplierId, int $cashDocumentId): ?int
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT COALESCE(reversed_by, id)
               FROM journal_entries
              WHERE supplier_id = ?
                AND source_type = "cash"
                AND source_id = ?
              LIMIT 1 FOR UPDATE',
        );
        $statement->execute([$supplierId, $cashDocumentId]);
        $id = $statement->fetchColumn();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** @return array<string,int> */
    public function postedEntryBalances(int $supplierId, int $entryId): array
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT account.account_code,
                    SUM(IF(line.side = "debit", line.signed_amount, -line.signed_amount) * 100)
               FROM journal_entries entry
               JOIN journal_entry_lines line ON line.supplier_id = entry.supplier_id AND line.entry_id = entry.id
               JOIN chart_of_accounts account ON account.supplier_id = line.supplier_id AND account.id = line.account_id
              WHERE entry.supplier_id = ? AND entry.id = ?
                AND entry.posted_at IS NOT NULL AND entry.reversed_by IS NULL
              GROUP BY account.account_code
             HAVING SUM(IF(line.side = "debit", line.signed_amount, -line.signed_amount)) <> 0
                FOR UPDATE',
        );
        $statement->execute([$supplierId, $entryId]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Zapíše výsledek pokusu o zaúčtování.
     *
     * Do SATELITU, ne na řádek spárování: `payroll_payment_matches` je
     * append-only a UPDATE nad ním odmítne trigger
     * `trg_payroll_payment_match_immutable_update` (migrace 1269/1559).
     *
     * `ON DUPLICATE KEY UPDATE` drží idempotenci opakovaného párování: replay
     * téhož požadavku dojde k témuž výsledku a přepíše ho touž hodnotou.
     */
    public function markPosting(
        int $supplierId,
        int $matchId,
        string $status,
        ?int $journalEntryId,
        ?string $reason,
    ): void {
        $statement = $this->db->pdo()->prepare(
            'INSERT INTO payroll_payment_match_postings
                (supplier_id, match_id, journal_entry_id,
                 posting_status, posting_skipped_reason)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                journal_entry_id = VALUES(journal_entry_id),
                posting_status = VALUES(posting_status),
                posting_skipped_reason = VALUES(posting_skipped_reason)',
        );
        $statement->execute([
            $supplierId,
            $matchId,
            $journalEntryId,
            $status,
            $reason,
        ]);
    }

    public function __construct(private readonly Connection $db) {}
}
