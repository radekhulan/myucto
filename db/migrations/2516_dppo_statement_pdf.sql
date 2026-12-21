ALTER TABLE income_tax_returns
  ADD COLUMN IF NOT EXISTS statement_pdf MEDIUMBLOB NULL;
