<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentLinkRepository;
use MyInvoice\Repository\DocumentRequestRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\ImageToPdfConverter;
use MyInvoice\Service\Import\InvoiceExtractionRouter;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;

/** Jediné místo, které ze staging podání udělá vazbu na výslednou fakturu. */
final class PurchaseInvoiceSubmissionCompletionService
{
    public function __construct(
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly DocumentLinkRepository $links,
        private readonly DocumentRequestRepository $requests,
        private readonly DocumentStorage $storage,
        private readonly PurchaseInvoicePdfArchiver $archiver,
        private readonly ImageToPdfConverter $images,
        private readonly InvoiceExtractionRouter $router,
        private readonly SubmissionOriginalFiler $filer,
        private readonly Connection $db,
        private readonly SubmissionDimensions $dimensions,
        private readonly PurchaseManagedIntakeRepository $intake,
    ) {}

    public function complete(
        int $submissionId,
        int $supplierId,
        int $purchaseInvoiceId,
        int $processedBy,
        string $source,
    ): void {
        $submission = $this->submissions->find($submissionId, $supplierId);
        if ($submission === null || (string) $submission['status'] !== 'processing') {
            throw new PurchaseInvoiceSubmissionException(
                'submission_not_claimed',
                'Podání není převzaté ke zpracování.',
                409,
            );
        }
        if (!$this->submissions->complete(
            $submissionId,
            $supplierId,
            $purchaseInvoiceId,
            $processedBy,
            $source,
        )) {
            throw new PurchaseInvoiceSubmissionException(
                'submission_state_changed',
                'Stav podání se mezitím změnil.',
                409,
            );
        }

        $documentId = (int) $submission['document_id'];
        $this->requests->markProcessedBySubmission($submissionId, $supplierId, $purchaseInvoiceId);
        if (!empty($submission['split_parent_id'])) {
            $this->db->pdo()->prepare("UPDATE document_requests SET purchase_invoice_id = ?
                WHERE supplier_id = ? AND submission_id = ? AND status = 'uploaded' AND purchase_invoice_id IS NULL")
                ->execute([$purchaseInvoiceId, $supplierId, $submission['split_parent_id']]);
        }
        $this->archiveOrigin($submission, $supplierId, $purchaseInvoiceId);
        // Originál shodný s PDF faktury se k faktuře neváže: detail by ho ukázal podruhé
        // vedle vlastního PDF dokladu. Jiný soubor (fotka převedená na PDF, ISDOCX) ano.
        if (!$this->isInvoicePdf($supplierId, $purchaseInvoiceId, (string) $submission['document_sha256'])) {
            $this->links->attach($supplierId, $documentId, 'purchase_invoice', $purchaseInvoiceId);
        }
        foreach ($this->intake->attachments($supplierId, $submissionId) as $attachment) {
            $this->links->attach($supplierId, (int) $attachment['document_id'], 'purchase_invoice', $purchaseInvoiceId);
        }
        $this->filer->archive($supplierId, $submission);
        // Středisko (a další dimenze) zvolené při nahrání → hlavička vzniklé faktury.
        $this->dimensions->applyToInvoice($supplierId, $submissionId, $purchaseInvoiceId);
    }

    private function isInvoicePdf(int $supplierId, int $purchaseInvoiceId, string $sha256): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT pdf_hash FROM purchase_invoices WHERE id = ? AND supplier_id = ?');
        $stmt->execute([$purchaseInvoiceId, $supplierId]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && $hash !== '' && hash_equals($hash, $sha256);
    }

    /** @param array<string,mixed> $submission */
    private function archiveOrigin(array $submission, int $supplierId, int $purchaseInvoiceId): void
    {
        $path = $this->storage->pathFor(
            $supplierId,
            (string) $submission['document_sha256'],
            (string) $submission['document_filename'],
        );
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($bytes) || $bytes === '') return;

        $name = (string) ($submission['original_name'] ?? 'doklad');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            $this->archiver->archiveBytes($purchaseInvoiceId, $supplierId, $bytes, $name);
            try {
                $decision = $this->router->decide($bytes, 'pdf');
                if ($decision->isdocXml !== null) {
                    $sourceName = preg_replace('/\.pdf$/i', '.isdoc', $name) ?: 'source.isdoc';
                    $this->archiver->archiveSourceBytes(
                        $purchaseInvoiceId,
                        $supplierId,
                        $decision->isdocXml,
                        $sourceName,
                        'isdoc',
                    );
                }
            } catch (\Throwable) {
            }
            return;
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            $mime = $this->images->detectImageMime($bytes);
            if ($mime !== null) {
                try {
                    $pdf = $this->images->convert($bytes, $mime);
                    $pdfName = preg_replace('/\.[^.]+$/', '.pdf', $name) ?: ($name . '.pdf');
                    $this->archiver->archiveBytes($purchaseInvoiceId, $supplierId, $pdf, $pdfName);
                } catch (\Throwable) {
                }
            }
            return;
        }
        if ($ext === 'isdocx') {
            $this->archiver->archiveSourceBytes(
                $purchaseInvoiceId,
                $supplierId,
                $bytes,
                $name,
                'isdocx',
            );
            try {
                $decision = $this->router->decide($bytes, 'isdocx');
                $pdf = $decision->isdocxPackage['pdf'] ?? null;
                if (is_string($pdf)) {
                    $pdfName = $decision->isdocxPackage['pdf_name']
                        ?? preg_replace('/\.isdocx$/i', '.pdf', $name)
                        ?? 'doklad.pdf';
                    $this->archiver->archiveBytes($purchaseInvoiceId, $supplierId, $pdf, (string) $pdfName);
                }
            } catch (\Throwable) {
            }
            return;
        }
        if (in_array($ext, ['isdoc', 'xml'], true)) {
            $this->archiver->archiveSourceBytes($purchaseInvoiceId, $supplierId, $bytes, $name, 'isdoc');
        }
    }
}
