ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS flow_cancelled_draft TINYINT(1) NOT NULL DEFAULT 0;
