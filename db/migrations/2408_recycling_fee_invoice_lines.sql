-- MyÚčto — recyklační příspěvek ze skladové karty na vydané faktuře (issue #533)
--
-- Zákon č. 542/2020 Sb. (§ 73, u pneumatik § 99) ukládá uvádět recyklační příspěvek
-- na daňovém dokladu odděleně od ceny: u položky sazbu za kus (za kg i s hmotností),
-- počet kusů a příspěvek za položku, na konci dokladu souhrn, u cizí měny původní
-- částku v CZK a kurz.
--
-- stock_fee_types:
--   is_recycling_fee     poplatek je recyklační příspěvek, zapíná řádky příspěvku na faktuře;
--                        ostatní poplatky (autorský…) se na fakturu nepropisují jako dřív
--   rate_basis           sazba karty je za kus (piece), nebo za kg hmotnosti karty (kg)
--   collective_category  skupina podle kolektivního systému (elektrozařízení, baterie…)
--
-- invoice_items (řádek příspěvku je běžný řádek dokladu, účtuje se a vstupuje do DPH):
--   fee_type_id          typ poplatku, ze kterého řádek vznikl (NULL = běžný řádek)
--   parent_item_id       řádek zboží, ke kterému příspěvek patří (stejný doklad). Řádky
--                        se ukládají přes DELETE + INSERT, vazbu proto po zápisu přepojí
--                        InvoiceRepository; cizí klíč by mazání řádků dokladu blokoval.
--   fee_rate_basis       snímek základu sazby (piece / kg)
--   fee_weight_kg        hmotnost jednotky zboží v kg (u sazby za kg povinná)
--   fee_rate             sazba příspěvku v původní měně (za kus, nebo za kg)
--   fee_rate_currency    měna sazby z karty (typicky CZK)
--   fee_exchange_rate    kurz, kterým se sazba přepočetla do měny dokladu; NULL = bez přepočtu
--
-- Idempotentní: ADD COLUMN IF NOT EXISTS / ADD INDEX IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE stock_fee_types
  ADD COLUMN IF NOT EXISTS is_recycling_fee TINYINT(1) NOT NULL DEFAULT 0
      COMMENT 'recyklační příspěvek (§ 73 z. 542/2020 Sb.): propisuje se na fakturu samostatným řádkem'
      AFTER vat_rate_id,
  ADD COLUMN IF NOT EXISTS rate_basis ENUM('piece','kg') NOT NULL DEFAULT 'piece'
      COMMENT 'sazba na kartě je za kus, nebo za kg hmotnosti karty'
      AFTER is_recycling_fee,
  ADD COLUMN IF NOT EXISTS collective_category VARCHAR(60) NULL
      COMMENT 'skupina podle kolektivního systému (podklad k hlášení)'
      AFTER rate_basis;

ALTER TABLE invoice_items
  ADD COLUMN IF NOT EXISTS fee_type_id BIGINT UNSIGNED NULL
      COMMENT 'řádek recyklačního příspěvku: typ poplatku (stock_fee_types)',
  ADD COLUMN IF NOT EXISTS parent_item_id BIGINT UNSIGNED NULL
      COMMENT 'řádek zboží téhož dokladu, ke kterému příspěvek patří',
  ADD COLUMN IF NOT EXISTS fee_rate_basis ENUM('piece','kg') NULL
      COMMENT 'snímek základu sazby příspěvku',
  ADD COLUMN IF NOT EXISTS fee_weight_kg DECIMAL(12,4) NULL
      COMMENT 'hmotnost jednotky zboží v kg',
  ADD COLUMN IF NOT EXISTS fee_rate DECIMAL(14,4) NULL
      COMMENT 'sazba příspěvku v původní měně (za kus / za kg)',
  ADD COLUMN IF NOT EXISTS fee_rate_currency CHAR(3) NULL
      COMMENT 'měna sazby příspěvku',
  ADD COLUMN IF NOT EXISTS fee_exchange_rate DECIMAL(18,8) NULL
      COMMENT 'kurz přepočtu sazby do měny dokladu, NULL = bez přepočtu';

ALTER TABLE invoice_items
  ADD INDEX IF NOT EXISTS idx_ii_fee_type (fee_type_id, invoice_id);
