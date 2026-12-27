<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Cash;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\DocumentLinkRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Repository\DocumentViewerContext;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use MyInvoice\Service\Accounting\Dimension\DimensionService;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Accounting\DocumentPaymentLinks;
use MyInvoice\Service\Accounting\PostingService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentException;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\PurchaseInvoicePdfArchiver;

final class CashReceiptConversionService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseInvoiceRepository $invoices,
        private readonly CashDocumentService $cash,
        private readonly DocumentLockService $locks,
        private readonly DocumentPaymentLinks $payments,
        private readonly DimensionService $dimensions,
        private readonly PurchaseInvoicePdfArchiver $archive,
        private readonly DocumentStorage $storage,
        private readonly DocumentRepository $documents,
        private readonly DocumentLinkRepository $links,
        private readonly ActivityLogger $activity,
        private readonly PostingService $posting,
    ) {}

    public function preview(int $supplierId, int $invoiceId, array $options): array
    {
        [$data, $header] = $this->prepare($supplierId, $invoiceId, $options, false);
        $code = $data['counter_account_code'];
        return ['dimensions' => $header, 'expense_account_code' => $code === null ? null
            : $this->posting->redirectedAccountCode($supplierId, $code, $data['issue_date'])];
    }

    public function convert(int $supplierId, int $invoiceId, array $options, int $userId): int
    {
        $pdo = $this->db->pdo();
        if (!$pdo->inTransaction()) {
            throw new \LogicException('Převod účtenky vyžaduje transakci.');
        }
        $lock = $pdo->prepare('SELECT status FROM purchase_invoices WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $lock->execute([$supplierId, $invoiceId]);
        if ($lock->fetchColumn() !== 'draft') {
            throw new CashException('receipt_draft_required', 'Koncept účtenky již není dostupný.', 409);
        }
        [$data, $header] = $this->prepare($supplierId, $invoiceId, $options, true);
        $cashId = (int) $this->cash->create($supplierId, $data, $userId)['id'];
        if ($header) {
            try {
                $this->dimensions->saveDocument($supplierId, 'cash_document', $cashId, $header, null);
            } catch (DimensionException $e) {
                throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
        }
        $issued = ($options['issue'] ?? false) === true;
        $posted = $issued ? $this->cash->post($supplierId, $cashId, $userId) : null;
        if (!$this->invoices->setStatus($invoiceId, 'cancelled', $supplierId, requireUnbooked: true)) {
            throw new CashException('receipt_changed', 'Účtenka se mezitím změnila. Obnovte náhled.', 409);
        }
        $this->attachOriginal($supplierId, $invoiceId, $cashId, $userId);
        $this->activity->log($issued ? 'cash.document_posted' : 'cash.document_created', $userId, 'cash_document', $cashId,
            ['purchase_invoice_id' => $invoiceId, 'doc_number' => $posted['doc_number'] ?? null], supplierId: $supplierId);
        $this->activity->log('purchase_invoice.converted_to_cash', $userId, 'purchase_invoice', $invoiceId,
            ['cash_document_id' => $cashId, 'status' => 'cancelled'], supplierId: $supplierId);
        return $cashId;
    }

    private function prepare(int $supplierId, int $invoiceId, array $options, bool $writing): array
    {
        $invoice = $this->invoices->find($invoiceId, $supplierId);
        if (!$invoice) {
            throw new CashException('receipt_not_found', 'Přijatý doklad nenalezen.', 404);
        }
        $data = CashReceiptDraft::fromInvoice($invoice, $options);
        $this->locks->reset();
        $lock = $this->locks->forPurchaseInvoice($invoice);
        if ($lock->booked || $lock->posted || $lock->inClosedPeriod || $lock->inClosingPeriod || $lock->dateLocked) {
            throw new CashException('receipt_locked', 'Zaúčtovanou nebo uzamčenou účtenku nelze převést.', 409);
        }
        if ($this->payments->existsForDocuments($supplierId, 'purchase_invoice', [$invoiceId], $writing)) {
            throw new CashException('receipt_payment_link', 'Účtenka už je spojena s jinou úhradou.', 409);
        }
        $doc = $this->cash->previewCreate($supplierId, $data);
        foreach ($doc['vat_lines'] as $index => $line) {
            if ($line['vat_amount'] !== $data['vat_lines'][$index]['vat_amount']
                || $line['base_amount'] !== $data['vat_lines'][$index]['base_amount']) {
                throw new CashException('receipt_vat_difference', 'Výpočet DPH v pokladně se liší od účtenky. Zpracujte ji přes přijaté doklady.');
            }
        }
        $this->originalPath($supplierId, $invoice);
        $header = $options['dimensions'] ?? [];
        try {
            if ($this->dimensions->enabled($supplierId)) {
                $assigned = $this->dimensions->documentDimensions($supplierId, 'purchase_invoice', $invoiceId);
                if ($assigned['items'] || $assigned['splits']) {
                    throw new CashException('receipt_dimensions', 'Rozpis dimenzí na položkách nebo mezi více hodnot převeďte přes přijaté doklady.');
                }
                $header = array_replace($assigned['header'], $header);
                $header = $this->dimensions->normalize($supplierId, $header);
            } elseif ($header) {
                throw new CashException('receipt_dimensions', 'Firma nemá zapnuté dimenze.');
            }
        } catch (DimensionException $e) {
            throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        return [$data, $header];
    }

    private function originalPath(int $supplierId, array $invoice): array
    {
        $relative = (string) ($invoice['pdf_path'] ?? '');
        if ($relative === '') {
            return [null, null];
        }
        $path = $this->archive->resolveAbsolutePath($relative);
        $tenant = realpath($this->archive->archiveRoot() . '/supplier-' . $supplierId);
        if (!$path || !$tenant || !str_starts_with($path, $tenant . DIRECTORY_SEPARATOR)
            || !is_readable($path) || @file_get_contents($path, false, null, 0, 5) !== '%PDF-') {
            throw new CashException('receipt_scan_missing', 'Originál přijatého dokladu není dostupný. Zkontrolujte přiložené PDF.', 409);
        }
        if (filesize($path) > $this->storage->maxFileBytes()) {
            throw new CashException('receipt_scan_size', 'Velikost originálu překračuje limit příloh.', 413);
        }
        $hash = hash_file('sha256', $path);
        if (!$hash || (!empty($invoice['pdf_hash']) && !hash_equals($invoice['pdf_hash'], $hash)
            && $relative !== PurchaseInvoicePdfArchiver::shardedRelPath($supplierId, $hash))) {
            throw new CashException('receipt_scan_changed', 'Obsah skenu neodpovídá archivu. Ověřte původní doklad.', 409);
        }
        return [$path, $hash];
    }

    public function attachOriginal(int $supplierId, int $invoiceId, int $cashDocumentId, int $userId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT pdf_path, pdf_hash, pdf_original_name FROM purchase_invoices WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $invoiceId]);
        $invoice = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$invoice || !$this->links->entityBelongsToSupplier('cash_document', $cashDocumentId, $supplierId)) {
            throw new CashException('receipt_not_found', 'Přijatý nebo pokladní doklad nenalezen.', 404);
        }
        [$path, $hash] = $this->originalPath($supplierId, $invoice);
        if (!$path) {
            return;
        }
        $viewer = DocumentViewerContext::companyOnly();
        $linked = $this->documents->listByEntity($supplierId, 'cash_document', $cashDocumentId, $viewer);
        if (in_array($hash, array_column($linked, 'sha256'), true)) {
            return;
        }
        $source = $this->documents->listByEntity($supplierId, 'purchase_invoice', $invoiceId, $viewer);
        $id = array_column($source, 'id', 'sha256')[$hash] ?? null;
        if ($id === null) {
            $name = $this->storage->sanitizeFilename((string) ($invoice['pdf_original_name'] ?: "Doklad-$invoiceId.pdf"));
            $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 245) . '.pdf';
            try {
                $temporary = $this->storage->tmpPath($supplierId);
                if (!@copy($path, $temporary)) {
                    @unlink($temporary);
                    throw new CashException('receipt_copy', 'Kopii skenu se nepodařilo uložit.', 500);
                }
                $stored = $this->storage->storeFromTemp($temporary, $supplierId, $name);
            } catch (DocumentException $e) {
                throw new CashException($e->errorCode, $e->getMessage(), $e->httpStatus);
            }
            if (!hash_equals($hash, $stored['sha256'])) {
                throw new CashException('receipt_scan_changed', 'Sken se během převodu změnil. Obnovte náhled.', 409);
            }
            $id = $this->documents->insert($stored + [
                'supplier_id' => $supplierId, 'original_name' => $name, 'title' => $name, 'uploaded_by' => $userId,
                'folder_id' => null, 'description' => null,
            ]);
        }
        $this->links->attach($supplierId, $id, 'cash_document', $cashDocumentId);
        $this->activity->log('document.attached', $userId, 'document', $id,
            ['entity_type' => 'cash_document', 'entity_id' => $cashDocumentId, 'purchase_invoice_id' => $invoiceId], supplierId: $supplierId);
    }
}
