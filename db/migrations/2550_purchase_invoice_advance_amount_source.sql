ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS advance_paid_amount_source ENUM('linked', 'manual') NULL DEFAULT NULL AFTER advance_paid_amount;
