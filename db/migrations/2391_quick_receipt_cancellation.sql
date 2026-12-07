ALTER TABLE quick_receipts
  ADD COLUMN IF NOT EXISTS cancel_idempotency_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD UNIQUE INDEX IF NOT EXISTS uq_quick_receipts_cancel_key (supplier_id, cancel_idempotency_key);
