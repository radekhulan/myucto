ALTER TABLE payroll_attendance_imports
    ADD COLUMN IF NOT EXISTS source_approval_mode TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS source_approval_json JSON NULL,
    ADD COLUMN IF NOT EXISTS apply_report_json JSON NULL;
