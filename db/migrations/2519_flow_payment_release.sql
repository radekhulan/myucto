ALTER TABLE purchase_approval_workflow_runs
    ADD COLUMN IF NOT EXISTS released_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS released_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS release_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;

ALTER TABLE payment_order_items
    ADD COLUMN IF NOT EXISTS flow_release_version CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;
