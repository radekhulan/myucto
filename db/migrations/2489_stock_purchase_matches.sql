SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS stock_purchase_matches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  purchase_invoice_item_id BIGINT UNSIGNED NULL,
  stock_document_line_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  invoice_amount DECIMAL(15,2) NOT NULL,
  receipt_amount DECIMAL(15,2) NOT NULL,
  match_date DATE NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_by BIGINT UNSIGNED NULL,
  reversed_at DATETIME NULL,
  reversed_by BIGINT UNSIGNED NULL,
  KEY idx_spm_invoice (supplier_id, purchase_invoice_item_id, reversed_at, match_date),
  KEY idx_spm_receipt (supplier_id, stock_document_line_id, reversed_at, match_date),
  CONSTRAINT fk_spm_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_spm_invoice_item FOREIGN KEY (purchase_invoice_item_id) REFERENCES purchase_invoice_items(id) ON DELETE SET NULL,
  CONSTRAINT fk_spm_receipt_line FOREIGN KEY (stock_document_line_id) REFERENCES stock_document_lines(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
