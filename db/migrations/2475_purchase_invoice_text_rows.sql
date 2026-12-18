ALTER TABLE purchase_invoice_items
    ADD COLUMN IF NOT EXISTS item_kind ENUM('standard','text') NOT NULL DEFAULT 'standard' AFTER description;
