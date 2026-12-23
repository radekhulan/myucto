<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use MyInvoice\Infrastructure\Database\AfterCommit;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\PurchaseApprovalWorkflowRepository;
use MyInvoice\Repository\PurchaseApprovalWorkflowSettingsRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Service\ActivityLogger;

final class PurchaseApprovalHandoff
{
    public function __construct(
        private readonly Connection $db,
        private readonly PurchaseInvoiceApprovalRepository $approvals,
        private readonly PurchaseApprovalWorkflowRepository $workflows,
        private readonly PurchaseApprovalWorkflowSettingsRepository $settings,
        private readonly PurchaseApprovalWorkflowPlanner $planner,
        private readonly PurchaseApprovalNotifier $notifier,
        private readonly ActivityLogger $logger,
    ) {}

    /** @return array{id:int,previous_user_id:int,user_id:int} */
    public function transfer(int $supplierId, int $taskId, int $actorId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > PurchaseInvoiceApprovalService::COMMENT_MAX) {
            throw new PurchaseApprovalException('validation_failed', 'Uveďte důvod předání v rozsahu 1 až 500 znaků.', 422);
        }
        if (!$this->settings->options($supplierId)['managed']) throw self::notFound();
        $row = $this->approvals->find($supplierId, $taskId);
        if ($row === null || $row['workflow_group_id'] === null) throw self::notFound();

        $invoiceId = (int) $row['purchase_invoice_id'];
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $taskId, $actorId, $reason, $invoiceId): array {
            $owns = !$pdo->inTransaction();
            if ($owns) $pdo->beginTransaction();
            try {
                if ($this->approvals->lockInvoice($supplierId, $invoiceId) !== 'draft') throw self::changed();
                $task = $this->approvals->lockDecisionRow($supplierId, $taskId);
                $run = $this->workflows->latest($supplierId, $invoiceId, true);
                $facts = $this->planner->snapshotFacts($supplierId, $invoiceId);
                if ($task === null || $task['status'] !== 'pending' || $run === null || $run['status'] !== 'pending'
                    || $facts === null || !hash_equals($run['document_fingerprint'], $facts['fingerprint'])) {
                    throw self::changed();
                }
                if (isset($run['procurement_match'])) {
                    throw new PurchaseApprovalException('workflow_app_only', 'Převzetí ze schváleného nákupu potvrzuje přiřazený žadatel.', 409);
                }
                $groups = $this->workflows->groups($supplierId, $run['id']);
                $groupId = (int) $task['workflow_group_id'];
                $active = array_column($groups, null, 'id')[$groupId] ?? null;
                if ($active === null || $active['status'] !== 'active') throw self::changed();

                $previous = (int) $task['approver_user_id'];
                $settings = $this->settings->get($supplierId);
                if (!$settings['managed']) throw self::notFound();
                $submitter = $run['requested_by'] ?? (int) ($facts['invoice']['created_by'] ?? 0);
                $participant = $this->replacement($supplierId, $previous, $actorId, $submitter, $settings, $active, $groups);
                $replacementId = $participant['user_id'];

                $cancel = $pdo->prepare(
                    "UPDATE purchase_invoice_approvals SET status = 'cancelled', decided_at = NOW(),
                        token_hash = NULL, token_expires_at = NULL
                      WHERE supplier_id = ? AND purchase_invoice_id = ? AND id = ? AND status = 'pending'",
                );
                $cancel->execute([$supplierId, $invoiceId, $taskId]);
                if ($cancel->rowCount() !== 1) throw self::changed();
                [$token, $hash, $expires] = PurchaseInvoiceApprovalService::newToken();
                $newId = $this->approvals->create(
                    $supplierId, $invoiceId, $active['dimension_value_id'], $replacementId, $run['round'],
                    $active['amount_czk'] ?? 0.0, $hash, $expires, $run['requested_by'], $groupId,
                );
                $participants = array_map(
                    static fn (array $candidate): array => $candidate['user_id'] === $previous ? $participant : $candidate,
                    $active['participants'],
                );
                $this->workflows->replaceParticipants($supplierId, $run['id'], $groupId, $active['stage'], $participants, $newId);
                $this->logger->log('purchase_invoice.approval_handoff', $actorId, 'purchase_invoice', $invoiceId, [
                    'previous_approval_id' => $taskId, 'approval_id' => $newId, 'previous_user_id' => $previous,
                    'approver_user_id' => $replacementId, 'reason' => $reason, 'valid_until' => $participant['valid_until'],
                ], supplierId: $supplierId);
                $this->notify($supplierId, $invoiceId, $newId, $token, $hash, $actorId);
                if ($owns) $pdo->commit();
                return ['id' => $newId, 'previous_user_id' => $previous, 'user_id' => $replacementId];
            } finally {
                if ($owns && $pdo->inTransaction()) $pdo->rollBack();
            }
        });
    }

    private function replacement(int $supplierId, int $previous, int $actor, int $submitter, array $settings, array $active, array $groups): array
    {
        $participants = array_column($active['participants'], null, 'user_id');
        $principals = $participants[$previous]['principal_user_ids'] ?? [];
        if (count($principals) !== 1) throw self::unavailable();
        [$principal] = $principals;
        $today = date('Y-m-d');
        $matches = array_values(array_filter($settings['delegations'], static fn (array $delegation): bool =>
            (int) $delegation['user_id'] === $principal && $delegation['from'] <= $today && $delegation['to'] >= $today));
        if (count($matches) !== 1) throw self::unavailable();
        $delegate = (int) $matches[0]['delegate_user_id'];
        if ($delegate === $previous || $delegate === $actor || $delegate === $submitter || $delegate === $principal) {
            throw self::unavailable();
        }
        foreach ($groups as $group) {
            if (in_array($delegate, array_column($group['participants'], 'user_id'), true)
                || in_array($delegate, array_column($group['decisions'], 'user_id'), true)) throw self::unavailable();
        }
        $people = $this->settings->approvers($supplierId, [$delegate]);
        if (!isset($people[$delegate])) throw self::unavailable();
        return [
            'user_id' => $delegate, 'principal_user_ids' => [$principal], 'name' => $people[$delegate]['name'],
            'valid_until' => $matches[0]['to'],
        ];
    }

    private function notify(int $supplierId, int $invoiceId, int $id, string $token, string $hash, int $actorId): void
    {
        AfterCommit::run($this->db->pdo(), 'purchase_approval.handoff.' . $id, function () use (
            $supplierId, $invoiceId, $id, $token, $hash, $actorId,
        ): void {
            $row = $this->approvals->pendingWorkflowRows($supplierId, [$id])[0] ?? null;
            if ($row === null || !hash_equals((string) $row['token_hash'], $hash)
                || !PurchaseApprovalWorkflow::actorWithinDelegation($row)
                || !$this->planner->canApprove($supplierId, (int) $row['approver_user_id'])) return;
            $facts = $this->planner->snapshotFacts($supplierId, $invoiceId);
            if ($facts === null || !hash_equals((string) $row['workflow_fingerprint'], $facts['fingerprint'])) return;
            try {
                $this->notifier->send($row, $token, false);
            } catch (\Throwable $e) {
                $this->logger->log('purchase_invoice.approval_mail_failed', $actorId, 'purchase_invoice', $invoiceId, [
                    'approval_id' => $id, 'error' => mb_substr($e->getMessage(), 0, 500),
                ], supplierId: $supplierId);
            }
        });
    }

    private static function notFound(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('not_found', 'Žádost o schválení nebyla nalezena.', 404);
    }

    private static function changed(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('approval_document_changed', 'Schvalovací úkol nebo doklad se mezitím změnil.', 409);
    }

    private static function unavailable(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('approval_delegate_unavailable', 'Pro tuto žádost není k dispozici nezávislý a oprávněný zástup.', 409);
    }
}
