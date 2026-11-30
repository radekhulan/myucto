ALTER TABLE purchase_invoice_submissions
  MODIFY COLUMN submitted_via ENUM('portal','document_request','staff','email','cloud') NOT NULL DEFAULT 'portal';

CREATE TABLE IF NOT EXISTS purchase_invoice_cloud_items (
  supplier_id INT UNSIGNED NOT NULL,
  source_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  item_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  submission_id BIGINT UNSIGNED NULL,
  status ENUM('received','rejected','archived','changed') NOT NULL,
  error_code VARCHAR(64) CHARACTER SET ascii NULL,
  archive_attempted_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (supplier_id, source_key, item_id, revision_key),
  KEY idx_pi_cloud_pending (supplier_id, source_key, status, archive_attempted_at, created_at),
  KEY idx_pi_cloud_submission (submission_id),
  CONSTRAINT fk_pi_cloud_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_pi_cloud_submission FOREIGN KEY (submission_id) REFERENCES purchase_invoice_submissions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_invoice_cloud_tokens (
  supplier_id INT UNSIGNED NOT NULL,
  source_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  refresh_token_enc TEXT NOT NULL,
  PRIMARY KEY (supplier_id, source_key),
  CONSTRAINT fk_pi_cloud_tokens_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
