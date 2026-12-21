CREATE TABLE IF NOT EXISTS stock_dated_cost_adjustments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  document_id BIGINT UNSIGNED NOT NULL,
  match_id BIGINT UNSIGNED NULL,
  entry_date DATE NOT NULL,
  booked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  amount DECIMAL(17,2) NOT NULL,
  journal_entry_id BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_sdca_journal (journal_entry_id),
  KEY idx_sdca_receipt (supplier_id, document_id, entry_date),
  KEY idx_sdca_match (supplier_id, match_id, id),
  KEY idx_sdca_date (supplier_id, entry_date, id),
  CONSTRAINT fk_sdca_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_sdca_document FOREIGN KEY (document_id) REFERENCES stock_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_sdca_match FOREIGN KEY (match_id) REFERENCES stock_purchase_matches(id) ON DELETE SET NULL,
  CONSTRAINT fk_sdca_journal FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_dated_cost_parts (
  adjustment_id BIGINT UNSIGNED NOT NULL,
  supplier_id INT UNSIGNED NOT NULL,
  source_line_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  warehouse_id BIGINT UNSIGNED NOT NULL,
  entry_date DATE NOT NULL,
  amount DECIMAL(17,2) NOT NULL,
  PRIMARY KEY (adjustment_id, source_line_id, warehouse_id),
  KEY idx_sdcp_item_date (supplier_id, stock_item_id, entry_date, adjustment_id),
  KEY idx_sdcp_date (supplier_id, entry_date, adjustment_id),
  CONSTRAINT fk_sdcp_adjustment FOREIGN KEY (adjustment_id) REFERENCES stock_dated_cost_adjustments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_purchase_matches
  ADD COLUMN IF NOT EXISTS reversed_on DATE NULL;

ALTER TABLE stock_landed_costs
  ADD COLUMN IF NOT EXISTS applied_on DATE NULL,
  ADD COLUMN IF NOT EXISTS replaced_on DATE NULL;

ALTER TABLE stock_documents
  MODIFY COLUMN booked_at TIMESTAMP(6) NULL DEFAULT NULL COMMENT 'doc-lock vzor F6 (tax_evidence) — nastaví post()';

ALTER TABLE stock_document_lines
  MODIFY COLUMN ledger_booked_at TIMESTAMP(6) NULL DEFAULT NULL;
