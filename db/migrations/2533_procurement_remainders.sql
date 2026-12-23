ALTER TABLE procurement_budgets ADD COLUMN IF NOT EXISTS owner_id BIGINT UNSIGNED NULL;
ALTER TABLE procurement_lines ADD COLUMN IF NOT EXISTS closed_at DATETIME NULL;
ALTER TABLE procurement_documents ADD INDEX IF NOT EXISTS idx_procurement_vendor_period (supplier_id, vendor_id, document_date, status);
