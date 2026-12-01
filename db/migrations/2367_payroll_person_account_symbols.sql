ALTER TABLE payroll_person_accounts
    ADD COLUMN IF NOT EXISTS variable_symbol_template VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS specific_symbol_template VARCHAR(80) NULL;
