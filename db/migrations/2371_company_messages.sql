SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_message_topics (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_client_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_staff_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    last_activity_at DATETIME NOT NULL,
    UNIQUE KEY uq_message_topic_supplier (supplier_id, id),
    KEY idx_message_topic_activity (supplier_id, last_message_id),
    CONSTRAINT fk_message_topic_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NULL,
    author_type ENUM('client', 'staff') NOT NULL,
    body TEXT NOT NULL,
    attachment_name VARCHAR(200) NULL,
    attachment_content MEDIUMBLOB NULL,
    created_at DATETIME NOT NULL,
    KEY idx_company_message_topic (supplier_id, topic_id, id),
    CONSTRAINT fk_company_message_topic FOREIGN KEY (supplier_id, topic_id)
        REFERENCES company_message_topics(supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_company_message_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_message_reads (
    supplier_id INT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    last_read_message_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (supplier_id, topic_id, user_id),
    CONSTRAINT fk_company_message_read_topic FOREIGN KEY (supplier_id, topic_id)
        REFERENCES company_message_topics(supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_company_message_read_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT r.id, 'documents.messages', IF(r.system_key = 'readonly', 1, 2)
FROM roles r
WHERE r.system_key IN ('admin', 'admin_plus', 'accountant', 'readonly', 'client')
  AND NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'rbac_company_messages_defaults_initialized');

INSERT IGNORE INTO app_meta (k, v)
VALUES ('rbac_company_messages_defaults_initialized', '1');
