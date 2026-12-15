ALTER TABLE quick_receipts
  ADD COLUMN IF NOT EXISTS staff_cash_tip DECIMAL(14,2) UNSIGNED NULL
  COMMENT 'Dobrovolné hotovostní spropitné předané přímo obsluze mimo pokladnu';
