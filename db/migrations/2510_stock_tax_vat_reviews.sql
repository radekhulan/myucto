CREATE TABLE IF NOT EXISTS stock_tax_vat_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  assessment_id BIGINT UNSIGNED NOT NULL,
  original_vat_on DATE NOT NULL,
  reviewed_on DATE NOT NULL,
  amount DECIMAL(17,2) NOT NULL,
  reason TEXT NOT NULL,
  evidence_ref VARCHAR(255) NOT NULL,
  reviewed_by BIGINT UNSIGNED NOT NULL,
  reviewed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  journal_entry_id BIGINT UNSIGNED NULL,
  approved_amount DECIMAL(17,2) NULL,
  approved_at DATETIME(6) NULL,
  approved_by BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_str_assessment (supplier_id, assessment_id),
  UNIQUE KEY uq_str_journal (supplier_id, journal_entry_id),
  KEY ix_str_vat_on (supplier_id, original_vat_on, approved_at),
  FOREIGN KEY fk_str_assessment (assessment_id) REFERENCES stock_tax_assessments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_dated_cost_breakdown
  ADD INDEX IF NOT EXISTS idx_sdcb_tax_period (supplier_id, kind, entry_date, target_document_id);
