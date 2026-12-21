ALTER TABLE stock_tax_vat_sources
    ADD COLUMN IF NOT EXISTS original_vat DECIMAL(17,2) NULL,
    ADD COLUMN IF NOT EXISTS deduction_before_section76 DECIMAL(17,2) NULL,
    ADD COLUMN IF NOT EXISTS section76_provisional_percent TINYINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS section76_final_percent TINYINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS calculation JSON NULL;
