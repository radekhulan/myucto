<?php

declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalRequirements;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflow;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalWorkflowPlanner;
use MyInvoice\Service\PurchaseInvoice\Approval\PurchaseInvoiceApprovalService;

final class ProcurementApproval
{
    public function __construct(
        private readonly Connection $db,
        private readonly ProcurementSettings $settings,
        private readonly ProcurementApprovalStore $store,
        private readonly PurchaseApprovalWorkflowPlanner $planner,
        private readonly PurchaseApprovalRequirements $requirements,
    ) {}

    public function preview(int $supplierId, int $documentId, int $actorId): array
    {
        $document = $this->document($supplierId, $documentId, $this->settings->get($supplierId));
        $previous = $this->store->latest($supplierId, $documentId, false);
        if ($previous !== null && $previous['revision'] === (int) $document['revision']
            && in_array($previous['status'], ['pending', 'approved'], true)) {
            return $previous['plan'];
        }
        return $this->plan($supplierId, $document, $this->store->lines($supplierId, $documentId), $actorId, $previous, false);
    }

    public function submit(int $supplierId, int $documentId, int $actorId): array
    {
        return $this->withDocument($supplierId, $documentId, function (array $document) use ($supplierId, $documentId, $actorId): array {
            $revision = (int) $document['revision'];
            $previous = $this->store->latest($supplierId, $documentId);
            if ($document['status'] === 'approved' && $previous !== null && $previous['revision'] === $revision
                && $previous['status'] === 'approved') {
                return $this->run($supplierId, $documentId);
            }
            if (!in_array($document['status'], ['draft', 'pending', 'rejected'], true)) {
                throw new ProcurementException('invalid_state', 'Doklad v tomto stavu nelze předložit ke schválení.', 409);
            }
            $priorGroups = $previous === null ? [] : $this->store->groups($supplierId, $previous['id']);
            if ($previous !== null && $previous['revision'] === $revision && $previous['status'] === 'pending'
                && $document['status'] === 'pending' && $this->hasActiveStage($supplierId, $previous['id'], $priorGroups)) {
                return $previous + ['groups' => $priorGroups];
            }

            $lines = $this->store->lines($supplierId, $documentId);
            $plan = $this->plan($supplierId, $document, $lines, $actorId, $previous, true);
            if ($previous !== null && in_array($previous['status'], ['pending', 'blocked'], true)) {
                $this->store->cancelOutstanding($supplierId, $previous['id']);
                $this->store->setRunStatus($supplierId, $previous['id'], 'superseded', $previous['issues']);
            }
            $runId = $this->store->createRun(
                $supplierId, $documentId, $revision, ($previous['round'] ?? 0) + 1, $actorId,
                $plan['errors'] === [] ? 'pending' : 'blocked',
                ['document' => $document, 'lines' => $lines], $plan,
            );
            $approvedGroups = array_filter($priorGroups, static fn (array $group): bool => $group['status'] === 'approved');
            $this->store->createGroups($supplierId, $runId, PurchaseApprovalWorkflow::prepareGroups($plan['groups'], $approvedGroups));
            $this->store->setDocumentStatus($supplierId, $documentId, $revision, 'pending');
            if ($plan['errors'] === []) $this->advance($supplierId, $documentId, $revision, $runId);
            return $this->run($supplierId, $documentId);
        });
    }

    public function decide(
        int $supplierId, int $documentId, int $taskId, int $actorId, string $decision, ?string $comment = null,
    ): array {
        $status = match ($decision) {
            'approve' => 'approved',
            'reject' => 'rejected',
            'return' => 'returned',
            default => throw new ProcurementException('invalid_decision', 'Zvolte schválení, zamítnutí nebo vrácení k doplnění.'),
        };
        $comment = trim($comment ?? '');
        if ($status !== 'approved' && $comment === '') {
            throw new ProcurementException('reason_required', 'Zadejte důvod zamítnutí nebo vrácení.');
        }
        if (!mb_check_encoding($comment, 'UTF-8') || mb_strlen($comment) > PurchaseInvoiceApprovalService::COMMENT_MAX) {
            throw new ProcurementException('invalid_comment', 'Komentář může mít nejvýše 500 znaků.');
        }

        return $this->withDocument($supplierId, $documentId, function (array $document) use (
            $supplierId, $documentId, $taskId, $actorId, $status, $comment,
        ): array {
            $task = $this->store->task($supplierId, $documentId, $taskId, $actorId);
            if ($task === null || !$this->planner->canApprove($supplierId, $actorId)) throw self::notFound();

            $revision = (int) $document['revision'];
            $run = $this->store->latest($supplierId, $documentId);
            if ((int) $task['revision'] !== $revision || (int) $task['run_id'] !== ($run['id'] ?? null)) {
                throw new ProcurementException('approval_document_changed', 'Verze nákupního dokladu se mezitím změnila.', 409);
            }
            if ($task['status'] !== 'pending' || $run['status'] !== 'pending' || $document['status'] !== 'pending') {
                throw self::alreadyDecided();
            }
            $groups = array_column($this->store->groups($supplierId, $run['id']), null, 'id');
            $group = $groups[(int) $task['group_id']] ?? null;
            if ($group === null || $group['status'] !== 'active') throw self::alreadyDecided();
            if (!PurchaseApprovalWorkflow::assignmentIsCurrent($group['participants'], $actorId)) throw self::notFound();

            $group['decisions'][] = [
                'task_id' => $taskId, 'user_id' => $actorId, 'status' => $status,
                'comment' => $comment === '' ? null : $comment, 'decided_at' => date('Y-m-d H:i:s'),
            ];
            if ($status !== 'approved' || $group['mode'] === 'any' || count($group['decisions']) === count($group['participants'])) {
                $group['status'] = $status;
            }
            $this->store->recordDecision($supplierId, $run['id'], $group, $taskId, $status, $comment === '' ? null : $comment);
            if ($status !== 'approved') {
                $this->store->cancelOutstanding($supplierId, $run['id']);
                $this->store->setRunStatus($supplierId, $run['id'], $status);
                $this->store->setDocumentStatus($supplierId, $documentId, $revision, 'rejected');
            } elseif ($group['status'] === 'approved') {
                $this->advance($supplierId, $documentId, $revision, $run['id']);
            }
            return $this->run($supplierId, $documentId);
        });
    }

    public function tasks(int $supplierId, int $actorId, int $limit = 50, int $offset = 0): array
    {
        $settings = $this->settings->get($supplierId);
        if (!$settings['enabled'] || !$this->planner->canApprove($supplierId, $actorId)) return ['data'=>[], 'total'=>0];
        return [
            'data' => $this->store->tasks($supplierId, $actorId, $settings['contracts_enabled'], $limit, $offset),
            'total' => $this->store->taskCount($supplierId, $actorId, $settings['contracts_enabled']),
        ];
    }

    public function hasTask(int $supplierId, int $documentId, int $actorId): bool
    {
        $settings = $this->settings->get($supplierId);
        return $settings['enabled'] && $this->planner->canApprove($supplierId, $actorId)
            && $this->store->hasTask($supplierId, $documentId, $actorId, $settings['contracts_enabled']);
    }

    public function history(int $supplierId, int $documentId, int $limit = 25, int $offset = 0): array
    {
        return ['data' => $this->store->history($supplierId, $documentId, $limit, $offset)];
    }

    private function plan(
        int $supplierId, array $document, array $lines, int $actorId, ?array $previous, bool $lock,
    ): array {
        $usedDimensions = array_merge([], ...array_column($lines, 'dimension_ids'));
        $values = $this->requirements->dimensionFacts($supplierId, $usedDimensions);
        $documentFacts = array_diff_key($document, array_flip(['revision', 'status', 'approved_at', 'created_at', 'updated_at', 'supplier_id']));
        $documentFacts['document_kind'] = $document['kind'];
        $documentFacts['total_without_vat'] = $document['total_net'];
        $documentFacts['total_with_vat'] = $document['total_gross'];
        unset($documentFacts['total_net'], $documentFacts['total_gross']);
        $items = $scopes = $amounts = $invalidDimensions = [];
        $requesters = [0 => [(int) $document['requester_id']]];
        foreach ($lines as $line) {
            $item = array_diff_key($line, array_flip(['id', 'document_id', 'supplier_id', 'line_no']));
            $items[] = $item;
            $requester = (int) $line['requester_id'];
            $requesters[0][] = $requester;
            foreach ($line['dimension_ids'] as $valueId) {
                $dimension = $values[$valueId] ?? null;
                if ($dimension === null || !$dimension['active']) $invalidDimensions[$valueId] = $valueId;
                if ($dimension === null) continue;

                $typeId = $dimension['type_id'];
                $amounts[$typeId][$valueId] = ($amounts[$typeId][$valueId] ?? 0.0) + (float) $line['net_amount'];
                $scopes[$valueId][] = $item;
                $requesters[$valueId][] = $requester;
            }
        }
        foreach ($scopes as &$scope) {
            $scope = array_map(PurchaseApprovalRequirements::fingerprint(...), $scope);
            sort($scope, SORT_STRING);
        }
        unset($scope);
        $rate = $document['currency'] === 'CZK' ? 1.0 : (float) $document['exchange_rate'];
        $facts = [
            'invoice' => $documentFacts, 'items' => $items, 'scopes' => $scopes,
            'amounts' => $amounts, 'values' => $values, 'rate' => $rate, 'rate_known' => $rate > 0.0,
        ];
        $excludedUsers = [$actorId, (int) $document['created_by']];
        if (!empty($document['buyer_id'])) $excludedUsers[] = (int) $document['buyer_id'];
        if ($previous !== null && $previous['revision'] === (int) $document['revision']) {
            $excludedUsers = [...$excludedUsers, ...($previous['plan']['excluded_user_ids'] ?? [$previous['requested_by']])];
        }
        $excludedUsers = array_values(array_unique($excludedUsers));
        $plan = $this->planner->planProcurement($supplierId, $facts, $actorId, $excludedUsers, $requesters, $lock) ?? [
            'revision' => 0, 'amount_czk' => null, 'groups' => [], 'matches' => [], 'fallback_used' => false, 'errors' => [],
        ];
        foreach ($invalidDimensions as $id) $plan['errors'][] = ['key' => 'dimension:' . $id, 'code' => 'inactive_dimension'];
        if ($rate <= 0.0) $plan['errors'][] = ['key' => 'document', 'code' => 'missing_exchange_rate'];
        if ($lines === []) $plan['errors'][] = ['key' => 'document', 'code' => 'workflow_no_items'];
        if ($plan['groups'] === [] && $plan['errors'] === []) {
            $plan['errors'][] = ['key' => 'document', 'code' => 'workflow_no_matching_rule'];
        }
        $plan['settings_revision'] = $plan['revision'];
        $plan['revision'] = (int) $document['revision'];
        $plan['excluded_user_ids'] = $excludedUsers;
        return $plan;
    }

    private function advance(int $supplierId, int $documentId, int $revision, int $runId): void
    {
        $remaining = array_filter(
            $this->store->groups($supplierId, $runId),
            static fn (array $group): bool => in_array($group['status'], ['queued', 'active'], true),
        );
        if ($remaining === []) {
            $this->store->setRunStatus($supplierId, $runId, 'approved');
            $this->store->setDocumentStatus($supplierId, $documentId, $revision, 'approved');
            return;
        }
        $stage = $remaining[array_key_first($remaining)]['stage'];
        $groups = array_filter($remaining, static fn (array $group): bool => $group['stage'] === $stage);
        if (in_array('active', array_column($groups, 'status'), true)) return;

        $userIds = array_merge([], ...array_map(static fn (array $group): array => array_column($group['participants'], 'user_id'), $groups));
        $eligible = array_fill_keys($this->planner->eligibleApproverIds($supplierId, $userIds), true);
        $tasks = $issues = [];
        $today = date('Y-m-d');
        foreach ($groups as $group) {
            $actors = array_filter($group['participants'], static fn (array $actor): bool =>
                isset($eligible[$actor['user_id']]) && ($actor['valid_until'] === null || $actor['valid_until'] >= $today));
            if ($actors === [] || ($group['mode'] === 'all' && count($actors) < count($group['participants']))) {
                $issues[] = ['key' => $group['key'], 'code' => 'workflow_approver_unavailable'];
                continue;
            }
            foreach ($actors as $actor) $tasks[] = ['group_id' => $group['id']] + $actor;
        }
        if ($issues !== []) {
            $this->store->cancelOutstanding($supplierId, $runId);
            $this->store->setRunStatus($supplierId, $runId, 'blocked', $issues);
            return;
        }
        $this->store->activate($supplierId, $runId, $groups, $tasks);
    }

    private function hasActiveStage(int $supplierId, int $runId, array $groups): bool
    {
        $pending = $this->store->pendingTasks($supplierId, $runId);
        $eligible = array_fill_keys($this->planner->eligibleApproverIds($supplierId, array_map('intval', array_column($pending, 'approver_id'))), true);
        $counts = [];
        foreach ($pending as $task) {
            if (!isset($eligible[(int) $task['approver_id']])) continue;
            $groupId = (int) $task['group_id'];
            $counts[$groupId] = ($counts[$groupId] ?? 0) + 1;
        }
        $active = array_filter($groups, static fn (array $group): bool => $group['status'] === 'active');
        foreach ($active as $group) {
            $remaining = $counts[$group['id']] ?? 0;
            if ($remaining === 0 || ($group['mode'] === 'all' && $remaining + count($group['decisions']) < count($group['participants']))) {
                return false;
            }
        }
        return $active !== [];
    }

    private function withDocument(int $supplierId, int $documentId, callable $work): array
    {
        $pdo = $this->db->pdo();
        return TransactionFailure::retrying($pdo, function () use ($pdo, $supplierId, $documentId, $work): array {
            $own = !$pdo->inTransaction();
            if ($own) $pdo->beginTransaction();
            try {
                $result = $work($this->document($supplierId, $documentId, $this->settings->get($supplierId, true), true));
                if ($own) $pdo->commit();
                return $result;
            } finally {
                if ($own && $pdo->inTransaction()) $pdo->rollBack();
            }
        });
    }

    private function document(int $supplierId, int $documentId, array $settings, bool $lock = false): array
    {
        if (!$settings['enabled']) {
            throw new ProcurementException('procurement_disabled', 'Schvalování nákupních dokladů je vypnuté.', 403);
        }
        $document = $this->store->document($supplierId, $documentId, $lock);
        if ($document === null || ($document['kind'] === 'contract' && !$settings['contracts_enabled'])) throw self::notFound();
        return $document;
    }

    private function run(int $supplierId, int $documentId): array
    {
        $run = $this->store->latest($supplierId, $documentId);
        return $run + ['groups' => $this->store->groups($supplierId, $run['id'])];
    }

    private static function notFound(): ProcurementException
    {
        return new ProcurementException('procurement_not_found', 'Nákupní doklad nebo schvalovací úkol nebyl nalezen.', 404);
    }

    private static function alreadyDecided(): ProcurementException
    {
        return new ProcurementException('approval_already_decided', 'Úkol už nečeká na rozhodnutí.', 409);
    }
}
