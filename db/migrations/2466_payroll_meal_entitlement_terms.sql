ALTER TABLE payroll_employment_terms
  ADD COLUMN IF NOT EXISTS meal_entitlement_basis ENUM('shift', 'calendar_day') NULL;

ALTER TABLE payroll_employer_settings
  ADD COLUMN IF NOT EXISTS meal_minimum_work_minutes SMALLINT UNSIGNED NULL,
  ADD CONSTRAINT IF NOT EXISTS chk_payroll_employer_meal_minimum_work_minutes
    CHECK (meal_minimum_work_minutes IS NULL OR meal_minimum_work_minutes BETWEEN 180 AND 1440);

ALTER TABLE payroll_inputs
  ADD INDEX IF NOT EXISTS idx_payroll_input_meal_basis_lock
    (supplier_id, employee_id, benefit_basket, status, period_start);
