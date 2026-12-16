ALTER TABLE payroll_employer_policies
  ADD COLUMN IF NOT EXISTS pay_monthly_holiday_at_average TINYINT(1) NOT NULL DEFAULT 0
  AFTER leave_entitlement_weeks,
  ADD CONSTRAINT IF NOT EXISTS chk_payroll_employer_policy_holiday_average
    CHECK (pay_monthly_holiday_at_average IN (0, 1));
