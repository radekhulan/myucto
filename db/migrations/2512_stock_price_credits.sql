CREATE TABLE IF NOT EXISTS stock_price_credits (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    credit_id BIGINT UNSIGNED NOT NULL,
    credit_item_id BIGINT UNSIGNED NOT NULL,
    credit_entry_id BIGINT UNSIGNED NOT NULL,
    purchase_id BIGINT UNSIGNED NOT NULL,
    receipt_line_id BIGINT UNSIGNED NOT NULL,
    adjustment_id BIGINT UNSIGNED NOT NULL,
    reversal_id BIGINT UNSIGNED NULL,
    entry_date DATE NOT NULL,
    known_on DATE NOT NULL,
    reversed_on DATE NULL,
    amount DECIMAL(17,2) NOT NULL,
    account_code VARCHAR(24) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    preview_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_by INT UNSIGNED NULL,
    reversed_by INT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_spc_adjustment (adjustment_id),
    UNIQUE KEY uq_spc_reversal (reversal_id),
    UNIQUE KEY uq_spc_request (supplier_id, request_id, receipt_line_id),
    KEY idx_spc_credit (supplier_id, credit_id, credit_item_id, reversed_on),
    KEY idx_spc_entry (supplier_id, credit_entry_id, reversed_on),
    KEY idx_spc_purchase (supplier_id, purchase_id, reversed_on),
    KEY idx_spc_receipt (supplier_id, receipt_line_id, reversed_on),
    CONSTRAINT fk_spc_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_dated_cost_adjustments
    ADD COLUMN IF NOT EXISTS price_credit_invoice_id BIGINT UNSIGNED NULL;
