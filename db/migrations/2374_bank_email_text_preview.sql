ALTER TABLE bank_email_processed_messages
    ADD COLUMN IF NOT EXISTS preview_ciphertext TEXT NULL,
    ADD COLUMN IF NOT EXISTS preview_truncated TINYINT(1) NOT NULL DEFAULT 0;
