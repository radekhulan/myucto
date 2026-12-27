ALTER TABLE payroll_employer_settings
  ADD COLUMN IF NOT EXISTS employee_social_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER health_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS employee_health_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER employee_social_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS partner_social_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER employee_health_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS partner_health_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER partner_social_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS employer_social_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER partner_health_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS employer_health_insurance_credit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER employer_social_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS employer_social_insurance_debit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER employer_health_insurance_credit_account,
  ADD COLUMN IF NOT EXISTS employer_health_insurance_debit_account VARCHAR(16) NOT NULL DEFAULT ''
    AFTER employer_social_insurance_debit_account;
