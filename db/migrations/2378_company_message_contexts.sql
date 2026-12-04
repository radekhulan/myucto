SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_message_contexts (
    supplier_id INT UNSIGNED NOT NULL,
    topic_id BIGINT UNSIGNED NOT NULL,
    target_kind ENUM('document', 'purchase_invoice', 'incoming_document', 'document_request', 'bank_transaction') NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (supplier_id, topic_id),
    KEY idx_message_context_target (supplier_id, target_kind, target_id, topic_id),
    CONSTRAINT fk_message_context_topic FOREIGN KEY (supplier_id, topic_id)
        REFERENCES company_message_topics (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
