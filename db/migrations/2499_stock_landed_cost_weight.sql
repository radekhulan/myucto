ALTER TABLE stock_landed_costs
    MODIFY COLUMN allocation ENUM('by_value', 'by_qty', 'by_weight') NOT NULL DEFAULT 'by_value';

ALTER TABLE stock_document_lines
    ADD COLUMN IF NOT EXISTS accounting_weight_g INT UNSIGNED NULL;
