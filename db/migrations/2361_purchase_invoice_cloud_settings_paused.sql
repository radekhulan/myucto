ALTER TABLE purchase_invoice_cloud_settings
    ADD COLUMN IF NOT EXISTS paused TINYINT(1) NOT NULL DEFAULT 0 AFTER enabled;
