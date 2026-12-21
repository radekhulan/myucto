ALTER TABLE stock_dated_cost_adjustments
  ADD COLUMN IF NOT EXISTS reverse_adjustment_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS journal_required TINYINT(1) NOT NULL DEFAULT 1,
  ADD UNIQUE KEY IF NOT EXISTS uq_sdca_reversal (supplier_id, reverse_adjustment_id);

ALTER TABLE stock_dated_cost_parts
  ADD COLUMN IF NOT EXISTS basis_line_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS basis_warehouse_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (adjustment_id, source_line_id, stock_item_id, warehouse_id, basis_line_id, basis_warehouse_id);

CREATE TABLE IF NOT EXISTS stock_dated_cost_breakdown (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  adjustment_id BIGINT UNSIGNED NOT NULL,
  supplier_id INT UNSIGNED NOT NULL,
  source_line_id BIGINT UNSIGNED NOT NULL,
  target_document_id BIGINT UNSIGNED NULL,
  target_line_id BIGINT UNSIGNED NULL,
  warehouse_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('stock','assembly','expense') NOT NULL,
  purpose VARCHAR(30) NULL,
  quantity DECIMAL(29,12) NOT NULL,
  amount DECIMAL(17,2) NOT NULL,
  account_code VARCHAR(30) NOT NULL,
  counter_account_code VARCHAR(30) NOT NULL,
  entry_date DATE NOT NULL,
  basis_line_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  basis_warehouse_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_sdcb_adjustment (supplier_id, adjustment_id, id),
  KEY idx_sdcb_target (supplier_id, target_document_id, kind, entry_date),
  KEY idx_sdcb_item_date (supplier_id, stock_item_id, kind, entry_date, adjustment_id),
  CONSTRAINT fk_sdcb_adjustment FOREIGN KEY (adjustment_id) REFERENCES stock_dated_cost_adjustments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
