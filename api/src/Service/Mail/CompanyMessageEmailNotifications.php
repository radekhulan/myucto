<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mail;

use DateTimeImmutable;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Mail\RateLimit\MailSendCounter;
use PDO;

final class CompanyMessageEmailNotifications
{
    public const TEMPLATE = 'company_message_notification';
    public const PREFERENCE_KEY = 'notifications.company_messages_email';

    private const RECIPIENTS = "FROM user_suppliers us
        JOIN users u ON u.id = us.user_id AND u.is_active = 1
        JOIN roles base ON base.id = u.role_id AND base.role_type = 'client' AND base.is_active = 1
        JOIN roles effective ON effective.id = COALESCE(us.role_id, u.role_id)
            AND effective.role_type = 'client' AND effective.is_active = 1
        JOIN role_permissions p ON p.role_id = effective.id
            AND p.permission_key = 'documents.messages' AND p.access_level IN (1, 2)
        LEFT JOIN user_preferences pref ON pref.user_id = u.id AND pref.pref_key = ?";

    private const OPTED_IN = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(pref.payload, '$.enabled')), 'true') <> 'false'";
    private const OVERDUE = "t.is_archived = 0 AND t.notify_by_email = 1
        AND t.workflow_status = 'waiting_client' AND t.due_on < CURRENT_DATE()";

    public function __construct(private readonly Connection $db) {}

    public function enqueue(int $supplierId, int $topicId, int $messageId, int $authorId, bool $expectsReply): void
    {
        $now = (new DateTimeImmutable())->format(MailSendCounter::SQL_FORMAT);
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO mail_outbox (created_at, not_before, template, recipients, payload)
             SELECT ?, ?, ?, 1, JSON_OBJECT('supplier_id', us.supplier_id, 'topic_id', CAST(? AS UNSIGNED),
                        'message_id', CAST(? AS UNSIGNED), 'recipient_id', u.id, 'expects_reply', CAST(? AS UNSIGNED))
             " . self::RECIPIENTS . "
             WHERE us.supplier_id = ? AND u.id <> ? AND " . self::OPTED_IN,
        );
        $stmt->execute([$now, $now, self::TEMPLATE, $topicId, $messageId, (int) $expectsReply, self::PREFERENCE_KEY, $supplierId, $authorId]);
    }

    public function enqueueOverdue(): int
    {
        $pdo = $this->db->pdo();
        $overdue = self::OVERDUE;
        $notQueued = 'NOT (t.last_overdue_notice_on <=> t.due_on)';
        $topics = $pdo->query("SELECT t.supplier_id, t.id, t.due_on FROM company_message_topics t
            WHERE $overdue AND $notQueued ORDER BY t.due_on, t.id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        $mark = $pdo->prepare("UPDATE company_message_topics t SET last_overdue_notice_on = due_on
            WHERE t.supplier_id = ? AND t.id = ? AND t.due_on = ? AND $overdue AND $notQueued");
        $insert = $pdo->prepare("INSERT INTO mail_outbox (created_at, not_before, template, recipients, payload)
            SELECT ?, ?, ?, 1, JSON_OBJECT('supplier_id', us.supplier_id, 'topic_id', CAST(? AS UNSIGNED),
                'recipient_id', u.id, 'overdue_on', ?)
            " . self::RECIPIENTS . " WHERE us.supplier_id = ? AND " . self::OPTED_IN);
        $now = (new DateTimeImmutable())->format(MailSendCounter::SQL_FORMAT);

        $queued = 0;
        foreach ($topics as $topic) {
            $pdo->beginTransaction();
            try {
                $mark->execute([$topic['supplier_id'], $topic['id'], $topic['due_on']]);
                if ($mark->rowCount() > 0) {
                    $insert->execute([$now, $now, self::TEMPLATE, $topic['id'], $topic['due_on'], self::PREFERENCE_KEY, $topic['supplier_id']]);
                    $queued += $insert->rowCount();
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        return $queued;
    }

    public function recipient(int $supplierId, int $topicId, int $messageId, int $recipientId, ?string $overdueOn): ?array
    {
        $messageJoin = $overdueOn === null
            ? "JOIN company_messages m ON m.supplier_id = t.supplier_id AND m.topic_id = t.id AND m.id = ?
                  AND m.is_internal = 0 AND m.author_type = 'staff'"
            : '';
        $deadlineFilter = $overdueOn !== null ? ' AND t.due_on = ? AND ' . self::OVERDUE : '';
        $stmt = $this->db->pdo()->prepare(
            'SELECT u.email, u.locale, s.company_name, t.title ' . self::RECIPIENTS . "
             JOIN company_message_topics t ON t.supplier_id = us.supplier_id AND t.id = ?
             $messageJoin
             JOIN supplier s ON s.id = t.supplier_id
             WHERE us.supplier_id = ? AND u.id = ? AND t.is_archived = 0 AND t.notify_by_email = 1
                   $deadlineFilter AND " . self::OPTED_IN,
        );
        $stmt->execute($overdueOn === null
            ? [self::PREFERENCE_KEY, $topicId, $messageId, $supplierId, $recipientId]
            : [self::PREFERENCE_KEY, $topicId, $supplierId, $recipientId, $overdueOn]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false && filter_var($row['email'], FILTER_VALIDATE_EMAIL) !== false ? $row : null;
    }
}
