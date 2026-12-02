ALTER TABLE journal_entry_document_links
  ADD COLUMN IF NOT EXISTS fx_revaluation TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS fx_basis_foreign DECIMAL(15,2) NULL;
