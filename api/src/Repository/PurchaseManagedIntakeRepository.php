<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use PDO;

final class PurchaseManagedIntakeRepository
{
    public const SOURCES = ['portal', 'document_request', 'staff', 'email', 'cloud', 'folder'];

    public function __construct(private readonly Connection $db) {}

    public function enabled(int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_VALUE(configuration, '$.managed') = 1
               FROM purchase_approval_workflow_settings WHERE supplier_id = ?"
        );
        $stmt->execute([$supplierId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function record(
        int $supplierId,
        int $submissionId,
        string $source,
        string $reference,
        string $filename,
        bool $duplicate,
        ?\DateTimeImmutable $receivedAt,
    ): void {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO purchase_intake_deliveries (supplier_id, submission_id, source, delivery_ref, original_name, duplicate, received_at)
             VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id'
        );
        $stmt->execute([
            $supplierId, $submissionId, $source, hash('sha256', $reference), mb_substr($filename, 0, 255), (int) $duplicate,
            $receivedAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') ?? gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function recordRepeat(int $supplierId, int $submissionId, string $source, string $reference, string $filename): void
    {
        if ($this->enabled($supplierId)) {
            $stmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM purchase_invoice_submissions WHERE supplier_id = ? AND id = ?'
            );
            $stmt->execute([$supplierId, $submissionId]);
            if ($stmt->fetchColumn() !== false) {
                $this->record($supplierId, $submissionId, $source, $reference, $filename, true, null);
            }
        }
    }

    public function deliveries(int $supplierId, int $submissionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, source, original_name, duplicate, received_at FROM purchase_intake_deliveries
             WHERE supplier_id = ? AND submission_id = ? ORDER BY id DESC LIMIT 50'
        );
        $stmt->execute([$supplierId, $submissionId]);
        return array_map(static fn (array $row): array => ['duplicate' => (bool) $row['duplicate']] + $row, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function related(int $supplierId, int $submissionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT sibling.submission_id AS id, d.original_name
               FROM purchase_intake_deliveries original
               JOIN purchase_intake_deliveries sibling
                 ON sibling.supplier_id = original.supplier_id AND sibling.source = original.source
                AND sibling.delivery_ref = original.delivery_ref AND sibling.submission_id <> original.submission_id
               JOIN purchase_invoice_submissions s ON s.id = sibling.submission_id AND s.supplier_id = sibling.supplier_id
               JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
              WHERE original.supplier_id = ? AND original.submission_id = ?
                AND s.status = \'submitted\' AND s.intake_parent_id IS NULL
              ORDER BY sibling.submission_id DESC LIMIT 30'
        );
        $stmt->execute([$supplierId, $submissionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function attachments(int $supplierId, int $submissionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.id, s.document_id, d.original_name, s.intake_attachment_kind AS kind, s.intake_attachment_warning AS warning
               FROM purchase_invoice_submissions s
               JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND s.intake_parent_id = ? ORDER BY s.id LIMIT 100'
        );
        $stmt->execute([$supplierId, $submissionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function invoiceEvidence(int $supplierId, int $invoiceId): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT s.id AS submission_id, d.original_name, s.submitted_via, s.created_at, s.extraction_source,
                    s.split_parent_id, s.split_page_range, s.intake_parent_id AS parent_id
               FROM purchase_invoice_submissions s
               JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND s.purchase_invoice_id = ? ORDER BY s.id DESC LIMIT 30'
        );
        $stmt->execute([$supplierId, $invoiceId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return [];

        $ids = array_column($rows, 'submission_id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $params = [$supplierId, ...$ids];
        $events = $pdo->prepare(
            "SELECT id, submission_id, source, original_name, duplicate, received_at
               FROM (
                 SELECT id, submission_id, source, original_name, duplicate, received_at,
                        ROW_NUMBER() OVER (PARTITION BY submission_id ORDER BY id DESC) AS position
                   FROM purchase_intake_deliveries WHERE supplier_id = ? AND submission_id IN ($marks)
               ) ordered WHERE position <= 50 ORDER BY id DESC"
        );
        $events->execute($params);
        $attachments = $pdo->prepare(
            "SELECT s.id, s.intake_parent_id, s.document_id, d.original_name, s.intake_attachment_kind AS kind, s.intake_attachment_warning AS warning
               FROM purchase_invoice_submissions s
               JOIN documents d ON d.id = s.document_id AND d.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND s.intake_parent_id IN ($marks) ORDER BY s.id"
        );
        $attachments->execute($params);
        $bySubmission = [];
        foreach ($events->fetchAll(PDO::FETCH_ASSOC) as $event) {
            $bySubmission[$event['submission_id']]['deliveries'][] = ['duplicate' => (bool) $event['duplicate']] + $event;
        }
        foreach ($attachments->fetchAll(PDO::FETCH_ASSOC) as $attachment) {
            $bySubmission[$attachment['intake_parent_id']]['attachments'][] = $attachment;
        }
        return array_map(static fn (array $row): array => $row + ($bySubmission[$row['submission_id']] ?? [])
            + ['related' => [], 'attachments' => [], 'deliveries' => []], $rows);
    }

    public function settings(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT permitted_sources, monthly_limit FROM purchase_intake_ai_settings WHERE supplier_id = ?'
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $month = gmdate('Y-m-01');
        $usage = $this->db->pdo()->prepare(
            'SELECT attempts FROM purchase_intake_ai_usage WHERE supplier_id = ? AND month_start = ?'
        );
        $usage->execute([$supplierId, $month]);
        return [
            'permitted_sources' => $row === false ? self::SOURCES : json_decode($row['permitted_sources'], true, flags: JSON_THROW_ON_ERROR),
            'monthly_limit' => isset($row['monthly_limit']) ? (int) $row['monthly_limit'] : null,
            'attempts' => (int) $usage->fetchColumn(),
            'month_start' => $month,
        ];
    }

    public function saveSettings(int $supplierId, array $sources, ?int $limit): void
    {
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_intake_ai_settings (supplier_id, permitted_sources, monthly_limit) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE permitted_sources = VALUES(permitted_sources), monthly_limit = VALUES(monthly_limit)'
        )->execute([$supplierId, json_encode(array_values($sources), JSON_THROW_ON_ERROR), $limit]);
    }

    public function reserveAiAttempt(int $supplierId, string $source): void
    {
        if (!$this->enabled($supplierId)) return;
        $configuration = $this->settings($supplierId);
        if (!in_array($source, $configuration['permitted_sources'], true)) {
            throw new PurchaseInvoiceSubmissionException('intake_ai_source_disabled', 'Pro tento zdroj je v podatelně vypnuté AI vytěžování. Doklad lze zpracovat ručně.', 422);
        }

        $pdo = $this->db->pdo();
        $pdo->prepare(
            'INSERT INTO purchase_intake_ai_usage (supplier_id, month_start) VALUES (?, ?) ON DUPLICATE KEY UPDATE attempts = attempts'
        )->execute([$supplierId, $configuration['month_start']]);
        $limit = $configuration['monthly_limit'];
        $query = 'UPDATE purchase_intake_ai_usage SET attempts = attempts + 1 WHERE supplier_id = ? AND month_start = ?';
        $parameters = [$supplierId, $configuration['month_start']];
        if ($limit !== null) {
            $query .= ' AND attempts < ?';
            $parameters[] = $limit;
        }
        $reservation = $pdo->prepare($query);
        $reservation->execute($parameters);
        if ($reservation->rowCount() !== 1) {
            throw new PurchaseInvoiceSubmissionException('intake_ai_limit_reached', 'Podatelna vyčerpala měsíční limit AI vytěžování. Doklad lze zpracovat ručně.', 422);
        }
    }
}
