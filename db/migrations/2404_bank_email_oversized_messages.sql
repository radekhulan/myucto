ALTER TABLE bank_email_processed_messages
    MODIFY COLUMN status ENUM('processed_success','duplicate','parse_failed','security_rejected','match_failed','postprocess_failed','skipped_old','skipped_known','attachment_imported','too_large') NOT NULL,
    ADD COLUMN IF NOT EXISTS imap_uidvalidity BIGINT UNSIGNED NULL AFTER imap_uid,
    ADD COLUMN IF NOT EXISTS message_size BIGINT UNSIGNED NULL AFTER imap_uidvalidity,
    ADD COLUMN IF NOT EXISTS dismissed_at DATETIME NULL AFTER error_message,
    ADD UNIQUE INDEX IF NOT EXISTS uq_bepm_account_uid (imap_account_id, imap_uidvalidity, imap_uid);
