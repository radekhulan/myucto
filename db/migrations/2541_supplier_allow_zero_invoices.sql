-- Nulová faktura (volba firmy): zboží zdarma, plnění celé kryté slevou nebo platbou,
-- kterou firma zadává záporným řádkem. 0 = dosavadní chování, bez zálohy musí být
-- částka k úhradě kladná.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS allow_zero_invoices TINYINT(1) NOT NULL DEFAULT 0
      COMMENT 'faktura smí mít nulovou částku k úhradě'
      AFTER allow_refund_invoices;
