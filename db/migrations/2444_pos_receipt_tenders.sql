CREATE TABLE IF NOT EXISTS pos_receipt_tenders (
    supplier_id INT UNSIGNED NOT NULL,
    receipt_id BIGINT UNSIGNED NOT NULL,
    channel ENUM('cash','card_terminal') NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    payment_event_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (receipt_id, channel),
    UNIQUE KEY uniq_pos_receipt_tender_event (supplier_id, payment_event_id),
    CONSTRAINT fk_pos_receipt_tender_receipt FOREIGN KEY (receipt_id) REFERENCES quick_receipts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
