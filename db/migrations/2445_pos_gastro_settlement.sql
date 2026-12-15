CREATE TABLE IF NOT EXISTS pos_gastro_order_settlements (
    supplier_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    order_version INT UNSIGNED NOT NULL,
    claim_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    claimed_by BIGINT UNSIGNED NOT NULL,
    claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at DATETIME NULL,
    sale_key CHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recovery_key CHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payment_json JSON NULL,
    initial_receipt_id BIGINT UNSIGNED NULL,
    final_receipt_id BIGINT UNSIGNED NULL,
    completed_at DATETIME NULL,
    PRIMARY KEY (supplier_id, order_id),
    UNIQUE KEY uq_gastro_claim_key (supplier_id, claim_key),
    UNIQUE KEY uq_gastro_sale_key (supplier_id, sale_key),
    CONSTRAINT fk_gastro_settle_order FOREIGN KEY (supplier_id, order_id) REFERENCES pos_gastro_orders(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE pos_gastro_order_events
    MODIFY COLUMN event_type ENUM('opened', 'appended', 'edited', 'sent', 'ready', 'reopened', 'moved', 'merged', 'split', 'cancelled', 'paid') NOT NULL;
