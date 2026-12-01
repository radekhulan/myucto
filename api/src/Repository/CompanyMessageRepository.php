<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class CompanyMessageRepository
{
    public const PAGE_SIZE = 50;

    public function __construct(private readonly Connection $db) {}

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

    public function topics(int $supplierId, int $userId, bool $isClient, bool $unreadOnly, bool $archived, int $before): array
    {
        $unread = $this->unreadExpression($isClient);
        $filter = $unreadOnly && !$archived ? " AND $unread" : '';
        $cursor = $before > 0 ? ' AND t.last_message_id < ?' : '';
        $limit = self::PAGE_SIZE + 1;
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id, t.title, t.last_message_id, t.last_activity_at, (t.is_archived = 0 AND $unread) AS unread
             FROM company_message_topics t
             LEFT JOIN company_message_reads r ON r.supplier_id = t.supplier_id AND r.topic_id = t.id AND r.user_id = ?
             WHERE t.supplier_id = ? AND t.is_archived = ?$filter$cursor
             ORDER BY t.last_message_id DESC LIMIT $limit"
        );
        $params = [$userId, $supplierId, (int) $archived];
        if ($before > 0) $params[] = $before;
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            $row['unread'] = (bool) $row['unread'];
            $row['last_activity_at'] = $this->isoTime($row['last_activity_at']);
        }
        unset($row);
        return ['items' => $rows, 'next_before' => $more ? (int) end($rows)['last_message_id'] : null];
    }

    public function conversation(int $supplierId, int $topicId, int $before): ?array
    {
        $pdo = $this->db->pdo();
        $topic = $pdo->prepare('SELECT id, title, is_archived FROM company_message_topics WHERE supplier_id = ? AND id = ?');
        $topic->execute([$supplierId, $topicId]);
        $result = $topic->fetch();
        if ($result === false) return null;
        $result['is_archived'] = (bool) $result['is_archived'];

        $cursor = $before > 0 ? ' AND m.id < ?' : '';
        $limit = self::PAGE_SIZE + 1;
        $messages = $pdo->prepare(
            "SELECT m.id, m.author_id, u.name AS author_name, m.author_type, m.body, m.attachment_name, m.created_at
             FROM company_messages m LEFT JOIN users u ON u.id = m.author_id
             WHERE m.supplier_id = ? AND m.topic_id = ?$cursor ORDER BY m.id DESC LIMIT $limit"
        );
        $messages->execute($before > 0 ? [$supplierId, $topicId, $before] : [$supplierId, $topicId]);
        $rows = $messages->fetchAll();
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) array_pop($rows);
        foreach ($rows as &$row) {
            $row['created_at'] = $this->isoTime($row['created_at']);
        }
        unset($row);
        return $result + ['messages' => array_reverse($rows), 'next_before' => $more ? (int) end($rows)['id'] : null];
    }

    /** @param ?array{name:string, content:string} $attachment */
    public function send(
        int $supplierId,
        int $userId,
        bool $isClient,
        ?int $topicId,
        string $title,
        string $body,
        ?array $attachment,
    ): ?array {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            if ($topicId === null) {
                $stmt = $pdo->prepare('INSERT INTO company_message_topics (supplier_id, title, last_activity_at) VALUES (?, ?, UTC_TIMESTAMP())');
                $stmt->execute([$supplierId, $title]);
                $topicId = (int) $pdo->lastInsertId();
            } else {
                $archived = $this->lockTopic($pdo, $supplierId, $topicId);
                if ($archived === null || $archived) {
                    $pdo->rollBack();
                    return $archived === null ? null : ['archived' => true];
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO company_messages (supplier_id, topic_id, author_id, author_type, body, attachment_name, attachment_content, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $stmt->execute([$supplierId, $topicId, $userId, $isClient ? 'client' : 'staff', $body, $attachment['name'] ?? null, $attachment['content'] ?? null]);
            $messageId = (int) $pdo->lastInsertId();
            $authorColumn = $isClient ? 'last_client_message_id' : 'last_staff_message_id';
            $stmt = $pdo->prepare(
                "UPDATE company_message_topics SET last_message_id = ?, $authorColumn = ?, last_activity_at = UTC_TIMESTAMP()
                 WHERE supplier_id = ? AND id = ?"
            );
            $stmt->execute([$messageId, $messageId, $supplierId, $topicId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['topic_id' => $topicId, 'message_id' => $messageId];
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

    public function markRead(int $supplierId, int $topicId, int $userId, int $messageId): bool
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $archived = $this->lockTopic($pdo, $supplierId, $topicId);
            if ($archived === null) {
                $pdo->rollBack();
                return false;
            }

            $stmt = $pdo->prepare('SELECT id FROM company_messages WHERE supplier_id = ? AND topic_id = ? AND id = ?');
            $stmt->execute([$supplierId, $topicId, $messageId]);
            if ($stmt->fetchColumn() === false) {
                $pdo->rollBack();
                return false;
            }
            if (!$archived) {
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

    private function lockTopic(PDO $pdo, int $supplierId, int $topicId): ?bool
    {
        $stmt = $pdo->prepare('SELECT is_archived FROM company_message_topics WHERE supplier_id = ? AND id = ? FOR UPDATE');
        $stmt->execute([$supplierId, $topicId]);
        $archived = $stmt->fetchColumn();
        return $archived === false ? null : (bool) $archived;
    }

    public function attachment(int $supplierId, int $topicId, int $messageId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT attachment_name, attachment_content FROM company_messages
             WHERE supplier_id = ? AND topic_id = ? AND id = ? AND attachment_name IS NOT NULL'
        );
        $stmt->execute([$supplierId, $topicId, $messageId]);
        return $stmt->fetch() ?: null;
    }

    private function unreadExpression(bool $isClient): string
    {
        $column = $isClient ? 'last_staff_message_id' : 'last_client_message_id';
        return "t.$column > COALESCE(r.last_read_message_id, 0)";
    }

    private function isoTime(string $time): string
    {
        return str_replace(' ', 'T', $time) . 'Z';
    }
}
