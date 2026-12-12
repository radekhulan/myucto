ALTER TABLE myeet_checkouts
    ADD KEY IF NOT EXISTS ix_myeet_checkouts_company_license (supplier_id, sale_managed);
