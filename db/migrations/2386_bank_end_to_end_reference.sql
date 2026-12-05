ALTER TABLE bank_transactions
    ADD COLUMN IF NOT EXISTS end_to_end_reference VARCHAR(35) NULL;
