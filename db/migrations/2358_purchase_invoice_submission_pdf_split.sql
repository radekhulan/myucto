ALTER TABLE purchase_invoice_submissions
    ADD COLUMN IF NOT EXISTS split_parent_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS split_page_range VARCHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS split_page_plan VARCHAR(128) NULL,
    ADD UNIQUE KEY IF NOT EXISTS uq_pi_submission_split_part (supplier_id, split_parent_id, split_page_range),
    ADD CONSTRAINT fk_pi_submission_split_parent FOREIGN KEY IF NOT EXISTS (split_parent_id)
        REFERENCES purchase_invoice_submissions (id) ON DELETE CASCADE;
