ALTER TABLE other_item_allocations
  ADD COLUMN IF NOT EXISTS fx_entry_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS principal_czk DECIMAL(15,2) NULL,
  ADD COLUMN IF NOT EXISTS unique_bank_transaction_id BIGINT UNSIGNED
    AS (CASE WHEN fx_entry_id IS NULL OR reversed_on IS NULL THEN bank_transaction_id END) VIRTUAL,
  ADD UNIQUE INDEX IF NOT EXISTS uq_other_item_current_bank (other_item_id, unique_bank_transaction_id),
  ADD UNIQUE INDEX IF NOT EXISTS uq_other_item_fx_entry (fx_entry_id),
  ADD INDEX IF NOT EXISTS idx_other_item_allocations_history (supplier_id, other_item_id, payment_on);

ALTER TABLE other_item_allocations DROP INDEX IF EXISTS uq_other_item_bank;

ALTER TABLE other_item_allocations
  ADD CONSTRAINT fk_other_item_fx_entry FOREIGN KEY IF NOT EXISTS (fx_entry_id)
    REFERENCES journal_entries(id) ON DELETE RESTRICT,
  ADD CONSTRAINT IF NOT EXISTS chk_other_item_fx_allocation CHECK (
    (fx_entry_id IS NULL AND principal_czk IS NULL)
    OR (fx_entry_id IS NOT NULL AND bank_transaction_id IS NOT NULL AND principal_czk IS NOT NULL AND principal_czk >= 0)
  );

CREATE TABLE IF NOT EXISTS other_item_fx_revaluations (
    supplier_id INT UNSIGNED NOT NULL,
    other_item_id BIGINT UNSIGNED NOT NULL,
    journal_entry_id BIGINT UNSIGNED NOT NULL,
    journal_line_id BIGINT UNSIGNED NOT NULL,
    basis_foreign DECIMAL(14,2) NOT NULL,
    delta_czk DECIMAL(15,2) NOT NULL,
    PRIMARY KEY (journal_line_id),
    KEY idx_other_item_fx_history (supplier_id, other_item_id, journal_entry_id),
    KEY idx_other_item_fx_journal_entry (journal_entry_id),
    CONSTRAINT fk_other_item_fx_item FOREIGN KEY (other_item_id, supplier_id)
        REFERENCES other_items (id, supplier_id) ON DELETE CASCADE,
    CONSTRAINT fk_other_item_fx_reval_entry FOREIGN KEY (journal_entry_id)
        REFERENCES journal_entries (id) ON DELETE CASCADE,
    CONSTRAINT fk_other_item_fx_reval_line FOREIGN KEY (journal_line_id)
        REFERENCES journal_entry_lines (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
