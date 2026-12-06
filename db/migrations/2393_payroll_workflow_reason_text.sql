ALTER TABLE payroll_time_months
  MODIFY COLUMN reopen_reason LONGTEXT NULL;

ALTER TABLE payroll_time_month_events
  MODIFY COLUMN reason LONGTEXT NULL;

ALTER TABLE payroll_time_month_manual_summaries
  MODIFY COLUMN reason LONGTEXT NOT NULL;

ALTER TABLE payroll_jmhz_deferrals
  MODIFY COLUMN reason LONGTEXT NOT NULL,
  MODIFY COLUMN revoke_reason LONGTEXT NULL,
  DROP CONSTRAINT IF EXISTS chk_payroll_jmhz_deferral_reason,
  DROP CONSTRAINT IF EXISTS chk_payroll_jmhz_deferral_revocation;

ALTER TABLE payroll_jmhz_deferrals
  ADD CONSTRAINT chk_payroll_jmhz_deferral_reason CHECK (TRIM(reason) <> ''),
  ADD CONSTRAINT chk_payroll_jmhz_deferral_revocation CHECK (
    (status = 'active' AND revoked_at IS NULL AND revoked_by IS NULL AND revoke_reason IS NULL)
    OR (status = 'revoked' AND revoked_at IS NOT NULL AND revoked_by IS NOT NULL
      AND revoke_reason IS NOT NULL AND TRIM(revoke_reason) <> '')
  );

ALTER TABLE payroll_submission_manual_acceptances
  MODIFY COLUMN note LONGTEXT NOT NULL,
  DROP CONSTRAINT IF EXISTS chk_payroll_submission_manual_acceptance_shape;

ALTER TABLE payroll_submission_manual_acceptances
  ADD CONSTRAINT chk_payroll_submission_manual_acceptance_shape CHECK (
    submission_row_version_before > 0 AND superseded_predecessor IN (0, 1)
    AND TRIM(note) <> '' AND request_fingerprint REGEXP '^[0-9a-f]{64}$'
  );

ALTER TABLE payroll_hourly_evidence_revisions
  MODIFY COLUMN reason LONGTEXT NOT NULL;

ALTER TABLE payroll_run_validations
  MODIFY COLUMN override_reason LONGTEXT NULL;
