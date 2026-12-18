ALTER TABLE payroll_employment_terms
  ADD COLUMN IF NOT EXISTS work_schedule_mode ENUM('shift_plan', 'calendar') NOT NULL DEFAULT 'shift_plan';
