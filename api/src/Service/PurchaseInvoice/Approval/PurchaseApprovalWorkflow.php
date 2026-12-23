<?php

declare(strict_types=1);

namespace MyInvoice\Service\PurchaseInvoice\Approval;

use DateTimeImmutable;
use MyInvoice\Repository\PurchaseApprovalWorkflowRepository;
use MyInvoice\Repository\PurchaseInvoiceApprovalRepository;
use MyInvoice\Service\Procurement\ProcurementMatching;

/**
 * Volající drží zámek řádku faktury a vlastní transakci. Oznámení obsahují
 * nově vytvořené tokeny jen v paměti a odesílají se až po commitu.
 */
final class PurchaseApprovalWorkflow
{
    public function __construct(
        private readonly PurchaseApprovalWorkflowRepository $workflows,
        private readonly PurchaseInvoiceApprovalRepository $approvals,
        private readonly PurchaseApprovalWorkflowPlanner $planner,
        private readonly ProcurementMatching $procurement,
    ) {}

    public function hasRun(int $supplierId, int $invoiceId): bool
    {
        return $this->workflows->latest($supplierId, $invoiceId) !== null;
    }

    public function overview(int $supplierId, int $invoiceId, ?int $actorId = null): ?array
    {
        $runs = $this->workflows->history($supplierId, $invoiceId);
        if (!empty($runs) && $runs[0]['status'] !== 'cancelled') $actorId = $runs[0]['requested_by'] ?? $actorId;
        $latest = $runs[0] ?? null;
        $allowShort = $latest === null || $latest['status'] === 'cancelled' || isset($latest['procurement_match']);
        $preview = $this->plan($supplierId, $invoiceId, $actorId, $allowShort);
        if ($latest !== null && $latest['status'] !== 'cancelled' && isset($latest['procurement_match'], $preview['procurement_match'])
            && ($latest['procurement_match']['fingerprint'] !== $preview['procurement_match']['fingerprint']
                || $latest['document_fingerprint'] !== $preview['fingerprint'])) {
            $preview = $this->planner->plan($supplierId, $invoiceId, $actorId);
        }
        return $preview === null && $runs === [] ? null : ['preview' => $preview, 'runs' => $runs];
    }

    public static function assignmentIsCurrent(array $participants, int $userId): bool
    {
        $today = date('Y-m-d');
        foreach ($participants as $actor) {
            if ($actor['user_id'] === $userId && self::participantIsCurrent($actor, $today)) return true;
        }
        return false;
    }

    public static function actorWithinDelegation(array $approvalRow): bool
    {
        if ($approvalRow['workflow_group_id'] === null) return true;
        $participants = json_decode((string) $approvalRow['workflow_participants'], true);
        return is_array($participants) && self::assignmentIsCurrent($participants, (int) $approvalRow['approver_user_id']);
    }

    public function evaluateLocked(int $supplierId, int $invoiceId, ?int $actorUserId, bool $restart = false): ?array
    {
        $run = $this->workflows->latest($supplierId, $invoiceId, true);
        if ($run === null || $run['status'] === 'cancelled') {
            $plan = $this->plan($supplierId, $invoiceId, $actorUserId, true, true);
            return $plan === null ? null : $this->start($supplierId, $invoiceId, $actorUserId, $plan, $run, []);
        }

        $facts = $this->facts($supplierId, $invoiceId);
        $sameDocument = $this->sameDocument($supplierId, $invoiceId, $run, $facts);
        if ($sameDocument && $run['status'] === 'pending') {
            $issues = $this->checkActiveStage($supplierId, $run['id']);
            if ($issues !== []) {
                if (!$restart) return self::result('blocked', [], $issues);
                $run['status'] = 'blocked';
                $run['issues'] = $issues;
            }
        }
        if ($sameDocument && (!$restart || !in_array($run['status'], ['returned', 'rejected', 'blocked'], true))) {
            return match ($run['status']) {
                'approved' => self::result('clear'),
                'blocked' => self::result('blocked', [], $run['issues']),
                default => self::result('pending'),
            };
        }

        return $this->replan($supplierId, $invoiceId, $actorUserId, $run, $facts);
    }

    public function refreshAfterEditLocked(int $supplierId, int $invoiceId, ?int $actorUserId): ?array
    {
        $run = $this->workflows->latest($supplierId, $invoiceId, true);
        if ($run === null || !in_array($run['status'], ['pending', 'approved', 'blocked'], true)) return null;

        $facts = $this->facts($supplierId, $invoiceId);
        return $this->sameDocument($supplierId, $invoiceId, $run, $facts)
            ? null
            : $this->replan($supplierId, $invoiceId, $actorUserId, $run, $facts);
    }

    public function decideLocked(
        int $supplierId,
        int $invoiceId,
        int $approvalId,
        string $decision,
        ?string $comment,
        string $via,
        ?int $actorUserId,
        ?string $expectedTokenHash = null,
    ): array {
        $row = $this->approvals->lockDecisionRow($supplierId, $approvalId);
        if ($row === null || (int) $row['purchase_invoice_id'] !== $invoiceId || $row['workflow_group_id'] === null) {
            throw self::notFound();
        }
        $approverId = (int) $row['approver_user_id'];
        if ($via === 'email') {
            if ($expectedTokenHash === null || $row['token_hash'] === null || !hash_equals($row['token_hash'], $expectedTokenHash)) {
                throw self::notFound();
            }
            if ($row['token_expires_at'] === null || (new DateTimeImmutable($row['token_expires_at'])) < new DateTimeImmutable()) {
                throw new PurchaseApprovalException('token_expired', 'Platnost odkazu vypršela.', 410);
            }
        } elseif ($actorUserId !== $approverId) {
            throw self::notFound();
        }
        if ($row['status'] !== 'pending') throw self::alreadyDecided();
        if (!$this->planner->canApprove($supplierId, $approverId)) throw self::notFound();

        $run = $this->workflows->latest($supplierId, $invoiceId, true);
        if ($run === null || $run['status'] !== 'pending') throw self::alreadyDecided();
        $appOnly = isset($run['procurement_match']);
        if ($appOnly && $via !== 'app') throw self::notFound();
        $runId = $run['id'];
        $group = $this->activeGroup($supplierId, $runId, (int) $row['workflow_group_id']);
        if (!self::assignmentIsCurrent($group['participants'], $approverId)) throw self::notFound();
        $facts = $this->facts($supplierId, $invoiceId);
        if (!$this->sameDocument($supplierId, $invoiceId, $run, $facts)) {
            $updated = $this->replan($supplierId, $invoiceId, $actorUserId ?? $run['requested_by'], $run, $facts);
            return self::result('changed', $updated['notifications'], $updated['issues']);
        }

        $status = match ($decision) {
            'approve' => 'approved',
            'reject' => 'rejected',
            'return' => 'returned',
            default => throw new PurchaseApprovalException('invalid_decision', 'Neplatné rozhodnutí schvalovatele.'),
        };
        if (!$this->approvals->decideIfPending($supplierId, $approvalId, $status, $via, $comment, $expectedTokenHash)) {
            throw self::alreadyDecided();
        }

        $group['decisions'][] = [
            'user_id' => $approverId, 'status' => $status, 'via' => $via, 'comment' => $comment,
            'decided_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
        $this->workflows->saveGroupDecisions($supplierId, $runId, $group['id'], $group['decisions']);

        if ($status !== 'approved') {
            $this->workflows->finishGroup($supplierId, $runId, $group['id'], $status);
            $this->workflows->cancelOutstanding($supplierId, $runId);
            $this->workflows->setRunStatus($supplierId, $runId, $status);
            $this->approvals->setInvoiceStatus($supplierId, $invoiceId, 'rejected');
            return self::result($status);
        }

        if ($group['mode'] === 'all' && count($group['decisions']) < count($group['participants'])) {
            return self::result('pending');
        }
        $this->workflows->finishGroup($supplierId, $runId, $group['id'], 'approved');
        if ($group['mode'] === 'any') {
            $this->workflows->cancelOtherGroupApprovals($supplierId, $group['id']);
        }

        $updated = $this->advance($supplierId, $invoiceId, $runId, $run['round'], $run['requested_by'], $appOnly);
        return self::result($updated['state'] === 'clear' ? 'approved' : 'pending', $updated['notifications'], $updated['issues'])
            + ['accountant_review' => $run['accountant_review']];
    }

    public function cancelLocked(int $supplierId, int $invoiceId, ?int $actorUserId = null, bool $includeDecided = true): int
    {
        $run = $this->workflows->latest($supplierId, $invoiceId, true);
        if ($run === null || $run['status'] === 'cancelled'
            || (!$includeDecided && !in_array($run['status'], ['pending', 'blocked'], true))) {
            return 0;
        }

        $count = $this->workflows->cancelOutstanding($supplierId, $run['id']);
        $this->workflows->setRunStatus($supplierId, $run['id'], 'cancelled');
        if ($this->approvals->lockInvoice($supplierId, $invoiceId) === 'draft') {
            $this->approvals->setInvoiceStatus($supplierId, $invoiceId, 'none');
        }
        return max(1, $count);
    }

    private function replan(int $supplierId, int $invoiceId, ?int $actorUserId, array $run, array $facts): array
    {
        $actorUserId = $run['requested_by'] ?? $actorUserId;
        $plan = $this->planner->plan($supplierId, $invoiceId, $actorUserId) ?? [
            'revision' => $run['revision'], 'fingerprint' => $facts['fingerprint'], 'groups' => [],
            'errors' => [['key' => 'document', 'code' => 'workflow_no_matching_rule']],
        ];
        $short = isset($run['procurement_match']);
        $priorGroups = $short ? [] : $this->workflows->groups($supplierId, $run['id']);
        $this->workflows->cancelOutstanding($supplierId, $run['id']);
        if (in_array($run['status'], ['pending', 'approved'], true)) {
            $this->workflows->setRunStatus($supplierId, $run['id'], 'superseded',
                $short ? [['key' => 'document', 'code' => 'procurement_confirmation_changed']] : null);
        }
        return $this->start($supplierId, $invoiceId, $actorUserId, $plan, $run, $priorGroups);
    }

    private function plan(int $supplierId, int $invoiceId, ?int $actorUserId, bool $allowShort, bool $lock = false): ?array
    {
        $full = $this->planner->plan($supplierId, $invoiceId, $actorUserId);
        if (!$allowShort || empty($full['managed'])) return $full;
        $short = $this->procurement->shortPlan($supplierId, $invoiceId, $lock, $full['submitted_by']);
        if ($short === null || $short['groups'] === []) return $full;
        return [
            'groups' => $short['groups'], 'errors' => [], 'matches' => [], 'fallback_used' => false,
            'procurement_match' => ['fingerprint' => $short['fingerprint'], 'evidence' => $short['evidence']],
        ] + $full;
    }

    private function sameDocument(int $supplierId, int $invoiceId, array $run, array $facts): bool
    {
        if (!hash_equals($run['document_fingerprint'], $facts['fingerprint'])) return false;
        if (!isset($run['procurement_match'])) return true;
        $short = $this->procurement->shortPlan($supplierId, $invoiceId, true, $run['requested_by']);
        return $short !== null && hash_equals($run['procurement_match']['fingerprint'], $short['fingerprint']);
    }

    private function start(
        int $supplierId,
        int $invoiceId,
        ?int $actorUserId,
        array $plan,
        ?array $previous,
        array $priorGroups,
    ): array {
        $round = max($previous['round'] ?? 0, $this->approvals->maxRound($supplierId, $invoiceId)) + 1;
        $issues = $plan['errors'];
        if ($issues === [] && $plan['groups'] === []) {
            $issues = [['key' => 'document', 'code' => 'workflow_no_matching_rule']];
        }
        $runId = $this->workflows->create(
            $supplierId, $invoiceId, $round, $plan['revision'], $plan['fingerprint'],
            $issues === [] ? 'pending' : 'blocked', $issues, $actorUserId,
            !empty($plan['managed']) && !empty($plan['accountant_review']),
            !empty($plan['managed']) && !empty($plan['hold_payment']),
            $plan['procurement_match'] ?? null,
        );
        $this->workflows->createGroups($supplierId, $runId, self::prepareGroups($plan['groups'], $priorGroups));
        if ($issues !== []) {
            $this->approvals->setInvoiceStatus($supplierId, $invoiceId, 'pending');
            return self::result('blocked', [], $issues);
        }
        return $this->advance($supplierId, $invoiceId, $runId, $round, $actorUserId, isset($plan['procurement_match']));
    }

    /** @param list<array<string,mixed>> $groups @param list<array<string,mixed>> $previous */
    public static function prepareGroups(array $groups, array $previous): array
    {
        usort($groups, static fn (array $a, array $b): int => [$a['stage'], $a['key']] <=> [$b['stage'], $b['key']]);
        $priorByKey = [];
        foreach ($previous as $group) {
            if (in_array($group['status'], ['approved', 'active', 'cancelled'], true)) {
                $priorByKey[$group['key']] = $group;
            }
        }
        $prepared = [];
        foreach ($groups as $group) {
            $dependencies = [];
            foreach ($prepared as $prior) {
                if ($prior['stage'] < $group['stage']
                    && ($group['dimension_value_id'] === null || $prior['dimension_value_id'] === $group['dimension_value_id'])) {
                    $dependencies[$prior['key']] = $prior['fingerprint'];
                }
            }
            $participants = [];
            foreach ($group['participants'] as $participant) {
                $principals = $participant['principal_user_ids'];
                sort($principals, SORT_NUMERIC);
                $participants[$participant['user_id']] = $principals;
            }
            ksort($participants, SORT_NUMERIC);
            $material = [$group['fingerprint'], $group['rule_id'], $group['mode'], $participants, $dependencies];
            if (isset($group['rule_fingerprint'])) $material[] = $group['rule_fingerprint'];
            $group['fingerprint'] = hash('sha256', json_encode($material, JSON_THROW_ON_ERROR));

            $old = $priorByKey[$group['key']] ?? null;
            $reused = $old !== null && hash_equals($old['fingerprint'], $group['fingerprint']);
            $group['decisions'] = $reused ? $old['decisions'] : [];
            $approved = $reused && $old['status'] === 'approved';
            $group['status'] = $approved ? 'approved' : 'queued';
            $group['reused_from_group_id'] = $approved || $group['decisions'] !== [] ? $old['id'] : null;
            $prepared[] = $group;
        }
        return $prepared;
    }

    private function advance(int $supplierId, int $invoiceId, int $runId, int $round, ?int $requesterId, bool $appOnly): array
    {
        $remaining = array_values(array_filter(
            $this->workflows->groups($supplierId, $runId),
            static fn (array $group): bool => in_array($group['status'], ['queued', 'active'], true),
        ));
        if ($remaining === []) {
            $this->workflows->setRunStatus($supplierId, $runId, 'approved');
            $this->approvals->setInvoiceStatus($supplierId, $invoiceId, 'approved');
            return self::result('clear');
        }
        $this->approvals->setInvoiceStatus($supplierId, $invoiceId, 'pending');
        $stage = $remaining[0]['stage'];
        $groups = array_filter($remaining, static fn (array $group): bool => $group['stage'] === $stage);
        if (in_array('active', array_column($groups, 'status'), true)) return self::result('pending');

        $userIds = [];
        foreach ($groups as $group) {
            array_push($userIds, ...array_column($group['participants'], 'user_id'));
        }
        $eligible = array_fill_keys($this->planner->eligibleApproverIds($supplierId, array_values(array_unique($userIds))), true);
        $today = date('Y-m-d');
        $tasks = [];
        $issues = [];
        foreach ($groups as $group) {
            $voted = array_fill_keys(array_column($group['decisions'], 'user_id'), true);
            $actors = array_filter(
                $group['participants'],
                static fn (array $actor): bool => isset($eligible[$actor['user_id']]) && !isset($voted[$actor['user_id']])
                    && self::participantIsCurrent($actor, $today),
            );
            if ($actors === [] || ($group['mode'] === 'all' && count($actors) + count($voted) < count($group['participants']))) {
                $issues[] = ['key' => $group['key'], 'code' => 'workflow_approver_unavailable'];
                continue;
            }
            foreach ($actors as $actor) {
                [$token, $hash, $expires] = $appOnly ? [null, null, null] : PurchaseInvoiceApprovalService::newToken();
                $tasks[] = [
                    'group_id' => $group['id'], 'dimension_value_id' => $group['dimension_value_id'],
                    'user_id' => $actor['user_id'], 'amount_czk' => $group['amount_czk'],
                    'token' => $token, 'hash' => $hash, 'expires' => $expires,
                ];
            }
        }
        if ($issues !== []) {
            $this->workflows->setRunStatus($supplierId, $runId, 'blocked', $issues);
            return self::result('blocked', [], $issues);
        }
        $this->workflows->activateGroups($supplierId, $runId, array_column($groups, 'id'));
        return self::result('pending', $this->approvals->createWorkflowApprovals($supplierId, $invoiceId, $round, $requesterId, $tasks));
    }

    private function checkActiveStage(int $supplierId, int $runId): array
    {
        $groups = $this->workflows->groups($supplierId, $runId);
        $pending = $this->workflows->pendingTaskActors($supplierId, $runId);
        $userIds = array_values(array_unique(array_merge([], ...array_values($pending))));
        $eligible = array_fill_keys($this->planner->eligibleApproverIds($supplierId, $userIds), true);
        $today = date('Y-m-d');
        $issues = [];
        foreach ($groups as $group) {
            if ($group['status'] !== 'active') continue;
            $issued = array_fill_keys($pending[$group['id']] ?? [], true);
            $remaining = count(array_filter(
                $group['participants'],
                static fn (array $actor): bool => isset($issued[$actor['user_id']], $eligible[$actor['user_id']])
                    && self::participantIsCurrent($actor, $today),
            ));
            if ($remaining === 0 || ($group['mode'] === 'all' && $remaining + count($group['decisions']) < count($group['participants']))) {
                $issues[] = ['key' => $group['key'], 'code' => 'workflow_approver_unavailable'];
            }
        }
        if ($issues !== []) {
            $this->workflows->cancelOutstanding($supplierId, $runId);
            $this->workflows->setRunStatus($supplierId, $runId, 'blocked', $issues);
        }
        return $issues;
    }

    private static function participantIsCurrent(array $actor, string $today): bool
    {
        $until = $actor['valid_until'] ?? null;
        return $until === null || $until >= $today;
    }

    private function activeGroup(int $supplierId, int $runId, int $groupId): array
    {
        foreach ($this->workflows->groups($supplierId, $runId) as $group) {
            if ($group['id'] === $groupId && $group['status'] === 'active') return $group;
        }
        throw self::alreadyDecided();
    }

    private function facts(int $supplierId, int $invoiceId): array
    {
        return $this->planner->snapshotFacts($supplierId, $invoiceId)
            ?? throw new PurchaseApprovalException('not_found', 'Přijatá faktura nenalezena.', 404);
    }

    private static function notFound(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('not_found', 'Schválení nenalezeno.', 404);
    }

    private static function alreadyDecided(): PurchaseApprovalException
    {
        return new PurchaseApprovalException('approval_already_decided', 'O tomto schválení už bylo rozhodnuto.', 409);
    }

    /** @param list<array{id:int,token:string}> $notifications */
    private static function result(string $state, array $notifications = [], array $issues = []): array
    {
        return ['state' => $state, 'notifications' => $notifications, 'issues' => $issues];
    }
}
