ALTER TABLE journal_pair_conversion_runs
    ADD COLUMN IF NOT EXISTS entry_form_change_id BIGINT UNSIGNED NULL AFTER date_to,
    ADD KEY IF NOT EXISTS idx_jpcr_form_change (entry_form_change_id),
    ADD CONSTRAINT fk_jpcr_form_change FOREIGN KEY IF NOT EXISTS (entry_form_change_id)
        REFERENCES accounting_entry_form_history (id) ON DELETE CASCADE;
