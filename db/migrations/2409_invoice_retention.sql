-- MyÚčto — pozastávka na vystavené faktuře
--
-- Odběratel zadrží část ceny (typicky 5–10 % u stavebních zakázek) do dokončení díla
-- nebo do dne sjednaného ve smlouvě. Pozastávka NEMĚNÍ základ daně, DPH, součty dokladu
-- ani evidenci DPH. Je to jen rozdělení pohledávky na dvě splatnosti:
--   „k úhradě nyní" = amount_to_pay − retention_amount, splatné k due_date,
--   pozastávka      = retention_amount, splatná k retention_due_date (NULL = do dokončení
--                     díla / dle smlouvy, tedy bez automatické splatnosti).
-- Úhrady kryjí nejdřív část „nyní", pozastávku až nakonec. Pravidla drží
-- InvoiceRetention (PHP) a RetentionSql (SQL).
--
-- invoices:
--   retention_mode      'percent' = procento z celkové částky dokladu, 'amount' = pevná
--                       částka; NULL = bez pozastávky
--   retention_percent   zadané procento (jen u režimu percent)
--   retention_amount    výsledná částka v měně dokladu, zaokrouhlená na 2 desetinná místa;
--                       0 = bez pozastávky (NOT NULL, ať se výraz v dotazech na
--                       pohledávky obejde bez COALESCE)
--   retention_due_date  splatnost pozastávky; NULL = do dokončení díla / dle smlouvy
--   retention_note      volitelná poznámka (např. odkaz na článek smlouvy)
--
-- Index (supplier_id, retention_amount) slouží filtru „otevřené pozastávky" v seznamu.
--
-- Idempotentní: ADD COLUMN IF NOT EXISTS / ADD INDEX IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS retention_mode ENUM('percent','amount') NULL DEFAULT NULL AFTER amount_to_pay,
  ADD COLUMN IF NOT EXISTS retention_percent DECIMAL(5,2) NULL DEFAULT NULL AFTER retention_mode,
  ADD COLUMN IF NOT EXISTS retention_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER retention_percent,
  ADD COLUMN IF NOT EXISTS retention_due_date DATE NULL DEFAULT NULL AFTER retention_amount,
  ADD COLUMN IF NOT EXISTS retention_note VARCHAR(255) NULL DEFAULT NULL AFTER retention_due_date,
  ADD INDEX IF NOT EXISTS idx_inv_supplier_retention (supplier_id, retention_amount);
