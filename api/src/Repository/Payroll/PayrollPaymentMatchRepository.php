<?php

declare(strict_types=1);

namespace MyInvoice\Repository\Payroll;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\AccountingSupplierSettingsRepository;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentBatchDiscardScope;
use MyInvoice\Service\Payroll\PayrollYearCloseGuard;
use MyInvoice\Service\TaxEvidence\TaxEvidenceYearLock;
use PDO;

final class PayrollPaymentMatchRepository
{
    private int $savepointSequence = 0;
    private readonly PayrollYearCloseGuard $yearClose;

    public function __construct(private readonly Connection $db)
    {
        $this->yearClose = new PayrollYearCloseGuard($db);
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        $savepoint = null;
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'payroll_payment_match_'
                . ++$this->savepointSequence;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        try {
            $result = $callback();
            if ($ownsTransaction) {
                $pdo->commit();
            } elseif ($savepoint !== null) {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (\Throwable $exception) {
            if (TransactionFailure::rollbackIfAborted($pdo, $exception)) {
                throw $exception;
            }
            if ($ownsTransaction) {
                $pdo->rollBack();
            } elseif ($savepoint !== null) {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    /**
     * @return array{
     *   id:int,
     *   liability_id:int,
     *   channel:string,
     *   amount_minor:int,
     *   direction:string,
     *   currency_code:string,
     *   settled_minor:int
     * }|null
     */
    public function lockAllocation(
        int $supplierId,
        int $allocationId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT allocation.id, allocation.liability_id,
                    batch.channel, allocation.amount_minor,
                    liability.direction, liability.currency_code
               FROM payroll_payment_allocations allocation
               JOIN payroll_payment_items item
                 ON item.supplier_id = allocation.supplier_id
                AND item.id = allocation.item_id
               JOIN payroll_payment_batches batch
                 ON batch.supplier_id = item.supplier_id
                AND batch.id = item.batch_id
               JOIN payroll_payment_liabilities liability
                 ON liability.supplier_id = allocation.supplier_id
                AND liability.id = allocation.liability_id
              WHERE allocation.supplier_id = ? AND allocation.id = ?
                -- Alokace zahozené dávky už nic nedokládá: úhrada patří
                -- náhradní dávce, ne té zahozené.
                AND ' . PayrollPaymentBatchDiscardScope::activeBatch('batch') . '
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $allocationId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::row($row, 'platební alokace');

        $settled = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
               FROM payroll_payment_matches
              WHERE supplier_id = ? AND allocation_id = ?',
        );
        $settled->execute([$supplierId, $allocationId]);

        return [
            'id' => self::integer($row, 'id'),
            'liability_id' => self::integer($row, 'liability_id'),
            'channel' => self::text($row, 'channel'),
            'amount_minor' => self::integer($row, 'amount_minor'),
            'direction' => self::text($row, 'direction'),
            'currency_code' => self::text($row, 'currency_code'),
            'settled_minor' => self::scalarInteger(
                $settled->fetchColumn(),
                'součet úhrad alokace',
            ),
        ];
    }

    /**
     * @return array{
     *   id:int,
     *   amount_minor:int,
     *   direction:string,
     *   currency_code:string,
     *   settled_minor:int
     * }|null
     */
    public function lockIncomingLiability(
        int $supplierId,
        int $liabilityId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, amount_minor, direction, currency_code
               FROM payroll_payment_liabilities
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $liabilityId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::row($row, 'příchozí mzdový závazek');

        $settled = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
               FROM payroll_payment_matches
              WHERE supplier_id = ? AND liability_id = ?
                AND allocation_id IS NULL',
        );
        $settled->execute([$supplierId, $liabilityId]);

        return [
            'id' => self::integer($row, 'id'),
            'amount_minor' => self::integer($row, 'amount_minor'),
            'direction' => self::text($row, 'direction'),
            'currency_code' => self::text($row, 'currency_code'),
            'settled_minor' => self::scalarInteger(
                $settled->fetchColumn(),
                'součet přijatých vratek závazku',
            ),
        ];
    }

    /**
     * @return array{
     *   id:int,
     *   allocation_id:?int,
     *   liability_id:int,
     *   event_kind:string,
     *   source_match_id:?int,
     *   amount_minor:int,
     *   bank_statement_id:?int,
     *   bank_transaction_id:?int,
     *   cash_document_id:?int,
     *   actual_payment_date:string,
     *   evidence_amount_minor:int,
     *   evidence_currency_code:string,
     *   evidence_fact_hash:string,
     *   reversed_minor:int
     * }|null
     */
    public function lockMatch(
        int $supplierId,
        int $matchId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, allocation_id, liability_id,
                    event_kind, source_match_id,
                    amount_minor, bank_statement_id, bank_transaction_id,
                    cash_document_id, actual_payment_date,
                    evidence_amount_minor, evidence_currency_code,
                    evidence_fact_hash
               FROM payroll_payment_matches
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $matchId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $reversed = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(amount_minor), 0)
               FROM payroll_payment_matches
              WHERE supplier_id = ? AND source_match_id = ?
                AND event_kind = "reversed"',
        );
        $reversed->execute([$supplierId, $matchId]);

        return $this->matchRow(
            $row,
            self::scalarInteger(
                $reversed->fetchColumn(),
                'součet reverzí platby',
            ),
        );
    }

    /**
     * @return array{
     *   id:int,
     *   allocation_id:?int,
     *   liability_id:int,
     *   event_kind:string,
     *   source_match_id:?int,
     *   amount_minor:int,
     *   bank_statement_id:?int,
     *   bank_transaction_id:?int,
     *   cash_document_id:?int,
     *   actual_payment_date:string,
     *   evidence_amount_minor:int,
     *   evidence_currency_code:string,
     *   evidence_fact_hash:string,
     *   reversed_minor:int
     * }|null
     */
    public function findByIdempotency(
        int $supplierId,
        string $idempotencyKeyHash,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT id, allocation_id, liability_id,
                    event_kind, source_match_id,
                    amount_minor, bank_statement_id, bank_transaction_id,
                    cash_document_id, actual_payment_date,
                    evidence_amount_minor, evidence_currency_code,
                    evidence_fact_hash
              FROM payroll_payment_matches
              WHERE supplier_id = ? AND idempotency_key_hash = ?',
        );
        $statement->execute([$supplierId, $idempotencyKeyHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $archived = $this->db->pdo()->prepare(
                'SELECT 1 FROM payroll_payment_unmatches WHERE supplier_id = ? AND idempotency_key_hash = ?'
            );
            $archived->execute([$supplierId, $idempotencyKeyHash]);
            if ($archived->fetchColumn() !== false) {
                throw new \DomainException('Původní spárování už bylo zrušeno. Pro nové spárování použijte nový požadavek.');
            }
            return null;
        }

        return $this->matchRow($row, 0);
    }

    /**
     * @return array{
     *   posted_at:string,
     *   amount_decimal:string,
     *   currency_code:string,
     *   match_status:string,
     *   matched_invoice_id:?int,
     *   source:string
     * }|null
     */
    public function lockBankEvidence(
        int $supplierId,
        int $bankStatementId,
        int $bankTransactionId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT bank_tx.posted_at,
                    CAST(bank_tx.amount AS CHAR) AS amount_decimal,
                    COALESCE(bank_tx.currency, statement.currency)
                        AS currency_code,
                    bank_tx.match_status, bank_tx.matched_invoice_id,
                    bank_tx.ignore_origin, bank_tx.ignore_note,
                    bank_tx.source
               FROM bank_statements statement
               JOIN bank_transactions bank_tx
                 ON bank_tx.statement_id = statement.id
                AND bank_tx.id = ?
              WHERE statement.supplier_id = ? AND statement.id = ?
              FOR UPDATE',
        );
        $statement->execute([
            $bankTransactionId,
            $supplierId,
            $bankStatementId,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::row($row, 'bankovní důkaz');

        return [
            'posted_at' => self::text($row, 'posted_at'),
            'amount_decimal' => self::text($row, 'amount_decimal'),
            'currency_code' => self::text($row, 'currency_code'),
            'match_status' => self::text($row, 'match_status'),
            'matched_invoice_id' => self::nullableInteger(
                $row,
                'matched_invoice_id',
            ),
            'source' => self::text($row, 'source'),
            'ignore_origin' => $row['ignore_origin'],
            'ignore_note' => $row['ignore_note'],
        ];
    }

    /**
     * @return array{invoice_payments:int,payment_matches:int,foreign_payroll:int}
     */
    public function bankEvidenceOwnership(
        int $supplierId,
        int $bankTransactionId,
    ): array {
        $statement = $this->db->pdo()->prepare(
            'SELECT
                (SELECT COUNT(*) FROM invoice_payments
                  WHERE bank_transaction_id = ?) AS invoice_payments,
                (SELECT COUNT(*) FROM payment_matches
                  WHERE bank_transaction_id = ?) AS payment_matches,
                (SELECT COUNT(*) FROM payroll_payment_matches
                  WHERE bank_transaction_id = ? AND supplier_id <> ?)
                    AS foreign_payroll',
        );
        $statement->execute([
            $bankTransactionId,
            $bankTransactionId,
            $bankTransactionId,
            $supplierId,
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $row = self::row($row, 'vlastnictví bankovního důkazu');

        return [
            'invoice_payments' => self::integer(
                $row,
                'invoice_payments',
            ),
            'payment_matches' => self::integer(
                $row,
                'payment_matches',
            ),
            'foreign_payroll' => self::integer(
                $row,
                'foreign_payroll',
            ),
        ];
    }

    public function otherItemIdForEvidence(int $supplierId, string $kind, int $evidenceId): ?int
    {
        [$column, $index] = $kind === 'bank'
            ? ['bank_transaction_id', 'idx_other_allocation_bank']
            : ['cash_document_id', 'idx_other_allocation_cash'];
        $statement = $this->db->pdo()->prepare(
            'SELECT other_item_id FROM other_item_allocations FORCE INDEX (' . $index . ')
              WHERE ' . $column . ' = ? AND supplier_id = ?
              LIMIT 1 FOR UPDATE'
        );
        $statement->execute([$evidenceId, $supplierId]);
        $id = $statement->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    /**
     * @return array{
     *   issue_date:string,
     *   amount_decimal:string,
     *   currency_code:string,
     *   doc_type:string,
     *   purpose:string,
     *   status:string,
     *   invoice_id:?int,
     *   purchase_invoice_id:?int,
     *   invoice_payment_id:?int
     * }|null
     */
    public function lockCashEvidence(
        int $supplierId,
        int $cashDocumentId,
    ): ?array {
        $statement = $this->db->pdo()->prepare(
            'SELECT issue_date, CAST(total_amount AS CHAR) AS amount_decimal,
                    currency_code, doc_type, purpose, status, invoice_id,
                    purchase_invoice_id, invoice_payment_id
               FROM cash_documents
              WHERE supplier_id = ? AND id = ?
              FOR UPDATE',
        );
        $statement->execute([$supplierId, $cashDocumentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row = self::row($row, 'pokladní důkaz');

        return [
            'issue_date' => self::text($row, 'issue_date'),
            'amount_decimal' => self::text($row, 'amount_decimal'),
            'currency_code' => self::text($row, 'currency_code'),
            'doc_type' => self::text($row, 'doc_type'),
            'purpose' => self::text($row, 'purpose'),
            'status' => self::text($row, 'status'),
            'invoice_id' => self::nullableInteger($row, 'invoice_id'),
            'purchase_invoice_id' => self::nullableInteger(
                $row,
                'purchase_invoice_id',
            ),
            'invoice_payment_id' => self::nullableInteger(
                $row,
                'invoice_payment_id',
            ),
        ];
    }

    public function assertTaxEvidenceYearOpen(int $supplierId, string $date): void
    {
        TaxEvidenceYearLock::assertOpenForMovementMutation($this->db, $supplierId, $date);
    }

    public function evidenceUsedMinor(
        int $supplierId,
        string $eventKind,
        ?int $bankStatementId,
        ?int $bankTransactionId,
        ?int $cashDocumentId,
    ): int {
        if ($bankTransactionId !== null && $bankStatementId !== null) {
            $statement = $this->db->pdo()->prepare(
                'SELECT COALESCE(SUM(ABS(amount_minor)), 0)
                   FROM payroll_payment_matches
                  WHERE supplier_id = ? AND event_kind = ?
                    AND bank_statement_id = ? AND bank_transaction_id = ?',
            );
            $statement->execute([
                $supplierId,
                $eventKind,
                $bankStatementId,
                $bankTransactionId,
            ]);
        } elseif ($cashDocumentId !== null) {
            $statement = $this->db->pdo()->prepare(
                'SELECT COALESCE(SUM(ABS(amount_minor)), 0)
                   FROM payroll_payment_matches
                  WHERE supplier_id = ? AND cash_document_id = ?
                    AND (event_kind = ? OR EXISTS (
                        SELECT 1 FROM cash_documents
                        WHERE cash_documents.supplier_id = payroll_payment_matches.supplier_id
                          AND cash_documents.id = payroll_payment_matches.cash_document_id
                          AND cash_documents.status = "posted"
                    ))',
            );
            $statement->execute([
                $supplierId,
                $cashDocumentId,
                $eventKind,
            ]);
        } else {
            throw new \InvalidArgumentException(
                'Platební důkaz nemá úplnou referenci.',
            );
        }

        return self::scalarInteger(
            $statement->fetchColumn(),
            'využití platebního důkazu',
        );
    }

    public function assertUnmatchOpen(int $supplierId, int $liabilityId, string $paymentDate): void
    {
        $this->yearClose->assertOpenForLiability($supplierId, $liabilityId);
        $this->assertTaxEvidenceYearOpen($supplierId, $paymentDate);
        $lockedUntil = (new AccountingSupplierSettingsRepository($this->db))->getLockedUntil($supplierId, true);
        $period = (new AccountingPeriodRepository($this->db))->findForDateForUpdate($supplierId, $paymentDate);
        if (($lockedUntil !== null && $lockedUntil >= $paymentDate)
            || ($period !== null && $period['status'] !== 'open')
        ) {
            throw new \DomainException('Spárování v uzamčeném účetním období nelze zrušit.');
        }
    }

    /** @return array{id:int,date:string,reversed_by:?int}|null */
    public function lockOwnJournalForMatch(int $supplierId, int $matchId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, entry_date, reversed_by FROM journal_entries
              WHERE supplier_id = ? AND source_type = "payroll_payment" AND source_id = ?
                AND posted_at IS NOT NULL FOR UPDATE'
        );
        $stmt->execute([$supplierId, $matchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'id' => (int) $row['id'],
            'date' => $row['entry_date'],
            'reversed_by' => $row['reversed_by'] === null ? null : (int) $row['reversed_by'],
        ];
    }

    public function isUnmatched(int $supplierId, int $matchId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM payroll_payment_unmatches WHERE supplier_id = ? AND match_id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $matchId]);
        return $stmt->fetchColumn() !== false;
    }

    public function archiveMatch(
        int $supplierId,
        int $matchId,
        string $reason,
        ?int $userId,
        ?int $reversalEntryId,
    ): void {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT pm.id, pm.supplier_id, pm.allocation_id, pm.liability_id, pm.event_kind, pm.source_match_id,
                    pm.amount_minor, pm.bank_statement_id, pm.bank_transaction_id, pm.cash_document_id, pm.actual_payment_date,
                    pm.evidence_amount_minor, pm.evidence_currency_code, pm.evidence_fact_hash, pm.matched_by, pm.created_at,
                    HEX(pm.idempotency_key_hash) AS idempotency_key_hash, posting.posting_status, posting.journal_entry_id,
                    posting.posting_skipped_reason, posting.created_at AS posting_created_at
               FROM payroll_payment_matches pm
               LEFT JOIN payroll_payment_match_postings posting
                 ON posting.supplier_id = pm.supplier_id AND posting.match_id = pm.id
              WHERE pm.supplier_id = ? AND pm.id = ?
              FOR UPDATE'
        );
        $stmt->execute([$supplierId, $matchId]);
        $snapshot = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($snapshot === false) {
            throw new \LogicException('Zdrojové spárování nelze archivovat.');
        }
        $pdo->prepare(
            'INSERT INTO payroll_payment_unmatches
                (supplier_id, match_id, idempotency_key_hash, reason, unmatched_by, reversal_entry_id, match_snapshot)
             VALUES (?, ?, UNHEX(?), ?, ?, ?, ?)'
        )->execute([
            $supplierId, $matchId, $snapshot['idempotency_key_hash'], $reason, $userId, $reversalEntryId,
            json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $pdo->prepare('DELETE FROM payroll_payment_match_postings WHERE supplier_id = ? AND match_id = ?')
            ->execute([$supplierId, $matchId]);
        $pdo->prepare('DELETE FROM payroll_payment_matches WHERE supplier_id = ? AND id = ?')
            ->execute([$supplierId, $matchId]);
    }

    public function insert(
        int $supplierId,
        ?int $allocationId,
        int $liabilityId,
        string $eventKind,
        ?int $sourceMatchId,
        int $amountMinor,
        ?int $bankStatementId,
        ?int $bankTransactionId,
        ?int $cashDocumentId,
        string $idempotencyKeyHash,
        ?int $matchedBy,
    ): int {
        return $this->transaction(function () use (
            $supplierId,
            $allocationId,
            $liabilityId,
            $eventKind,
            $sourceMatchId,
            $amountMinor,
            $bankStatementId,
            $bankTransactionId,
            $cashDocumentId,
            $idempotencyKeyHash,
            $matchedBy,
        ): int {
            $this->yearClose->assertOpenForLiability($supplierId, $liabilityId);
            $statement = $this->db->pdo()->prepare(
                'INSERT INTO payroll_payment_matches
                    (supplier_id, allocation_id, liability_id,
                     event_kind, source_match_id,
                     amount_minor, bank_statement_id, bank_transaction_id,
                     cash_document_id, idempotency_key_hash, matched_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            );
            $statement->execute([
                $supplierId,
                $allocationId,
                $liabilityId,
                $eventKind,
                $sourceMatchId,
                $amountMinor,
                $bankStatementId,
                $bankTransactionId,
                $cashDocumentId,
                $idempotencyKeyHash,
                $matchedBy,
            ]);

            return (int) $this->db->pdo()->lastInsertId();
        });
    }

    /**
     * @return array{
     *   id:int,
     *   allocation_id:?int,
     *   liability_id:int,
     *   event_kind:string,
     *   source_match_id:?int,
     *   amount_minor:int,
     *   bank_statement_id:?int,
     *   bank_transaction_id:?int,
     *   cash_document_id:?int,
     *   actual_payment_date:string,
     *   evidence_amount_minor:int,
     *   evidence_currency_code:string,
     *   evidence_fact_hash:string,
     *   reversed_minor:int
     * }
     */
    private function matchRow(mixed $value, int $reversedMinor): array
    {
        $row = self::row($value, 'spárování platby');

        return [
            'id' => self::integer($row, 'id'),
            'allocation_id' => self::nullableInteger(
                $row,
                'allocation_id',
            ),
            'liability_id' => self::integer($row, 'liability_id'),
            'event_kind' => self::text($row, 'event_kind'),
            'source_match_id' => self::nullableInteger(
                $row,
                'source_match_id',
            ),
            'amount_minor' => self::integer($row, 'amount_minor'),
            'bank_statement_id' => self::nullableInteger(
                $row,
                'bank_statement_id',
            ),
            'bank_transaction_id' => self::nullableInteger(
                $row,
                'bank_transaction_id',
            ),
            'cash_document_id' => self::nullableInteger(
                $row,
                'cash_document_id',
            ),
            'actual_payment_date' => self::text(
                $row,
                'actual_payment_date',
            ),
            'evidence_amount_minor' => self::integer(
                $row,
                'evidence_amount_minor',
            ),
            'evidence_currency_code' => self::text(
                $row,
                'evidence_currency_code',
            ),
            'evidence_fact_hash' => self::hash(
                $row,
                'evidence_fact_hash',
            ),
            'reversed_minor' => $reversedMinor,
        ];
    }

    /** @return array<string,mixed> */
    private static function row(mixed $value, string $context): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new \UnexpectedValueException(
                "Databáze vrátila neplatný {$context}.",
            );
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    "Databázový {$context} nemá textové klíče.",
                );
            }
            $result[$key] = $item;
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    private static function integer(array $row, string $field): int
    {
        return self::scalarInteger(
            $row[$field] ?? null,
            "hodnota {$field}",
        );
    }

    private static function scalarInteger(mixed $value, string $context): int
    {
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException(
                "Databázová {$context} není celé číslo.",
            );
        }
        $result = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($result)) {
            throw new \UnexpectedValueException(
                "Databázová {$context} není celé číslo.",
            );
        }

        return $result;
    }

    /** @param array<string,mixed> $row */
    private static function nullableInteger(
        array $row,
        string $field,
    ): ?int {
        return ($row[$field] ?? null) === null
            ? null
            : self::integer($row, $field);
    }

    /** @param array<string,mixed> $row */
    private static function text(array $row, string $field): string
    {
        $value = $row[$field] ?? null;
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není neprázdný text.",
            );
        }

        return $value;
    }

    /** @param array<string,mixed> $row */
    private static function hash(array $row, string $field): string
    {
        $value = self::text($row, $field);
        if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            throw new \UnexpectedValueException(
                "Databázová hodnota {$field} není SHA-256.",
            );
        }

        return $value;
    }
}
