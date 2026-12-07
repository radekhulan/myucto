<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Mail\CompanyMessageEmailNotifications;
use PDO;

final class CompanyMessageRepository
{
    public const PAGE_SIZE = 50;
    public const STATES = ['open', 'waiting_accountant', 'waiting_client', 'resolved'];
    public const FILTERS = [...self::STATES, 'mine', 'unassigned', 'overdue', 'action_required'];

    public function __construct(
        private readonly Connection $db,
        private readonly ActivityLogger $logger,
        private readonly CompanyMessageEmailNotifications $emailNotifications,
    ) {}

    /** @param list<int> $supplierIds @return array<int, int> */
    public function unreadCounts(array $supplierIds, int $userId, bool $isClient): array
    {
        if ($supplierIds === []) return [];

        $placeholders = implode(', ', array_fill(0, count($supplierIds), '?'));
        $unread = $this->unreadExpression($isClient);
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.supplier_id, COUNT(*) AS unread_count
             FROM company_message_topics t
             LEFT JOIN company_message_reads r ON r.supplier_id = t.supplier_id AND r.topic_id = t.id AND r.user_id = ?
             WHERE t.supplier_id IN ($placeholders) AND t.is_archived = 0 AND $unread
             GROUP BY t.supplier_id"
        );
        $stmt->execute([$userId, ...$supplierIds]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    public function deadlineCalendar(int $supplierId, bool $isClient, ?string $month): array
    {
        $today = new DateTimeImmutable('today');
        if ($month === null) {
            $currentMonthStart = $today->format('Y-m-01');
            $month = $this->nearestDeadlineMonth($supplierId, $isClient, $currentMonthStart, true)
                ?? $this->nearestDeadlineMonth($supplierId, $isClient, $currentMonthStart, false);
        }
        if ($month === null) {
            return ['month' => null, 'today' => $today->format('Y-m-d'), 'previous_month' => null, 'next_month' => null, 'items' => []];
        }

        $firstDate = new DateTimeImmutable($month . '-01');
        $first = $firstDate->format('Y-m-d');
        $last = $firstDate->format('Y-m-t');
        $state = $this->activeDeadlineState($isClient);
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id, t.title, t.due_on FROM company_message_topics t
             WHERE t.supplier_id = ? AND t.is_archived = 0 AND t.due_on BETWEEN ? AND ? AND $state
             ORDER BY t.due_on, t.id",
        );
        $stmt->execute([$supplierId, $first, $last]);

        return [
            'month' => $month,
            'today' => $today->format('Y-m-d'),
            'previous_month' => $this->nearestDeadlineMonth($supplierId, $isClient, $first, false),
            'next_month' => $this->nearestDeadlineMonth($supplierId, $isClient, $firstDate->modify('+1 month')->format('Y-m-d'), true),
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function latestOpenTopic(int $supplierId): ?int
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM company_message_topics
             WHERE supplier_id = ? AND is_archived = 0 AND workflow_status <> 'resolved' AND last_message_id > 0
             ORDER BY last_message_id DESC LIMIT 1",
        );
        $stmt->execute([$supplierId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function nearestDeadlineMonth(int $supplierId, bool $isClient, string $boundary, bool $forward): ?string
    {
        if (strlen($boundary) !== 10) return null;
        [$comparison, $order] = $forward ? ['>=', 'ASC'] : ['<', 'DESC'];
        $state = $this->activeDeadlineState($isClient);
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.due_on FROM company_message_topics t
             WHERE t.supplier_id = ? AND t.is_archived = 0 AND t.due_on $comparison ? AND $state
             ORDER BY t.due_on $order LIMIT 1",
        );
        $stmt->execute([$supplierId, $boundary]);
        $date = $stmt->fetchColumn();
        return is_string($date) ? substr($date, 0, 7) : null;
    }

    public function topics(
        int $supplierId,
        int $userId,
        bool $isClient,
        bool $unreadOnly,
        bool $archived,
        int $before,
        string $workflow = '',
        string $search = '',
    ): array {
        $unread = $this->unreadExpression($isClient);
        $filter = $unreadOnly && !$archived ? " AND $unread" : '';
        $params = [$userId, $supplierId, (int) $archived];
        if ($before > 0) {
            $filter .= ' AND t.last_message_id < ?';
            $params[] = $before;
        }
        [$workflowFilter, $workflowArgs] = $this->workflowFilter($workflow, $userId, $isClient);
        $filter .= $workflowFilter;
        array_push($params, ...$workflowArgs);
        if ($search !== '') {
            $filter .= " AND t.title LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }

        [$workflowColumns, $assigneeJoin] = $this->workflowProjection($isClient);
        $limit = self::PAGE_SIZE + 1;
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id, t.title, t.last_message_id, t.last_activity_at, (t.is_archived = 0 AND $unread) AS unread,
                    $workflowColumns
             FROM company_message_topics t
             $assigneeJoin
             LEFT JOIN company_message_reads r ON r.supplier_id = t.supplier_id AND r.topic_id = t.id AND r.user_id = ?
             WHERE t.supplier_id = ? AND t.is_archived = ?$filter
             ORDER BY t.last_message_id DESC LIMIT $limit"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            $row['unread'] = (bool) $row['unread'];
            $row['last_activity_at'] = $this->isoTime($row['last_activity_at']);
            $row['is_overdue'] = (bool) $row['is_overdue'];
            if (!$isClient) $row['notify_by_email'] = (bool) $row['notify_by_email'];
        }
        unset($row);
        return ['items' => $rows, 'next_before' => $more ? (int) end($rows)['last_message_id'] : null];
    }

    public function conversation(int $supplierId, int $topicId, int $before, bool $isClient = false): ?array
    {
        $pdo = $this->db->pdo();
        [$workflowColumns, $assigneeJoin] = $this->workflowProjection($isClient);
        $topic = $pdo->prepare(
            "SELECT t.id, t.title, t.is_archived, $workflowColumns
             FROM company_message_topics t $assigneeJoin WHERE t.supplier_id = ? AND t.id = ?"
        );
        $topic->execute([$supplierId, $topicId]);
        $result = $topic->fetch();
        if ($result === false) return null;
        $result['is_archived'] = (bool) $result['is_archived'];
        $result['is_overdue'] = (bool) $result['is_overdue'];
        if (!$isClient) $result['notify_by_email'] = (bool) $result['notify_by_email'];

        $cursor = $before > 0 ? ' AND m.id < ?' : '';
        $visibility = $isClient ? ' AND m.is_internal = 0' : '';
        $limit = self::PAGE_SIZE + 1;
        $messages = $pdo->prepare(
            "SELECT m.id, m.author_id, u.name AS author_name, m.author_type, m.body, m.attachment_name, m.created_at,
                    m.is_internal
             FROM company_messages m LEFT JOIN users u ON u.id = m.author_id
             WHERE m.supplier_id = ? AND m.topic_id = ?$visibility$cursor ORDER BY m.id DESC LIMIT $limit"
        );
        $messages->execute($before > 0 ? [$supplierId, $topicId, $before] : [$supplierId, $topicId]);
        $rows = $messages->fetchAll();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            $row['created_at'] = $this->isoTime($row['created_at']);
            $row['is_internal'] = (bool) $row['is_internal'];
        }
        unset($row);
        return $result + ['messages' => array_reverse($rows), 'next_before' => $more ? (int) end($rows)['id'] : null];
    }

    /**
     * @param ?array{name:string, content:string} $attachment
     * @param ?array{kind:string,target_id:int} $context
     */
    public function send(
        int $supplierId,
        int $userId,
        bool $isClient,
        ?int $topicId,
        string $title,
        string $body,
        ?array $attachment,
        bool $expectsReply = false,
        bool $isInternal = false,
        ?array $context = null,
        bool $notifyByEmail = true,
        ?string $dueOn = null,
    ): ?array {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $previousState = 'open';
            if ($topicId === null) {
                $stmt = $pdo->prepare('INSERT INTO company_message_topics (supplier_id, title, notify_by_email, due_on, last_activity_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())');
                $stmt->execute([$supplierId, $title, (int) $notifyByEmail, $dueOn]);
                $topicId = (int) $pdo->lastInsertId();
                if ($context !== null) {
                    CompanyMessageContextRepository::link($pdo, $supplierId, $topicId, $context['kind'], $context['target_id']);
                }
            } else {
                $topic = $this->lockTopic($pdo, $supplierId, $topicId);
                if ($topic === null || $topic['is_archived']) {
                    $pdo->rollBack();
                    return $topic === null ? null : ['archived' => true];
                }
                $previousState = $topic['workflow_status'];
                $notifyByEmail = (bool) $topic['notify_by_email'];
            }

            $stmt = $pdo->prepare(
                'INSERT INTO company_messages (supplier_id, topic_id, author_id, author_type, body, attachment_name, attachment_content, is_internal, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $stmt->execute([
                $supplierId, $topicId, $userId, $isClient ? 'client' : 'staff', $body, $attachment['name'] ?? null,
                $attachment['content'] ?? null, (int) $isInternal,
            ]);
            $messageId = (int) $pdo->lastInsertId();
            if (!$isInternal) {
                $authorColumn = $isClient ? 'last_client_message_id' : 'last_staff_message_id';
                $state = $isClient ? 'waiting_accountant' : ($expectsReply ? 'waiting_client' : $previousState);
                $stmt = $pdo->prepare(
                    "UPDATE company_message_topics SET last_message_id = ?, $authorColumn = ?, last_activity_at = UTC_TIMESTAMP(),
                         workflow_status = ?, workflow_version = workflow_version + 1
                     WHERE supplier_id = ? AND id = ?"
                );
                $stmt->execute([$messageId, $messageId, $state, $supplierId, $topicId]);
                if ($state !== $previousState) {
                    $this->logWorkflow($supplierId, $topicId, $userId, ['workflow_status' => $previousState], ['workflow_status' => $state]);
                }
                if (!$isClient && $notifyByEmail) {
                    $this->emailNotifications->enqueue($supplierId, $topicId, $messageId, $userId, $expectsReply);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['topic_id' => $topicId, 'message_id' => $messageId];
    }

    /** @param array{workflow_status?:string,assignee_user_id?:?int,due_on?:?string,notify_by_email?:bool} $patch */
    public function updateWorkflow(int $supplierId, int $topicId, int $userId, int $version, array $patch): string
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $topic = $this->lockTopic($pdo, $supplierId, $topicId);
            $failure = match (true) {
                $topic === null => 'not_found',
                (bool) $topic['is_archived'] => 'archived',
                (int) $topic['workflow_version'] !== $version => 'stale',
                isset($patch['assignee_user_id']) && $this->assignees($supplierId, $patch['assignee_user_id']) === [] => 'invalid_assignee',
                default => null,
            };
            if ($failure !== null) {
                $pdo->rollBack();
                return $failure;
            }

            $before = [
                'workflow_status' => $topic['workflow_status'],
                'assignee_user_id' => $topic['assignee_user_id'] === null ? null : (int) $topic['assignee_user_id'],
                'due_on' => $topic['due_on'],
                'notify_by_email' => (bool) $topic['notify_by_email'],
            ];
            $after = array_replace($before, $patch);
            if ($before !== $after) {
                $stmt = $pdo->prepare(
                    'UPDATE company_message_topics SET workflow_status = ?, assignee_user_id = ?, due_on = ?, notify_by_email = ?,
                         workflow_version = workflow_version + 1
                     WHERE supplier_id = ? AND id = ?'
                );
                $stmt->execute([$after['workflow_status'], $after['assignee_user_id'], $after['due_on'], (int) $after['notify_by_email'], $supplierId, $topicId]);
                $this->logWorkflow($supplierId, $topicId, $userId, $before, $after);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return 'ok';
    }

    /** @return list<array{id:int,name:string}> */
    public function assignees(int $supplierId, ?int $userId = null): array
    {
        $memberFilter = $userId === null ? '' : ' AND u.id = ?';
        $stmt = $this->db->pdo()->prepare(
            "SELECT u.id, u.name
             FROM user_suppliers us
             JOIN users u ON u.id = us.user_id AND u.is_active = 1
             JOIN roles base ON base.id = u.role_id AND base.role_type = 'staff' AND base.is_active = 1
             JOIN roles effective ON effective.id = COALESCE(us.role_id, u.role_id)
                AND effective.role_type = 'staff' AND effective.is_active = 1
                AND NOT (effective.system_key <=> 'instance_admin')
             JOIN role_permissions p ON p.role_id = effective.id
                AND p.permission_key = 'documents.messages' AND p.access_level = 2
             WHERE us.supplier_id = ?$memberFilter
             UNION ALL
             SELECT u.id, u.name
             FROM roles r JOIN users u ON u.role_id = r.id AND u.is_active = 1
             WHERE r.system_key = 'superadmin' AND r.role_type = 'superadmin' AND r.is_active = 1$memberFilter
             ORDER BY name, id"
        );
        $stmt->execute($userId === null ? [$supplierId] : [$supplierId, $userId, $userId]);
        return $stmt->fetchAll();
    }

    public function setArchived(int $supplierId, int $topicId, bool $archived): bool
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('UPDATE company_message_topics SET is_archived = ? WHERE supplier_id = ? AND id = ?');
        $stmt->execute([(int) $archived, $supplierId, $topicId]);
        if ($stmt->rowCount() > 0) return true;

        $stmt = $pdo->prepare('SELECT id FROM company_message_topics WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $topicId]);
        return $stmt->fetchColumn() !== false;
    }

    public function delete(int $supplierId, int $topicId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM company_message_topics WHERE supplier_id = ? AND id = ?');
        $stmt->execute([$supplierId, $topicId]);
        return $stmt->rowCount() === 1;
    }

    public function markRead(int $supplierId, int $topicId, int $userId, int $messageId, bool $isClient = false): bool
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $topic = $this->lockTopic($pdo, $supplierId, $topicId);
            if ($topic === null) {
                $pdo->rollBack();
                return false;
            }

            $visibility = $isClient ? ' AND is_internal = 0' : '';
            $stmt = $pdo->prepare("SELECT id FROM company_messages WHERE supplier_id = ? AND topic_id = ? AND id = ?$visibility");
            $stmt->execute([$supplierId, $topicId, $messageId]);
            if ($stmt->fetchColumn() === false) {
                $pdo->rollBack();
                return false;
            }
            if (!$topic['is_archived']) {
                $stmt = $pdo->prepare(
                    'INSERT INTO company_message_reads (supplier_id, topic_id, user_id, last_read_message_id)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id))'
                );
                $stmt->execute([$supplierId, $topicId, $userId, $messageId]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return true;
    }

    private function lockTopic(PDO $pdo, int $supplierId, int $topicId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT is_archived, workflow_status, workflow_version, assignee_user_id, due_on, notify_by_email
             FROM company_message_topics WHERE supplier_id = ? AND id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId, $topicId]);
        return $stmt->fetch() ?: null;
    }

    public function attachment(int $supplierId, int $topicId, int $messageId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT attachment_name, attachment_content FROM company_messages
             WHERE supplier_id = ? AND topic_id = ? AND id = ? AND is_internal = 0 AND attachment_name IS NOT NULL'
        );
        $stmt->execute([$supplierId, $topicId, $messageId]);
        return $stmt->fetch() ?: null;
    }

    private function unreadExpression(bool $isClient): string
    {
        $column = $isClient ? 'last_staff_message_id' : 'last_client_message_id';
        return "t.$column > COALESCE(r.last_read_message_id, 0)";
    }

    /** @return array{string,string} */
    private function workflowProjection(bool $isClient): array
    {
        $overdue = $this->overdueCondition($isClient);
        return $isClient
            ? ["t.workflow_status, CASE WHEN t.workflow_status = 'waiting_client' THEN t.due_on END AS due_on, ($overdue) AS is_overdue", '']
            : ["t.workflow_status, t.workflow_version, t.assignee_user_id, u_assignee.name AS assignee_name, t.due_on, t.notify_by_email, ($overdue) AS is_overdue",
                'LEFT JOIN users u_assignee ON u_assignee.id = t.assignee_user_id'];
    }

    /** @return array{string,list<int|string>} */
    private function workflowFilter(string $filter, int $userId, bool $isClient): array
    {
        if (in_array($filter, self::STATES, true)) {
            return [' AND t.workflow_status = ?', [$filter]];
        }
        if ($filter === 'action_required') {
            return $isClient
                ? [" AND t.workflow_status = 'waiting_client'", []]
                : [" AND t.workflow_status = 'waiting_accountant' AND (t.assignee_user_id IS NULL OR t.assignee_user_id = ?)", [$userId]];
        }
        if ($filter === 'overdue') {
            return [' AND ' . $this->overdueCondition($isClient), []];
        }
        if ($isClient) {
            return ['', []];
        }
        return match ($filter) {
            'mine' => [" AND t.assignee_user_id = ? AND t.workflow_status <> 'resolved'", [$userId]],
            'unassigned' => [" AND t.assignee_user_id IS NULL AND t.workflow_status <> 'resolved'", []],
            default => ['', []],
        };
    }

    private function overdueCondition(bool $isClient): string
    {
        $state = $this->activeDeadlineState($isClient);
        return "t.is_archived = 0 AND t.due_on < CURRENT_DATE() AND $state";
    }

    private function activeDeadlineState(bool $isClient): string
    {
        return $isClient ? "t.workflow_status = 'waiting_client'" : "t.workflow_status <> 'resolved'";
    }

    private function logWorkflow(int $supplierId, int $topicId, int $userId, array $before, array $after): void
    {
        $this->logger->log('company_message.workflow_changed', $userId, 'company_message_topic', $topicId,
            ['before' => $before, 'after' => $after], supplierId: $supplierId);
    }

    private function isoTime(string $time): string
    {
        return str_replace(' ', 'T', $time) . 'Z';
    }
}
