-- Eurový zápočet ostatní položky (OtherItemOffsetService): úhrada nese zápis zápočtu
-- (fx_entry_id) a uvolněnou účetní hodnotu (principal_czk) i bez bankovního pohybu,
-- pokud ji drží rozpad řádku ručního zápisu (journal_allocation_id).
ALTER TABLE other_item_allocations DROP CONSTRAINT IF EXISTS chk_other_item_fx_allocation;

ALTER TABLE other_item_allocations
  ADD CONSTRAINT IF NOT EXISTS chk_other_item_fx_allocation CHECK (
    (fx_entry_id IS NULL AND principal_czk IS NULL)
    OR (fx_entry_id IS NOT NULL AND (bank_transaction_id IS NOT NULL OR journal_allocation_id IS NOT NULL)
        AND principal_czk IS NOT NULL AND principal_czk >= 0)
  );
