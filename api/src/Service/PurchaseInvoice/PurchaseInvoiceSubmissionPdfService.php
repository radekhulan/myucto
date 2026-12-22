<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Repository\PurchaseManagedIntakeRepository;
use MyInvoice\Repository\DocumentRepository;
use MyInvoice\Service\Document\DocumentStorage;
use MyInvoice\Service\Import\PurchaseInvoicePdfSplitter;
use MyInvoice\Service\Import\AiPdfBundleBoundaryDetector;

final class PurchaseInvoiceSubmissionPdfService
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly PurchaseInvoiceSubmissionProcessingService $processing,
        private readonly PurchaseInvoiceSubmissionUploadService $upload,
        private readonly DocumentStorage $storage,
        private readonly PurchaseInvoicePdfSplitter $splitter,
        private readonly SubmissionOriginalFiler $filer,
        private readonly AiPdfBundleBoundaryDetector $aiPlan,
        private readonly DocumentRepository $documents,
        private readonly PurchaseManagedIntakeRepository $intake,
    ) {}

    public function plan(int $id, int $supplierId, bool $useAi = false): array
    {
        $parent = $this->parent($id, $supplierId);
        $bytes = $this->bytes($parent);
        $plan = $this->splitter->plan($bytes);
        if (($parent['extraction_source'] ?? '') === 'pdf_split') {
            $plan['ranges'] = array_column($this->submissions->splitChildren($supplierId, $id), 'split_page_range');
            $plan['uncertain'] = false;
        } elseif ($useAi && $plan['splittable'] && $plan['uncertain']) {
            $this->intake->reserveAiAttempt($supplierId, (string) $parent['submitted_via']);
            try {
                return $this->aiPlan->plan($supplierId, $bytes);
            } catch (\RuntimeException) {
                throw new PurchaseInvoiceSubmissionException('ai_plan_failed', 'AI návrh není dostupný. Rozsahy můžete zadat ručně.', 503);
            }
        }
        return $plan;
    }

    public function extract(int $id, int $supplierId, int $userId, array $ranges, bool $allowAi, bool $withoutItems): array
    {
        if (!$allowAi) {
            throw new PurchaseInvoiceSubmissionException('ai_permission_required', 'Pro AI vytěžení chybí oprávnění.', 403);
        }
        $parent = $this->parent($id, $supplierId);
        if (($parent['extraction_source'] ?? '') !== 'pdf_split') {
            $bytes = $this->bytes($parent);
            $parts = $this->splitter->split($bytes, $ranges);
            $ranges = array_map('strval', array_keys($parts));
            $this->persist($id, $supplierId, $userId, $parts);
        }
        $children = $this->submissions->splitChildren($supplierId, $id);
        $saved = array_column($children, 'split_page_range');
        $last = explode('-', (string) end($saved));
        if ($saved === [] || $this->splitter->normalizedRanges($ranges, (int) end($last)) !== $saved) {
            throw new PurchaseInvoiceSubmissionException('split_plan_changed', 'U tohoto podání již byly uloženy jiné rozsahy stran.', 409);
        }
        $errors = [];
        $duplicate = true;
        foreach ($children as $child) {
            if ($child['status'] === 'processed' && (int) $child['purchase_invoice_id'] > 0) {
                continue;
            }
            try {
                $result = $this->processing->extract((int) $child['id'], $supplierId, $userId, true, $withoutItems);
                $duplicate = $duplicate && $result['duplicate'];
            } catch (PurchaseInvoiceSubmissionException $e) {
                $duplicate = false;
                $errors[(int) $child['id']] = $e->getMessage();
            }
        }
        return $this->processing->splitResult($supplierId, $id, $errors, $duplicate);
    }

    private function parent(int $id, int $supplierId): array
    {
        $parent = $this->submissions->find($id, $supplierId);
        if ($parent === null) {
            throw new PurchaseInvoiceSubmissionException('not_found', 'Podání nebylo nalezeno.', 404);
        }
        $this->checkParent($parent);
        return $parent;
    }

    private function checkParent(array $parent): void
    {
        $existingSplit = $parent['status'] === 'processed' && $parent['extraction_source'] === 'pdf_split';
        $available = $parent['status'] === 'submitted' && empty($parent['purchase_invoice_id']) && empty($parent['replacement_submission_id']);
        if (!empty($parent['intake_parent_id']) || !empty($parent['intake_attachment_count'])) {
            throw new PurchaseInvoiceSubmissionException('intake_attachments_present', 'Před rozdělením vraťte související přílohy do podatelny a pak je přiřaďte jednotlivým částem.', 409);
        }
        if (!empty($parent['split_parent_id']) || (!$existingSplit && !$available)) {
            throw new PurchaseInvoiceSubmissionException('invalid_status', 'Podání v tomto stavu nelze rozdělit.', 409);
        }
        if (strtolower(pathinfo($parent['original_name'], PATHINFO_EXTENSION)) !== 'pdf') {
            throw new PurchaseInvoiceSubmissionException('unsupported_format', 'Na stránky lze rozdělit pouze PDF.', 415);
        }
    }

    private function bytes(array $parent): string
    {
        $path = $this->storage->pathFor((int) $parent['supplier_id'], $parent['document_sha256'], $parent['document_filename']);
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new PurchaseInvoiceSubmissionException('source_missing', 'Originální soubor není v úložišti dostupný.', 500);
        }
        return $bytes;
    }

    private function persist(int $id, int $supplierId, int $userId, array $parts): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Rozdělení podání musí vlastnit transakci zápisu do DMS.');
        }
        $created = [];
        $pdo->beginTransaction();
        try {
            $parent = $this->submissions->findForUpdate($id, $supplierId);
            if ($parent === null) {
                throw new PurchaseInvoiceSubmissionException('not_found', 'Podání nebylo nalezeno.', 404);
            }
            $this->checkParent($parent);
            if (($parent['extraction_source'] ?? '') !== 'pdf_split') {
                $this->createChildren($parent, $parts, $created);
                if (!$this->submissions->finishSplitParent($supplierId, $id, $userId)) {
                    throw new PurchaseInvoiceSubmissionException('invalid_status', 'Stav podání se mezitím změnil.', 409);
                }
                $this->filer->archive($supplierId, $parent);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($created as $child) {
                $this->storage->deleteIfOrphan($supplierId, $child['document_sha256'], $child['document_filename'], null, $this->documents, []);
            }
            throw $e;
        }
    }

    private function createChildren(array $parent, array $parts, array &$created): void
    {
        $supplierId = (int) $parent['supplier_id'];
        $stem = mb_substr(pathinfo($parent['original_name'], PATHINFO_FILENAME), 0, 140);
        $received = new \DateTimeImmutable($parent['created_at']);
        foreach ($parts as $range => $bytes) {
            $part = $this->upload->submitBytes($bytes, "$stem ($range).pdf", $supplierId, $parent['submitted_by'],
                $parent['submitted_via'], $parent['note'], $parent['document_kind_hint'], null, $received);
            if ($part['duplicate']) {
                throw new PurchaseInvoiceSubmissionException('split_submission_duplicate', 'Jedna z částí již byla předána jako samostatný originál.', 409);
            }
            $created[] = $part['submission'];
            $this->submissions->identifySplitChild($supplierId, (int) $part['submission']['id'], $parent, (string) $range);
        }
    }
}
