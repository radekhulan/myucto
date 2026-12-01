SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE company_message_topics
    ADD COLUMN IF NOT EXISTS is_archived TINYINT(1) NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_message_topic_archive_activity (supplier_id, is_archived, last_message_id),
    DROP INDEX IF EXISTS idx_message_topic_activity;

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT r.id, 'documents.messages.delete', 2
FROM roles r
WHERE r.system_key IN ('admin', 'admin_plus')
  AND NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'rbac_company_messages_delete_initialized');

INSERT IGNORE INTO app_meta (k, v)
VALUES ('rbac_company_messages_delete_initialized', '1');
