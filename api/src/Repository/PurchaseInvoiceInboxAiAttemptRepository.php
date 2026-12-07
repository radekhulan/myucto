<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use PDO;

final class PurchaseInvoiceInboxAiAttemptRepository
{
    public function __construct(private readonly Connection $db) {}

    public function tryLock(int $supplierId, string $sha256): ?string
    {
        $name = NamedLockName::for($this->db, 'purchase_inbox_ai', $supplierId . ':' . $sha256);
        $stmt = $this->db->pdo()->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$name]);
        return (int) $stmt->fetchColumn() === 1 ? $name : null;
    }

    public function releaseLock(string $name): void
    {
        $this->db->pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
    }

    /** @return array{attempts: int, retry_after: ?string, blocked: bool}|null */
    public function find(int $supplierId, string $sha256): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT attempts, retry_after, (retry_after IS NULL OR retry_after > UTC_TIMESTAMP()) AS blocked
               FROM purchase_invoice_inbox_ai_attempts WHERE supplier_id = ? AND sha256 = ?'
        );
        $stmt->execute([$supplierId, $sha256]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'attempts' => (int) $row['attempts'],
            'retry_after' => $row['retry_after'],
            'blocked' => (bool) $row['blocked'],
        ];
    }

    public function startAttempt(int $supplierId, string $sha256, int $attempts, int $delayMinutes): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_inbox_ai_attempts (supplier_id, sha256, attempts, last_attempt_at, retry_after)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), TIMESTAMPADD(MINUTE, ?, UTC_TIMESTAMP()))
             ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), last_attempt_at = VALUES(last_attempt_at),
                                     retry_after = VALUES(retry_after)'
        );
        $stmt->execute([$supplierId, $sha256, $attempts, $delayMinutes]);
    }

    public function failAttempt(int $supplierId, string $sha256, ?int $delayMinutes): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_inbox_ai_attempts
                SET last_attempt_at = UTC_TIMESTAMP(), retry_after = TIMESTAMPADD(MINUTE, ?, UTC_TIMESTAMP())
              WHERE supplier_id = ? AND sha256 = ?'
        )->execute([$delayMinutes, $supplierId, $sha256]);
    }

    public function clear(int $supplierId, string $sha256): void
    {
        $this->db->pdo()->prepare(
            'DELETE FROM purchase_invoice_inbox_ai_attempts WHERE supplier_id = ? AND sha256 = ?'
        )->execute([$supplierId, $sha256]);
    }
}
