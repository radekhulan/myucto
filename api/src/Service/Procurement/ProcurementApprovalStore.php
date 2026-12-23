<?php

declare(strict_types=1);

namespace MyInvoice\Service\Procurement;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;
use PDOStatement;

final class ProcurementApprovalStore
{
    private const LIVE_TASKS = " FROM procurement_approval_tasks t
         JOIN procurement_approval_groups g ON g.supplier_id = t.supplier_id AND g.id = t.group_id AND g.run_id = t.run_id
         JOIN procurement_approval_runs r ON r.supplier_id = t.supplier_id AND r.id = t.run_id
         JOIN procurement_documents d ON d.supplier_id = t.supplier_id AND d.id = r.document_id AND d.revision = r.revision
        WHERE t.supplier_id = ? AND t.approver_id = ? AND t.status = 'pending'
          AND g.status = 'active' AND r.status = 'pending' AND d.status = 'pending'
          AND (t.valid_until IS NULL OR t.valid_until >= CURRENT_DATE)";

    public function __construct(private readonly Connection $db) {}

    public function document(int $supplierId, int $documentId, bool $lock = false): ?array
    {
        return $this->query(
            'SELECT d.*, (SELECT c.code FROM currencies c WHERE c.supplier_id = d.supplier_id AND c.id = d.currency_id) AS currency
               FROM procurement_documents d
              WHERE d.supplier_id = ? AND d.id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$supplierId, $documentId],
        )->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function lines(int $supplierId, int $documentId): array
    {
        $rows = $this->query(
            'SELECT * FROM procurement_lines WHERE supplier_id = ? AND document_id = ? ORDER BY line_no, id',
            [$supplierId, $documentId],
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['dimension_ids'] = self::decode($row['dimension_ids']);
            sort($row['dimension_ids'], SORT_NUMERIC);
        }
        return $rows;
    }

    public function latest(int $supplierId, int $documentId, bool $lock = true): ?array
    {
        $row = $this->query(
            'SELECT * FROM procurement_approval_runs WHERE supplier_id = ? AND document_id = ?
              ORDER BY round DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$supplierId, $documentId],
        )->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : self::hydrateRun($row);
    }

    public function history(int $supplierId, int $documentId, int $limit, int $offset): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $runs = $this->query(
            "SELECT * FROM procurement_approval_runs WHERE supplier_id = ? AND document_id = ?
              ORDER BY round DESC LIMIT {$limit} OFFSET {$offset}",
            [$supplierId, $documentId],
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($runs === []) return [];
        $marks = self::placeholders(count($runs));
        $groups = $this->query(
            "SELECT * FROM procurement_approval_groups WHERE supplier_id = ? AND run_id IN ({$marks}) ORDER BY stage, id",
            [$supplierId, ...array_column($runs, 'id')],
        );
        $byRun = [];
        foreach ($groups as $group) {
            $byRun[(int) $group['run_id']][] = self::hydrateGroup($group);
        }
        return array_map(static fn (array $run): array => self::hydrateRun($run) + [
            'groups' => $byRun[(int) $run['id']] ?? [],
        ], $runs);
    }

    public function createRun(
        int $supplierId,
        int $documentId,
        int $revision,
        int $round,
        int $actorId,
        string $status,
        array $snapshot,
        array $plan,
    ): int {
        $this->query(
            'INSERT INTO procurement_approval_runs
                (supplier_id, document_id, revision, round, requested_by, status, snapshot, plan, issues, finished_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = \'pending\', NULL, NOW()))',
            [$supplierId, $documentId, $revision, $round, $actorId, $status, self::encode($snapshot),
                self::encode($plan), self::encode($plan['errors']), $status],
        );
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function createGroups(int $supplierId, int $runId, array $groups): void
    {
        foreach (array_chunk($groups, 100) as $batch) {
            $values = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?)'));
            $parameters = [];
            $keys = array_flip(['key', 'stage', 'status', 'fingerprint', 'reused_from_group_id', 'decisions']);
            foreach ($batch as $group) {
                array_push(
                    $parameters, $supplierId, $runId, $group['key'], $group['stage'], $group['status'], $group['fingerprint'],
                    $group['reused_from_group_id'], self::encode(array_diff_key($group, $keys)), self::encode($group['decisions']),
                );
            }
            $this->query(
                'INSERT INTO procurement_approval_groups
                    (supplier_id, run_id, group_key, stage, status, fingerprint, reused_from_group_id, details, decisions)
                 VALUES ' . $values,
                $parameters,
            );
        }
    }

    public function groups(int $supplierId, int $runId): array
    {
        $rows = $this->query(
            'SELECT * FROM procurement_approval_groups WHERE supplier_id = ? AND run_id = ? ORDER BY stage, id FOR UPDATE',
            [$supplierId, $runId],
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(self::hydrateGroup(...), $rows);
    }

    public function activate(int $supplierId, int $runId, array $groups, array $tasks): void
    {
        $marks = self::placeholders(count($groups));
        $this->query(
            "UPDATE procurement_approval_groups SET status = 'active' WHERE supplier_id = ? AND run_id = ?
                AND status = 'queued' AND id IN ({$marks})",
            [$supplierId, $runId, ...array_column($groups, 'id')],
        );
        foreach (array_chunk($tasks, 100) as $batch) {
            $parameters = [];
            $values = implode(', ', array_fill(0, count($batch), '(?, ?, ?, ?, ?)'));
            foreach ($batch as $task) {
                array_push($parameters, $supplierId, $runId, $task['group_id'], $task['user_id'], $task['valid_until']);
            }
            $this->query(
                'INSERT INTO procurement_approval_tasks (supplier_id, run_id, group_id, approver_id, valid_until) VALUES ' . $values,
                $parameters,
            );
        }
    }

    public function task(int $supplierId, int $documentId, int $taskId, int $actorId): ?array
    {
        return $this->query(
            'SELECT t.*, r.revision FROM procurement_approval_tasks t
              JOIN procurement_approval_runs r ON r.supplier_id = t.supplier_id AND r.id = t.run_id
             WHERE t.supplier_id = ? AND t.id = ? AND t.approver_id = ? AND r.document_id = ? FOR UPDATE',
            [$supplierId, $taskId, $actorId, $documentId],
        )->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function hasTask(int $supplierId, int $documentId, int $actorId, bool $contracts): bool
    {
        return (bool) $this->query(
            'SELECT 1' . self::LIVE_TASKS . ' AND d.id = ?' . ($contracts ? '' : " AND d.kind = 'order'") . ' LIMIT 1',
            [$supplierId, $actorId, $documentId],
        )->fetchColumn();
    }

    public function taskCount(int $supplierId, int $actorId, bool $contracts): int
    {
        return (int)$this->query('SELECT COUNT(*)' . self::LIVE_TASKS . ($contracts ? '' : " AND d.kind = 'order'"),
            [$supplierId, $actorId])->fetchColumn();
    }

    public function tasks(int $supplierId, int $actorId, bool $contracts, int $limit, int $offset): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $rows = $this->query(
            'SELECT t.id, t.requested_at, d.id AS document_id, d.revision, d.kind AS document_kind, d.number, d.title,
                    g.stage, g.details' . self::LIVE_TASKS . ($contracts ? '' : " AND d.kind = 'order'")
                . " ORDER BY t.id LIMIT {$limit} OFFSET {$offset}",
            [$supplierId, $actorId],
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $details = self::decode($row['details']);
            unset($row['details']);
            return $row + array_intersect_key($details, array_flip(['name', 'mode', 'amount_czk', 'dimension_value_id']));
        }, $rows);
    }

    public function pendingTasks(int $supplierId, int $runId): array
    {
        return $this->query(
            "SELECT group_id, approver_id FROM procurement_approval_tasks
              WHERE supplier_id = ? AND run_id = ? AND status = 'pending'
                AND (valid_until IS NULL OR valid_until >= CURRENT_DATE) FOR UPDATE",
            [$supplierId, $runId],
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordDecision(int $supplierId, int $runId, array $group, int $taskId, string $decision, ?string $comment): void
    {
        $this->query(
            'UPDATE procurement_approval_tasks SET status = ?, comment = ?, decided_at = NOW()
              WHERE supplier_id = ? AND run_id = ? AND id = ?',
            [$decision, $comment, $supplierId, $runId, $taskId],
        );
        $this->query(
            'UPDATE procurement_approval_groups SET status = ?, decisions = ?
              WHERE supplier_id = ? AND run_id = ? AND id = ?',
            [$group['status'], self::encode($group['decisions']), $supplierId, $runId, $group['id']],
        );
        if ($group['status'] === 'approved' && $group['mode'] === 'any') {
            $this->query(
                "UPDATE procurement_approval_tasks SET status = 'cancelled', decided_at = NOW()
                  WHERE supplier_id = ? AND group_id = ? AND status = 'pending'",
                [$supplierId, $group['id']],
            );
        }
    }

    public function cancelOutstanding(int $supplierId, int $runId): void
    {
        $this->query(
            "UPDATE procurement_approval_tasks SET status = 'cancelled', decided_at = NOW()
              WHERE supplier_id = ? AND run_id = ? AND status = 'pending'",
            [$supplierId, $runId],
        );
        $this->query(
            "UPDATE procurement_approval_groups SET status = 'cancelled'
              WHERE supplier_id = ? AND run_id = ? AND status IN ('queued', 'active')",
            [$supplierId, $runId],
        );
    }

    public function setRunStatus(int $supplierId, int $runId, string $status, array $issues = []): void
    {
        $this->query(
            'UPDATE procurement_approval_runs SET status = ?, issues = ?, finished_at = COALESCE(finished_at, NOW())
              WHERE supplier_id = ? AND id = ?',
            [$status, self::encode($issues), $supplierId, $runId],
        );
    }

    public function setDocumentStatus(int $supplierId, int $documentId, int $revision, string $status): void
    {
        $this->query(
            'UPDATE procurement_documents SET status = ?, approved_at = IF(? = \'approved\', NOW(), NULL)
              WHERE supplier_id = ? AND id = ? AND revision = ?',
            [$status, $status, $supplierId, $documentId, $revision],
        );
    }

    private static function hydrateRun(array $row): array
    {
        foreach (['id', 'document_id', 'round', 'revision', 'requested_by'] as $key) $row[$key] = (int) $row[$key];
        foreach (['snapshot', 'plan', 'issues'] as $key) $row[$key] = self::decode($row[$key]);
        $row['errors'] = $row['issues'];
        unset($row['supplier_id']);
        return $row;
    }

    private static function hydrateGroup(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'key' => $row['group_key'], 'stage' => (int) $row['stage'],
            'status' => $row['status'], 'fingerprint' => $row['fingerprint'], 'decisions' => self::decode($row['decisions']),
            'reused_from_group_id' => $row['reused_from_group_id'] === null ? null : (int) $row['reused_from_group_id'],
        ] + self::decode($row['details']);
    }

    private function query(string $sql, array $parameters): PDOStatement
    {
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($parameters);
        return $stmt;
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function decode(string $data): array
    {
        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
