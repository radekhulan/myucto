ALTER TABLE stock_landed_costs
    ADD COLUMN IF NOT EXISTS customs_document_number VARCHAR(96) NULL AFTER purchase_invoice_item_id;
