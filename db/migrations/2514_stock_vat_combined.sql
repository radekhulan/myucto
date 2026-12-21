ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS stock_vat_reduced TINYINT(1) NOT NULL DEFAULT 0;
