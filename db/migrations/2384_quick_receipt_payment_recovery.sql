ALTER TABLE quick_receipts
  ADD COLUMN IF NOT EXISTS parent_receipt_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS sale_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN IF NOT EXISTS document_issue_code VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN IF NOT EXISTS document_issue_message VARCHAR(500) NULL,
  ADD INDEX IF NOT EXISTS ix_quick_receipts_parent_issue (supplier_id, parent_receipt_id, document_issue_code);
