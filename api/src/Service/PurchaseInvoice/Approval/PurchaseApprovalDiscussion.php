<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use PDO;

final class PurchaseApprovalDiscussion
{
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseInvoiceApprovalRepository $approvals,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
    ) {}

    public function list(
        int $supplierId, int $invoiceId, int $actorId, bool $writesInvoices, int $before = PHP_INT_MAX,
        bool $viewClientRequests = false, bool $linkClientRequests = false,
    ): array
    {
        $this->requireEnabled($supplierId);
        $assignees = $this->assignees($supplierId, $invoiceId);
        $stmt = $this->db->pdo()->prepare(
            "SELECT d.id, d.asked_by, d.assigned_to, d.target_accounting, d.question, d.answer, d.asked_at, d.answered_at, d.resolved_at,
                    asker.name AS asked_by_name, assignee.name AS assigned_to_name, answerer.name AS answered_by_name
              FROM purchase_approval_discussions d
              LEFT JOIN users asker ON asker.id = d.asked_by
              LEFT JOIN users assignee ON assignee.id = d.assigned_to
              LEFT JOIN users answerer ON answerer.id = d.answered_by
             WHERE d.supplier_id = ? AND d.purchase_invoice_id = ? AND d.id < ?"
              . ($writesInvoices ? '' : ' AND (d.asked_by = ? OR d.assigned_to = ?)')
              . ' ORDER BY d.id DESC LIMIT ' . (self::PAGE_SIZE + 1),
        );
        $params = [$supplierId, $invoiceId, $before];
        if (!$writesInvoices) array_push($params, $actorId, $actorId);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $canAsk = $writesInvoices ? $this->approvals->invoiceExists($supplierId, $invoiceId) : isset($assignees[$actorId]);
        if (!$canAsk && $rows === []) throw self::notFound();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        return [
            'data' => array_map(static function (array $row) use ($actorId, $writesInvoices): array {
                $recipient = $row['assigned_to'] === null ? null : (int) $row['assigned_to'];
                $open = $row['resolved_at'] === null;
                return [
                    'id' => (int) $row['id'],
                    'asked_by' => $row['asked_by_name'],
                    'assigned_to' => $row['assigned_to_name'],
                    'answered_by' => $row['answered_by_name'],
                    'question' => $row['question'],
                    'answer' => $row['answer'],
                    'asked_at' => $row['asked_at'],
                    'answered_at' => $row['answered_at'],
                    'resolved_at' => $row['resolved_at'],
                    'target_accounting' => (bool) $row['target_accounting'],
                    'can_answer' => $open && $row['answered_at'] === null
                        && ($recipient === $actorId || ((bool) $row['target_accounting'] && $writesInvoices && (int) $row['asked_by'] !== $actorId)),
                    'can_resolve' => $open && ($writesInvoices || (int) $row['asked_by'] === $actorId),
                ];
            }, $rows),
            'can_ask' => $canAsk,
            'assignees' => $writesInvoices ? array_values(array_diff_key($assignees, [$actorId => true])) : [],
            'next_before' => $more ? (int) end($rows)['id'] : null,
            'client_requests' => $writesInvoices && $viewClientRequests ? $this->clientRequests($supplierId, $invoiceId) : [],
            'can_link_client_requests' => $writesInvoices && $linkClientRequests,
        ];
    }

    /** @param array<string,mixed> $input */
    public function change(
        int $supplierId, int $invoiceId, int $actorId, bool $writesInvoices, array $input,
        bool $viewClientRequests = false, bool $linkClientRequests = false,
    ): array
    {
        $this->requireEnabled($supplierId);
        $action = $input['action'] ?? null;
        if (in_array($action, ['link_client_request', 'unlink_client_request'], true)) {
            if (!$writesInvoices || !$linkClientRequests) throw self::notFound();
            $this->changeClientRequestLink($supplierId, $invoiceId, $actorId, self::positiveId($input['document_request_id'] ?? null), $action);
            return $this->list($supplierId, $invoiceId, $actorId, $writesInvoices, viewClientRequests: $viewClientRequests, linkClientRequests: $linkClientRequests);
        }
        if (!in_array($action, ['ask', 'answer', 'resolve'], true)) {
            throw new PurchaseApprovalException('validation_failed', 'Neplatná operace s interním dotazem.', 422);
        }
        $id = $action !== 'ask' ? self::positiveId($input['discussion_id'] ?? null) : null;
        $recipient = $action === 'ask' && isset($input['assignee_id']) ? self::positiveId($input['assignee_id']) : null;
        $message = $action === 'resolve' ? null : self::message($input['message'] ?? null);
        $pdo = $this->db->pdo();
        $owns = !$pdo->inTransaction();
        if ($owns) $pdo->beginTransaction();
        try {
            if ($this->approvals->lockInvoice($supplierId, $invoiceId) === null) throw self::notFound();
            if ($action === 'ask') {
                $this->ask($supplierId, $invoiceId, $actorId, $writesInvoices, $recipient, $message);
            } else {
                $this->respond($supplierId, $invoiceId, $actorId, $writesInvoices, $id, $action, $message);
            }
            if ($owns) $pdo->commit();
        } catch (\Throwable $e) {
            if ($owns && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $this->list($supplierId, $invoiceId, $actorId, $writesInvoices, viewClientRequests: $viewClientRequests, linkClientRequests: $linkClientRequests);
    }

    private function clientRequests(int $supplierId, int $invoiceId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT dr.id, dr.description, dr.status, dr.deadline FROM purchase_approval_client_requests l
                JOIN document_requests dr ON dr.id = l.document_request_id AND dr.supplier_id = l.supplier_id
              WHERE l.supplier_id = ? AND l.purchase_invoice_id = ? ORDER BY l.linked_at DESC, dr.id DESC',
        );
        $stmt->execute([$supplierId, $invoiceId]);
        return array_map(static fn (array $row): array => ['id' => (int) $row['id']] + $row, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function changeClientRequestLink(int $supplierId, int $invoiceId, int $actorId, int $requestId, string $action): void
    {
        $pdo = $this->db->pdo();
        if (!$this->approvals->invoiceExists($supplierId, $invoiceId)) throw self::notFound();
        if ($action === 'unlink_client_request') {
            $pdo->prepare('DELETE FROM purchase_approval_client_requests
                WHERE supplier_id = ? AND purchase_invoice_id = ? AND document_request_id = ?')
                ->execute([$supplierId, $invoiceId, $requestId]);
            return;
        }
        $insert = $pdo->prepare(
            'INSERT INTO purchase_approval_client_requests (supplier_id, purchase_invoice_id, document_request_id, linked_by)
             SELECT dr.supplier_id, pi.id, dr.id, ? FROM document_requests dr
               JOIN purchase_invoices pi ON pi.supplier_id = dr.supplier_id AND pi.id = ?
              WHERE dr.supplier_id = ? AND dr.id = ?
             ON DUPLICATE KEY UPDATE document_request_id = VALUES(document_request_id)',
        );
        $insert->execute([$actorId, $invoiceId, $supplierId, $requestId]);
        if ($insert->rowCount() > 0) return;
        $exists = $pdo->prepare('SELECT 1 FROM purchase_approval_client_requests
            WHERE supplier_id = ? AND purchase_invoice_id = ? AND document_request_id = ?');
        $exists->execute([$supplierId, $invoiceId, $requestId]);
        if (!$exists->fetchColumn()) throw self::notFound();
    }

    private function ask(int $supplierId, int $invoiceId, int $actorId, bool $writesInvoices, ?int $recipient, string $message): void
    {
        $assignees = $this->assignees($supplierId, $invoiceId);
        if (!$writesInvoices && !isset($assignees[$actorId])) throw self::notFound();
        if ($recipient !== null && (!$writesInvoices || $recipient === $actorId || !isset($assignees[$recipient]))) {
            throw new PurchaseApprovalException('discussion_assignee_unavailable', 'Adresát už neřeší tento doklad.', 409);
        }
        $this->db->pdo()->prepare(
            'INSERT INTO purchase_approval_discussions (supplier_id, purchase_invoice_id, asked_by, assigned_to, target_accounting, question)
              VALUES (?, ?, ?, ?, ?, ?)',
        )->execute([$supplierId, $invoiceId, $actorId, $recipient, (int) ($recipient === null), $message]);
    }

    private function respond(int $supplierId, int $invoiceId, int $actorId, bool $writesInvoices, int $id, string $action, ?string $message): void
    {
        $pdo = $this->db->pdo();
        $lookup = $pdo->prepare(
            'SELECT asked_by, assigned_to, target_accounting, answered_at, resolved_at FROM purchase_approval_discussions
              WHERE supplier_id = ? AND purchase_invoice_id = ? AND id = ? FOR UPDATE',
        );
        $lookup->execute([$supplierId, $invoiceId, $id]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (!$writesInvoices && $actorId !== (int) $row['assigned_to'] && $actorId !== (int) $row['asked_by'])) {
            throw self::notFound();
        }
        if ($row['resolved_at'] !== null || ($action === 'answer' && $row['answered_at'] !== null)) {
            throw new PurchaseApprovalException('discussion_changed', 'Interní dotaz byl mezitím vyřízen.', 409);
        }
        if ($action === 'answer') {
            $ownsAnswer = (int) $row['assigned_to'] === $actorId;
            $teamAnswer = (bool) $row['target_accounting'] && $writesInvoices && (int) $row['asked_by'] !== $actorId;
            if (!$ownsAnswer && !$teamAnswer) {
                throw self::notFound();
            }
            $pdo->prepare('UPDATE purchase_approval_discussions SET answer = ?, answered_by = ?, answered_at = NOW()
                WHERE supplier_id = ? AND purchase_invoice_id = ? AND id = ?')->execute([$message, $actorId, $supplierId, $invoiceId, $id]);
        } else {
            if (!$writesInvoices && (int) $row['asked_by'] !== $actorId) throw self::notFound();
            $pdo->prepare('UPDATE purchase_approval_discussions SET resolved_by = ?, resolved_at = NOW()
                WHERE supplier_id = ? AND purchase_invoice_id = ? AND id = ?')->execute([$actorId, $supplierId, $invoiceId, $id]);
        }
    }

    private function assignees(int $supplierId, int $invoiceId): array
    {
        $rows = $this->approvals->pendingForInvoice($supplierId, $invoiceId);
        $ids = [];
        foreach ($rows as $row) {
            if (PurchaseApprovalWorkflow::actorWithinDelegation($row)) $ids[] = (int) $row['approver_user_id'];
        }
        return $this->settings->approvers($supplierId, array_unique($ids));
    }

    private function requireEnabled(int $supplierId): void
    {
        if (!$this->settings->options($supplierId)['managed']) throw self::notFound();
    }

    private static function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new PurchaseApprovalException('validation_failed', 'Neplatné ID interního dotazu nebo adresáta.', 422);
        return $id;
    }

    private static function message(mixed $value): string
    {
        $text = is_string($value) ? trim($value) : '';
        if ($text === '' || mb_strlen($text) > 2000) {
            throw new PurchaseApprovalException('validation_failed', 'Zpráva musí mít 1 až 2000 znaků.', 422);
        }
        return $text;
    }

    private static function notFound(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('not_found', 'Interní dotaz není dostupný.', 404);
    }
}
