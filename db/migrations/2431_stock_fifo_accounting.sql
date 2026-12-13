ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS stock_fifo_accounting_from DATE NULL;

ALTER TABLE stock_documents
  ADD COLUMN IF NOT EXISTS fifo_assembly_issue_document_id BIGINT UNSIGNED NULL,
  ADD INDEX IF NOT EXISTS ix_sd_fifo_assembly_issue (supplier_id, fifo_assembly_issue_document_id);

ALTER TABLE stock_document_lines
  ADD COLUMN IF NOT EXISTS fifo_return_issue_line_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS fifo_book_receipt_cost DECIMAL(15,2) NULL;

CREATE TABLE IF NOT EXISTS stock_fifo_book_allocations (
  supplier_id INT UNSIGNED NOT NULL,
  stock_document_line_id BIGINT UNSIGNED NOT NULL,
  allocation_no INT UNSIGNED NOT NULL,
  source_line_id BIGINT UNSIGNED NULL,
  basis ENUM('receipt','opening','estimated') NOT NULL,
  quantity_t BIGINT UNSIGNED NOT NULL,
  value_c BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (supplier_id, stock_document_line_id, allocation_no),
  CONSTRAINT fk_fifo_book_alloc_line FOREIGN KEY (supplier_id, stock_document_line_id)
    REFERENCES stock_document_lines(supplier_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_fifo_book_alloc_qty CHECK (quantity_t > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
