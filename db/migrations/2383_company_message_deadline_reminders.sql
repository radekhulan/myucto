ALTER TABLE company_message_topics
    ADD COLUMN IF NOT EXISTS last_overdue_notice_on DATE NULL,
    ADD INDEX IF NOT EXISTS idx_message_topic_overdue_notice (is_archived, workflow_status, notify_by_email, due_on);
