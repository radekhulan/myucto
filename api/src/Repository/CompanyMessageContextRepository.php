<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;
use PDO;

final class CompanyMessageContextRepository
{
    public function __construct(private readonly Connection $db) {}

    public static function link(PDO $pdo, int $supplierId, int $topicId, string $kind, int $targetId): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO company_message_contexts (supplier_id, topic_id, target_kind, target_id) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$supplierId, $topicId, $kind, $targetId]);
    }

    /** @return ?array{kind:string,target_id:int} */
    public function forTopic(int $supplierId, int $topicId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT target_kind AS kind, target_id FROM company_message_contexts WHERE supplier_id = ? AND topic_id = ?'
        );
        $stmt->execute([$supplierId, $topicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['kind' => $row['kind'], 'target_id' => (int) $row['target_id']];
    }

    /** @return ?array{topic_id:int,is_archived:bool} */
    public function latestTopic(int $supplierId, string $kind, int $targetId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT c.topic_id, t.is_archived FROM company_message_contexts c
             JOIN company_message_topics t ON t.supplier_id = c.supplier_id AND t.id = c.topic_id
             WHERE c.supplier_id = ? AND c.target_kind = ? AND c.target_id = ?
             ORDER BY t.is_archived, c.topic_id DESC LIMIT 1'
        );
        $stmt->execute([$supplierId, $kind, $targetId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['topic_id' => (int) $row['topic_id'], 'is_archived' => (bool) $row['is_archived']];
    }

    /** @return ?array{attachment_name:string,attachment_content:string} */
    public function clientAttachment(int $supplierId, int $topicId, int $messageId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT attachment_name, attachment_content FROM company_messages
             WHERE supplier_id = ? AND topic_id = ? AND id = ? AND author_type = 'client'
               AND is_internal = 0 AND attachment_name IS NOT NULL AND attachment_content IS NOT NULL"
        );
        $stmt->execute([$supplierId, $topicId, $messageId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
