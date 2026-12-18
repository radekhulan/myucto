ALTER TABLE accounting_opening_balances
    ADD COLUMN IF NOT EXISTS dimensions JSON NULL,
    ADD COLUMN IF NOT EXISTS dimension_hash CHAR(64) NOT NULL DEFAULT '',
    DROP INDEX IF EXISTS uq_aob,
    ADD UNIQUE INDEX IF NOT EXISTS uq_aob_dimension (supplier_id, account_code, side, dimension_hash);

ALTER TABLE journal_entry_document_links
    ADD COLUMN IF NOT EXISTS opening_account_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS opening_fx_rate DECIMAL(12,6) NULL,
    ADD COLUMN IF NOT EXISTS opening_amount DECIMAL(14,2) NULL,
    ADD INDEX IF NOT EXISTS idx_jedl_opening_account (supplier_id, opening_account_id);

CREATE TABLE IF NOT EXISTS accounting_opening_xlsx_imports (
    supplier_id INT UNSIGNED NOT NULL,
    import_kind ENUM('balance','issued','purchase') NOT NULL,
    file_hash BINARY(32) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id, import_kind, file_hash),
    CONSTRAINT fk_opening_xlsx_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
