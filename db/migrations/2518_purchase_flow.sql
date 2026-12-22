ALTER TABLE purchase_approval_workflow_runs
    ADD COLUMN IF NOT EXISTS accountant_review TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS hold_payment TINYINT(1) NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_purchase_flow_status (supplier_id, status, purchase_invoice_id, round);
