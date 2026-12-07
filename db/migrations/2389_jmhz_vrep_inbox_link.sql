ALTER TABLE submission_inbox_messages
    ADD COLUMN IF NOT EXISTS downloaded_via_isds TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS matched_payroll_submission_id BIGINT UNSIGNED NULL,
    ADD INDEX IF NOT EXISTS idx_submission_inbox_payroll_match (matched_payroll_submission_id),
    ADD CONSTRAINT fk_submission_inbox_payroll_match
        FOREIGN KEY IF NOT EXISTS (matched_payroll_submission_id)
        REFERENCES payroll_submissions (id) ON DELETE SET NULL;

ALTER TABLE payroll_obligations
    ADD INDEX IF NOT EXISTS idx_payroll_obligations_agenda_period
        (supplier_id, environment, agenda_code, period_start);
