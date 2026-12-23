<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Integration\WebhookEvents;
use MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard;
use PDO;

final class PurchaseApprovalWorkflowRepository
{
    public function __construct(private readonly Connection $db) {}

    public function latest(int $supplierId, int $invoiceId, bool $lock = false): ?array
    {
        $stmt = $this->query(
            'SELECT * FROM purchase_approval_workflow_runs WHERE supplier_id = ? AND purchase_invoice_id = ?
              ORDER BY round DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$supplierId, $invoiceId],
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $this->hydrateRun($row);
    }

    /** @return list<array<string,mixed>> */
    public function history(int $supplierId, int $invoiceId): array
    {
        $runs = $this->query(
            'SELECT * FROM purchase_approval_workflow_runs WHERE supplier_id = ? AND purchase_invoice_id = ? ORDER BY round DESC',
            [$supplierId, $invoiceId],
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($runs === []) return [];

        $groups = $this->query(
            'SELECT g.* FROM purchase_approval_workflow_runs r
              JOIN purchase_approval_workflow_groups g ON g.supplier_id = r.supplier_id AND g.workflow_run_id = r.id
              WHERE r.supplier_id = ? AND r.purchase_invoice_id = ? ORDER BY g.stage, g.id',
            [$supplierId, $invoiceId],
        );
        $groupsByRun = [];
        foreach ($groups as $group) {
            $groupsByRun[(int) $group['workflow_run_id']][] = $this->hydrateGroup($group);
        }
        return array_map(fn (array $run): array => $this->hydrateRun($run) + [
            'groups' => $groupsByRun[(int) $run['id']] ?? [],
        ], $runs);
    }

    public function create(
        int $supplierId,
        int $invoiceId,
        int $round,
        int $revision,
        string $fingerprint,
        string $status,
        array $issues,
        ?int $requesterId,
        bool $accountantReview = false,
        bool $holdPayment = false,
        ?array $procurementMatch = null,
    ): int {
        $this->query(
            'INSERT INTO purchase_approval_workflow_runs
                (supplier_id, purchase_invoice_id, round, settings_revision, document_fingerprint, status, issues, requested_by, accountant_review, hold_payment, procurement_match, finished_at)
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = \'pending\', NULL, NOW()))',
            [$supplierId, $invoiceId, $round, $revision, $fingerprint, $status, json_encode($issues, JSON_THROW_ON_ERROR), $requesterId,
                (int) $accountantReview, (int) $holdPayment,
                $procurementMatch === null ? null : json_encode($procurementMatch, JSON_THROW_ON_ERROR), $status],
        );
        $id = (int) $this->db->pdo()->lastInsertId();
        $this->notifyChange($supplierId, $invoiceId, $id, $status);
        return $id;
    }

    /** @param list<array<string,mixed>> $groups */
    public function createGroups(int $supplierId, int $runId, array $groups): void
    {
        if ($groups === []) return;
        $values = implode(', ', array_fill(0, count($groups), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'));
        $parameters = [];
        foreach ($groups as $group) {
            array_push(
                $parameters, $supplierId, $runId, $group['key'], $group['stage'], $group['name'], $group['mode'],
                $group['dimension_value_id'], $group['amount_czk'], $group['fingerprint'],
                json_encode($group['participants'], JSON_THROW_ON_ERROR), json_encode($group['decisions'], JSON_THROW_ON_ERROR),
                $group['rule_id'], $group['rule_name'], $group['status'], $group['reused_from_group_id'],
            );
        }
        $this->query(
            'INSERT INTO purchase_approval_workflow_groups
                (supplier_id, workflow_run_id, group_key, stage, name, quorum_mode, dimension_value_id, amount_czk,
                 fingerprint, participants, decisions, rule_id, rule_name, status, reused_from_group_id)
              VALUES ' . $values,
            $parameters,
        );
    }

    /** @return list<array<string,mixed>> */
    public function groups(int $supplierId, int $runId): array
    {
        $rows = $this->query(
            'SELECT * FROM purchase_approval_workflow_groups WHERE supplier_id = ? AND workflow_run_id = ?
              ORDER BY stage, id FOR UPDATE',
            [$supplierId, $runId],
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map($this->hydrateGroup(...), $rows);
    }

    public function setRunStatus(int $supplierId, int $runId, string $status, ?array $issues = null): void
    {
        $setIssues = $issues === null ? '' : ', issues = ?';
        $parameters = [$status];
        if ($issues !== null) {
            $parameters[] = json_encode($issues, JSON_THROW_ON_ERROR);
        }
        $this->query(
            "UPDATE purchase_approval_workflow_runs SET status = ?, finished_at = COALESCE(finished_at, NOW()){$setIssues}
              WHERE supplier_id = ? AND id = ?",
            [...$parameters, $supplierId, $runId],
        );
        if (in_array($status, ['returned', 'rejected', 'blocked', 'cancelled', 'approved'], true)) {
            $invoice = $this->query('SELECT purchase_invoice_id FROM purchase_approval_workflow_runs WHERE supplier_id = ? AND id = ?',
                [$supplierId, $runId])->fetchColumn();
            if ($invoice) $this->notifyChange($supplierId, (int) $invoice, $runId, $status);
        }
    }

    private function notifyChange(int $supplierId, int $invoiceId, int $runId, string $status): void
    {
        if (!FlowPaymentGuard::managed($this->db, $supplierId)) return;
        WebhookEvents::enqueue($this->db->pdo(), $supplierId, WebhookEvents::PURCHASE_FLOW,
            ['purchase_invoice_id' => $invoiceId, 'run_id' => $runId, 'status' => $status]);
    }

    /** @param list<int> $groupIds */
    public function activateGroups(int $supplierId, int $runId, array $groupIds): void
    {
        if ($groupIds === []) return;
        $ids = implode(', ', array_fill(0, count($groupIds), '?'));
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET status = 'active'
              WHERE supplier_id = ? AND workflow_run_id = ? AND status = 'queued' AND id IN ({$ids})",
            [$supplierId, $runId, ...$groupIds],
        );
    }

    public function finishGroup(int $supplierId, int $runId, int $groupId, string $status): void
    {
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET status = ?
              WHERE supplier_id = ? AND workflow_run_id = ? AND id = ? AND status = 'active'",
            [$status, $supplierId, $runId, $groupId],
        );
    }

    public function cancelOutstanding(int $supplierId, int $runId): int
    {
        $cancelled = $this->query(
            "UPDATE purchase_approval_workflow_groups g
              JOIN purchase_invoice_approvals a ON a.supplier_id = g.supplier_id AND a.workflow_group_id = g.id
               SET a.status = 'cancelled', a.token_hash = NULL, a.token_expires_at = NULL
             WHERE g.supplier_id = ? AND g.workflow_run_id = ? AND a.status = 'pending'",
            [$supplierId, $runId],
        )->rowCount();
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET status = 'cancelled'
              WHERE supplier_id = ? AND workflow_run_id = ? AND status IN ('queued','active')",
            [$supplierId, $runId],
        );
        return $cancelled;
    }

    public function cancelOtherGroupApprovals(int $supplierId, int $groupId): void
    {
        $this->query(
            "UPDATE purchase_invoice_approvals SET status = 'cancelled', token_hash = NULL, token_expires_at = NULL
              WHERE supplier_id = ? AND workflow_group_id = ? AND status = 'pending'",
            [$supplierId, $groupId],
        );
    }

    /** @return array<int,list<int>> */
    public function pendingTaskActors(int $supplierId, int $runId): array
    {
        $rows = $this->query(
            "SELECT g.id, a.approver_user_id FROM purchase_approval_workflow_groups g
              JOIN purchase_invoice_approvals a ON a.supplier_id = g.supplier_id AND a.workflow_group_id = g.id
              WHERE g.supplier_id = ? AND g.workflow_run_id = ? AND g.status = 'active' AND a.status = 'pending'",
            [$supplierId, $runId],
        );
        $actors = [];
        foreach ($rows as $row) {
            $actors[(int) $row['id']][] = (int) $row['approver_user_id'];
        }
        return $actors;
    }

    /** @param list<array<string,mixed>> $decisions */
    public function saveGroupDecisions(int $supplierId, int $runId, int $groupId, array $decisions): void
    {
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET decisions = ?
              WHERE supplier_id = ? AND workflow_run_id = ? AND id = ? AND status = 'active'",
            [json_encode($decisions, JSON_THROW_ON_ERROR), $supplierId, $runId, $groupId],
        );
    }

    /** @param list<array<string,mixed>> $participants */
    public function replaceParticipants(int $supplierId, int $runId, int $groupId, int $stage, array $participants, int $approvalId): void
    {
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET participants = ?,
                    fingerprint = SHA2(CONCAT(fingerprint, ':', ?), 256)
              WHERE supplier_id = ? AND workflow_run_id = ? AND id = ? AND status = 'active'",
            [json_encode($participants, JSON_THROW_ON_ERROR), $approvalId, $supplierId, $runId, $groupId],
        );
        $this->query(
            "UPDATE purchase_approval_workflow_groups SET fingerprint = SHA2(CONCAT(fingerprint, ':', ?), 256)
              WHERE supplier_id = ? AND workflow_run_id = ? AND stage > ? AND status = 'queued'",
            [$approvalId, $supplierId, $runId, $stage],
        );
    }

    private function query(string $sql, array $parameters): \PDOStatement
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($parameters);
        return $stmt;
    }

    private function hydrateRun(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'round' => (int) $row['round'],
            'revision' => (int) $row['settings_revision'],
            'accountant_review' => (bool) $row['accountant_review'],
            'hold_payment' => (bool) $row['hold_payment'],
            'document_fingerprint' => $row['document_fingerprint'],
            'status' => $row['status'],
            'issues' => json_decode($row['issues'], true, flags: JSON_THROW_ON_ERROR),
            'requested_by' => $row['requested_by'] === null ? null : (int) $row['requested_by'],
            'started_at' => $row['started_at'],
            'finished_at' => $row['finished_at'],
        ] + ($row['procurement_match'] === null ? [] : [
            'procurement_match' => json_decode($row['procurement_match'], true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    private function hydrateGroup(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'key' => $row['group_key'],
            'stage' => (int) $row['stage'],
            'name' => $row['name'],
            'mode' => $row['quorum_mode'],
            'dimension_value_id' => $row['dimension_value_id'] === null ? null : (int) $row['dimension_value_id'],
            'amount_czk' => $row['amount_czk'] === null ? null : (float) $row['amount_czk'],
            'fingerprint' => $row['fingerprint'],
            'participants' => json_decode($row['participants'], true, flags: JSON_THROW_ON_ERROR),
            'decisions' => json_decode($row['decisions'], true, flags: JSON_THROW_ON_ERROR),
            'rule_id' => $row['rule_id'] === null ? null : (int) $row['rule_id'],
            'rule_name' => $row['rule_name'],
            'status' => $row['status'],
            'reused_from_group_id' => $row['reused_from_group_id'] === null ? null : (int) $row['reused_from_group_id'],
        ];
    }
}
