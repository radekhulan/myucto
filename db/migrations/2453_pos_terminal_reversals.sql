CREATE TABLE IF NOT EXISTS pos_terminal_reversals (
    attempt_id BIGINT UNSIGNED NOT NULL,
    supplier_id INT UNSIGNED NOT NULL,
    receipt_id BIGINT UNSIGNED NOT NULL,
    credit_note_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    status ENUM('pending','confirmed','rejected') NOT NULL,
    provider_rejected TINYINT(1) NOT NULL DEFAULT 0,
    requested_at DATETIME(6) NOT NULL,
    confirmed_at DATETIME(6) NULL,
    PRIMARY KEY (attempt_id),
    UNIQUE KEY uniq_pos_reversal_receipt (supplier_id, receipt_id),
    UNIQUE KEY uniq_pos_reversal_credit (supplier_id, credit_note_id),
    CONSTRAINT fk_pos_reversal_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
