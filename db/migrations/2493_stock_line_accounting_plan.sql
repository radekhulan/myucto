ALTER TABLE stock_document_lines
    ADD COLUMN IF NOT EXISTS accounting_purpose VARCHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS accounting_dimensions JSON NULL,
    ADD COLUMN IF NOT EXISTS accounting_posting_plan JSON NULL;
