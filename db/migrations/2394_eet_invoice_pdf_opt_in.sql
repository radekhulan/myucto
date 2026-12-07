ALTER TABLE eet_settings
    ADD COLUMN IF NOT EXISTS show_on_invoice_pdf TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS invoice_pdf_visibility_changed_at TIMESTAMP(6) NULL DEFAULT NULL;
