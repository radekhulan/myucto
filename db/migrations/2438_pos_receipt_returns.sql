CREATE TABLE IF NOT EXISTS pos_receipt_returns (
    supplier_id INT UNSIGNED NOT NULL,
    receipt_id BIGINT UNSIGNED NOT NULL,
    credit_note_id BIGINT UNSIGNED NOT NULL,
    idempotency_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    draft_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    channel ENUM('cash', 'card_terminal', 'bank_transfer') NOT NULL,
    quantities_json JSON NOT NULL,
    PRIMARY KEY (credit_note_id),
    UNIQUE KEY uq_pos_return_request (supplier_id, idempotency_key),
    KEY ix_pos_return_receipt (supplier_id, receipt_id),
    CONSTRAINT fk_pos_return_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_pos_return_receipt FOREIGN KEY (receipt_id) REFERENCES quick_receipts(id) ON DELETE CASCADE,
    CONSTRAINT fk_pos_return_credit FOREIGN KEY (credit_note_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE quick_receipts ADD INDEX IF NOT EXISTS ix_quick_receipts_device_created (supplier_id, device_id, created_at, id);
