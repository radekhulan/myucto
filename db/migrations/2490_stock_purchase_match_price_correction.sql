SET NAMES utf8mb4;

ALTER TABLE stock_purchase_matches
  ADD COLUMN IF NOT EXISTS request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN IF NOT EXISTS receipt_price_correction DECIMAL(15,2) NOT NULL DEFAULT 0;

UPDATE stock_purchase_matches SET request_id = UUID() WHERE request_id IS NULL;

ALTER TABLE stock_purchase_matches
  MODIFY COLUMN request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_spm_request (supplier_id, request_id);
