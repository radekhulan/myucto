SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE company_message_topics
    ADD COLUMN IF NOT EXISTS workflow_status ENUM('open', 'waiting_accountant', 'waiting_client', 'resolved') NOT NULL DEFAULT 'open',
    ADD COLUMN IF NOT EXISTS workflow_version INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS assignee_user_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS due_on DATE NULL,
    ADD INDEX IF NOT EXISTS idx_message_topic_workflow (supplier_id, is_archived, workflow_status, last_message_id),
    ADD INDEX IF NOT EXISTS idx_message_topic_assignee (supplier_id, is_archived, assignee_user_id, last_message_id),
    ADD INDEX IF NOT EXISTS idx_message_topic_due (supplier_id, is_archived, due_on, last_message_id),
    ADD CONSTRAINT fk_message_topic_assignee FOREIGN KEY IF NOT EXISTS (assignee_user_id)
        REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE company_messages
    ADD COLUMN IF NOT EXISTS is_internal TINYINT(1) NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_company_message_visibility (supplier_id, topic_id, is_internal, id);
