<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\CloudInbox;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Auth\SecretEncryption;
use PDO;

final class CloudInboxJournal
{
    public function __construct(
        private readonly Connection $db,
        private readonly SecretEncryption $secrets,
    ) {}

    public function lock(CloudInboxSource $source): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$this->lockName($source)]);

        return (int) $stmt->fetchColumn() === 1;
    }

    public function unlock(CloudInboxSource $source): void
    {
        $this->db->pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->lockName($source)]);
    }

    /** @param list<CloudInboxItem> $items */
    public function knownItems(CloudInboxSource $source, array $items): array
    {
        if ($items === []) return [];

        $params = [$source->supplierId, $source->key];
        foreach ($items as $item) {
            $params[] = $item->id;
            $params[] = $item->revisionKey();
        }
        $pairs = implode(', ', array_fill(0, count($items), '(?, ?)'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT item_id, revision_key FROM purchase_invoice_cloud_items
             WHERE supplier_id = ? AND source_key = ? AND (item_id, revision_key) IN ({$pairs})"
        );
        $stmt->execute($params);
        $known = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $known[$row['item_id'] . ':' . $row['revision_key']] = true;
        }

        return $known;
    }

    /** @param int|null $targetSupplierId firma, do které podání odešlo (rozdělení podle odběratele) */
    public function record(CloudInboxSource $source, CloudInboxItem $item, ?int $submissionId, ?string $error, ?int $targetSupplierId = null): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_cloud_items
             (supplier_id, source_key, item_id, revision_key, submission_id, target_supplier_id, status, error_code)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$source->supplierId, $source->key, $item->id, $item->revisionKey(),
            $submissionId, $targetSupplierId !== null && $targetSupplierId !== $source->supplierId ? $targetSupplierId : null,
            $error === null ? 'received' : 'rejected', $error]);
    }

    /**
     * Podání přesunuté do jiné firmy: soubor v cloudu se archivuje, až ho zpracuje
     * cílová firma. Zrcadlo {@see \MyInvoice\Repository\BankEmailAttachmentIngestRepository::followMovedSubmission()}.
     */
    public function followMovedSubmission(int $oldSubmissionId, int $newSubmissionId, int $targetSupplierId): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_items
                SET submission_id = ?, target_supplier_id = IF(supplier_id = ?, NULL, ?)
              WHERE submission_id = ?'
        )->execute([$newSubmissionId, $targetSupplierId, $targetSupplierId, $oldSubmissionId]);
    }

    /**
     * Zpracované doklady k archivaci; `document_supplier_id` = firma, ve které podání
     * a originál jsou (firma disku, nebo firma, kam doklad odešel).
     */
    public function readyToArchive(CloudInboxSource $source): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT item_id, revision_key, s.document_sha256, d.filename, s.supplier_id AS document_supplier_id
               FROM purchase_invoice_cloud_items c
               JOIN purchase_invoice_submissions s ON s.supplier_id = COALESCE(c.target_supplier_id, c.supplier_id) AND s.id = c.submission_id
               JOIN documents d ON d.supplier_id = s.supplier_id AND d.id = s.document_id
              WHERE c.supplier_id = ? AND c.source_key = ? AND c.status = 'received' AND s.status = 'processed'
                AND d.deleted_at IS NULL
                AND (
                  (s.purchase_invoice_id IS NOT NULL AND s.extraction_source <> 'pdf_split')
                  OR (
                    s.extraction_source = 'pdf_split'
                    AND EXISTS (SELECT 1 FROM purchase_invoice_submissions part
                                 WHERE part.supplier_id = s.supplier_id AND part.split_parent_id = s.id)
                    AND NOT EXISTS (SELECT 1 FROM purchase_invoice_submissions part
                                     WHERE part.supplier_id = s.supplier_id AND part.split_parent_id = s.id
                                       AND (part.status <> 'processed' OR part.purchase_invoice_id IS NULL))
                  )
                )
              ORDER BY c.archive_attempted_at, c.created_at, c.item_id, c.revision_key
              LIMIT 50"
        );
        $stmt->execute([$source->supplierId, $source->key]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function archiveResult(CloudInboxSource $source, string $id, string $revision, string $status, ?string $error = null): void
    {
        $this->db->pdo()->prepare(
            'UPDATE purchase_invoice_cloud_items SET status = ?, error_code = ?, archive_attempted_at = CURRENT_TIMESTAMP
              WHERE supplier_id = ? AND source_key = ? AND item_id = ? AND revision_key = ? AND status = ?'
        )->execute([$status, $error, $source->supplierId, $source->key, $id, $revision, 'received']);
    }

    public function refreshToken(CloudInboxSource $source): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT refresh_token_enc FROM purchase_invoice_cloud_tokens WHERE supplier_id = ? AND source_key = ?'
        );
        $stmt->execute([$source->supplierId, $source->key]);
        $encrypted = $stmt->fetchColumn();

        return is_string($encrypted) ? $this->secrets->decryptFor($encrypted, $this->tokenContext($source)) : null;
    }

    public function storeRefreshToken(CloudInboxSource $source, #[\SensitiveParameter] string $token): void
    {
        $encrypted = $this->secrets->encryptFor($token, $this->tokenContext($source));
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_invoice_cloud_tokens (supplier_id, source_key, refresh_token_enc)
             VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE refresh_token_enc = VALUES(refresh_token_enc)'
        )->execute([$source->supplierId, $source->key, $encrypted]);
    }

    private function lockName(CloudInboxSource $source): string
    {
        return hash('sha256', 'cloud-purchase-inbox:' . $source->key . ':' . $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn());
    }

    private function tokenContext(CloudInboxSource $source): string
    {
        return "purchase-invoice-cloud:{$source->key}:{$source->clientId}";
    }
}
