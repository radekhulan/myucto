ALTER TABLE payroll_absences
  ADD COLUMN IF NOT EXISTS sickness_window_carried_confirmed TINYINT(1) NOT NULL DEFAULT 0
  AFTER sickness_window_carried_days;
