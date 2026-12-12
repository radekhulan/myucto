ALTER TABLE invoices
    ADD INDEX IF NOT EXISTS idx_inv_supplier_list_amount (supplier_id, total_with_vat);

ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS list_tax_date DATE GENERATED ALWAYS AS (COALESCE(tax_date, issue_date)) VIRTUAL,
    ADD INDEX IF NOT EXISTS idx_pi_supplier_list_amount (supplier_id, total_with_vat),
    ADD INDEX IF NOT EXISTS idx_pi_supplier_list_tax_date (supplier_id, list_tax_date);

ALTER TABLE cash_documents
    ADD COLUMN IF NOT EXISTS list_signed_amount DECIMAL(15,2) GENERATED ALWAYS AS (CASE WHEN doc_type = 'in' THEN total_amount ELSE -total_amount END) VIRTUAL,
    ADD INDEX IF NOT EXISTS idx_cashdoc_supplier_list_signed_amount (supplier_id, list_signed_amount);

ALTER TABLE internal_documents
    ADD INDEX IF NOT EXISTS idx_internal_document_amount (supplier_id, amount);

ALTER TABLE bank_transactions
    ADD INDEX IF NOT EXISTS idx_bt_statement_amount (statement_id, amount);
