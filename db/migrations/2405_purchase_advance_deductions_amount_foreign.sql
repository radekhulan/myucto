-- MyÚčto — čerpání přijaté zálohy v měně dokladu
--
-- Jednu poskytnutou zálohu může čerpat víc konečných faktur (předplacený kredit čerpaný
-- měsíčními fakturami). Faktura, která zálohu sdílí s jinou, ji nese řádkem čerpání se
-- zdrojem `document` (PurchaseAdvanceLinks). Částka řádku (`amount`) je v Kč, jak ji
-- zaúčtování odečte z účtu zálohy; zbytek zálohy se ale počítá v její měně, proto řádek
-- nese i čerpanou částku v měně dokladu. NULL = řádek bez ní (převod, saldokonto, starší
-- řádky): u korunové zálohy se bere `amount`.
--
-- Idempotentní: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE purchase_advance_deductions
  ADD COLUMN IF NOT EXISTS amount_foreign DECIMAL(15,2) NULL
      COMMENT 'čerpáno v měně zálohy (řádky document), NULL = jen Kč v amount'
      AFTER amount;
