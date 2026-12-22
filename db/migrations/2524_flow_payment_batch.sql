ALTER TABLE payment_orders
    ADD COLUMN IF NOT EXISTS flow_batch_review TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS flow_batch_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN IF NOT EXISTS flow_batch_approved_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS flow_batch_approved_at DATETIME NULL;
