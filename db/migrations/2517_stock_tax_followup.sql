CREATE TABLE IF NOT EXISTS stock_tax_norm_allocations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  assessment_id BIGINT UNSIGNED NOT NULL,
  norm_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  norm_qty DECIMAL(14,3) NOT NULL,
  loss_qty DECIMAL(14,3) NOT NULL,
  book_cost DECIMAL(17,2) NOT NULL,
  UNIQUE KEY uq_stna_assessment_item (assessment_id, stock_item_id),
  KEY ix_stna_norm (supplier_id, norm_id, assessment_id),
  CONSTRAINT fk_stna_assessment FOREIGN KEY (assessment_id) REFERENCES stock_tax_assessments(id) ON DELETE CASCADE,
  CONSTRAINT chk_stna_quantities CHECK (norm_qty > 0 AND norm_qty <= loss_qty AND book_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_tax_norm_reclassifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  assessment_id BIGINT UNSIGNED NOT NULL,
  proposed_lines JSON NOT NULL,
  evidence_ref VARCHAR(255) NOT NULL,
  approved_by BIGINT UNSIGNED NOT NULL,
  approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  journal_entry_id BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_stnr_assessment (assessment_id),
  UNIQUE KEY uq_stnr_journal (supplier_id, journal_entry_id),
  CONSTRAINT fk_stnr_assessment FOREIGN KEY (assessment_id) REFERENCES stock_tax_assessments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_tax_gift_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  assessment_id BIGINT UNSIGNED NOT NULL,
  revaluation_on DATE NOT NULL,
  revaluation_amount DECIMAL(17,2) NOT NULL,
  unit_value DECIMAL(17,2) NOT NULL,
  deductible TINYINT(1) NOT NULL,
  reason TEXT NOT NULL,
  evidence_ref VARCHAR(255) NOT NULL,
  vat_followup VARCHAR(255) NULL,
  prior_period_ref VARCHAR(255) NULL,
  reviewed_by BIGINT UNSIGNED NOT NULL,
  reviewed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_stgr_snapshot (assessment_id, revaluation_on, revaluation_amount),
  CONSTRAINT fk_stgr_assessment FOREIGN KEY (assessment_id) REFERENCES stock_tax_assessments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
