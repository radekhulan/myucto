-- MyÚčto — automatický zápočet vydaného dobropisu s fakturou i v podvojném účetnictví.
--
-- V daňové evidenci se dobropis k nezaplacené faktuře započítá při vystavení sám.
-- V podvojném účetnictví to autor v 4facd0f79 záměrně vypnul, protože se tím
-- měnilo výchozí chování. Volba firmy to zapíná, DEFAULT 0 = dnešní chování.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS credit_note_auto_offset TINYINT(1) NOT NULL DEFAULT 0
      COMMENT 'vydaný dobropis k nezaplacené faktuře se při vystavení hned započte i v podvojném účetnictví (v daňové evidenci vždy)';
