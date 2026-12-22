<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentLinkRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\InboxPairVerifier;
use MyInvoice\Service\Import\InvoiceExtractionRouter;
use PDO;

final class PurchaseManagedIntake
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseManagedIntakeRepository $intake,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly DocumentLinkRepository $links,
        private readonly DocumentStorage $storage,
        private readonly InvoiceExtractionRouter $router,
        private readonly InboxPairVerifier $pairVerifier,
        private readonly ActivityLogger $logger,
    ) {}

    public function evidence(int $supplierId, int $id): ?array
    {
        $row = $this->submissions->find($id, $supplierId);
        if ($row === null) return null;
        return [
            'submission_id' => $id,
            'original_name' => $row['original_name'],
            'submitted_via' => $row['submitted_via'],
            'created_at' => $row['created_at'],
            'extraction_source' => $row['extraction_source'],
            'split_parent_id' => $row['split_parent_id'],
            'split_page_range' => $row['split_page_range'] ?? null,
            'parent_id' => $row['intake_parent_id'],
            'deliveries' => $this->intake->deliveries($supplierId, $id),
            'related' => $this->intake->related($supplierId, $id),
            'attachments' => $this->intake->attachments($supplierId, $id),
        ];
    }

    public function link(int $supplierId, int $id, int $attachmentId, ?string $kind, ?int $actorId = null): void
    {
        if ($id === $attachmentId) $this->invalidAttachment();
        $warning = $kind === 'representation' ? $this->pairWarning($supplierId, $id, $attachmentId) : null;
        $pdo = $this->db->pdo();
        $owner = !$pdo->inTransaction();
        if ($owner) $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT id, intake_parent_id, status, document_id, purchase_invoice_id, bank_transaction_id,
                        split_parent_id, extraction_source, supersedes_submission_id
                   FROM purchase_invoice_submissions
                  WHERE supplier_id = ? AND id IN (?, ?) ORDER BY id FOR UPDATE'
            );
            $stmt->execute([$supplierId, $id, $attachmentId]);
            $rows = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
            $primary = $rows[$id] ?? null;
            $attachment = $rows[$attachmentId] ?? null;
            if ($primary === null || $attachment === null) $this->invalidAttachment();
            $existingParent = (int) $attachment['intake_parent_id'];
            if ($primary['intake_parent_id'] !== null || !in_array($primary['status'], ['submitted', 'processed'], true)
                || ($kind === null && $existingParent !== $id)
                || ($kind !== null && ($existingParent !== 0 && $existingParent !== $id))) {
                $this->invalidAttachment();
            }
            if ($kind !== null && $existingParent === 0) {
                if ($attachment['status'] !== 'submitted' || $attachment['purchase_invoice_id'] !== null
                    || $attachment['bank_transaction_id'] !== null || $attachment['supersedes_submission_id'] !== null
                    || $attachment['split_parent_id'] !== null || $primary['extraction_source'] === 'pdf_split'
                    || $this->intake->attachments($supplierId, $attachmentId) !== []) {
                    $this->invalidAttachment();
                }
                $otherLinks = $pdo->prepare(
                    'SELECT 1 FROM document_links WHERE document_id = ? AND supplier_id = ?
                     UNION ALL SELECT 1 FROM document_requests WHERE submission_id = ? AND supplier_id = ? LIMIT 1'
                );
                $otherLinks->execute([(int) $attachment['document_id'], $supplierId, $attachmentId, $supplierId]);
                if ($otherLinks->fetchColumn() !== false) $this->invalidAttachment();
                if (count($this->intake->attachments($supplierId, $id)) >= 100) $this->invalidAttachment();
            }
            $invoiceId = (int) $primary['purchase_invoice_id'];
            if ($invoiceId > 0) {
                $invoice = $pdo->prepare('SELECT status, approval_status FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
                $invoice->execute([$supplierId, $invoiceId]);
                $state = $invoice->fetch(PDO::FETCH_ASSOC);
                if ($state === false || $state['status'] !== 'draft' || in_array($state['approval_status'], ['pending', 'approved'], true)) {
                    $this->invalidAttachment();
                }
                if ($kind === null) {
                    $this->links->detach($supplierId, (int) $attachment['document_id'], 'purchase_invoice', $invoiceId);
                } else {
                    $this->links->attach($supplierId, (int) $attachment['document_id'], 'purchase_invoice', $invoiceId);
                }
            }
            $pdo->prepare(
                'UPDATE purchase_invoice_submissions SET intake_parent_id = ?, intake_attachment_kind = ?, intake_attachment_warning = ? WHERE supplier_id = ? AND id = ?'
            )->execute([$kind === null ? null : $id, $kind, $warning, $supplierId, $attachmentId]);
            $this->logger->log(
                $kind === null ? 'purchase_invoice_submission.attachment_detached' : 'purchase_invoice_submission.attachment_linked',
                $actorId, 'purchase_invoice_submission', $id, ['attachment_id' => $attachmentId, 'kind' => $kind], supplierId: $supplierId,
            );
            if ($owner) $pdo->commit();
        } catch (\Throwable $e) {
            if ($owner && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private function pairWarning(int $supplierId, int $primaryId, int $attachmentId): ?string
    {
        $primary = $this->submissions->find($primaryId, $supplierId);
        $attachment = $this->submissions->find($attachmentId, $supplierId);
        if ($primary === null || $attachment === null) return null;
        $firstExt = strtolower(pathinfo($primary['original_name'], PATHINFO_EXTENSION));
        $secondExt = strtolower(pathinfo($attachment['original_name'], PATHINFO_EXTENSION));
        if ($secondExt === 'pdf') {
            [$primary, $attachment] = [$attachment, $primary];
            [$firstExt, $secondExt] = [$secondExt, $firstExt];
        }
        if ($firstExt !== 'pdf' || !in_array($secondExt, ['isdoc', 'isdocx', 'xml'], true)) return null;
        $pdf = $this->originalBytes($primary, $supplierId);
        $data = $this->originalBytes($attachment, $supplierId);
        if ($pdf === null || $data === null) return null;
        $parsed = $this->router->decide($data, $secondExt)->parsed['invoices'] ?? [];
        if (count($parsed) !== 1) return null;
        return $this->pairVerifier->verify($pdf, $parsed[0]);
    }

    private function originalBytes(array $row, int $supplierId): ?string
    {
        if ((int) $row['size_bytes'] > 20 * 1024 * 1024) return null;
        $path = $this->storage->pathFor($supplierId, $row['document_sha256'], $row['document_filename']);
        $bytes = is_file($path) ? @file_get_contents($path, length: 20 * 1024 * 1024) : false;
        return $bytes === false ? null : $bytes;
    }

    private function invalidAttachment(): never
    {
        throw new PurchaseInvoiceSubmissionException('intake_attachment_conflict', 'Přílohu nelze přiřadit v aktuálním stavu dokladů.', 409);
    }
}
