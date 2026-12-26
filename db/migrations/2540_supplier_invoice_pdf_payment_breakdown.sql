ALTER TABLE supplier
    ADD COLUMN IF NOT EXISTS invoice_pdf_payment_breakdown TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_bank_always;

ALTER TABLE invoices
    ADD COLUMN IF NOT EXISTS pdf_payment_breakdown_hash CHAR(64) CHARACTER SET ascii DEFAULT NULL AFTER pdf_generated_at;

ALTER TABLE invoice_payments
    ADD INDEX IF NOT EXISTS idx_invpay_supplier_invoice_date (supplier_id, invoice_id, paid_on, id);
