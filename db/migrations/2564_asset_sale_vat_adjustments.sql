-- Jednorázová úprava odpočtu DPH při prodeji dlouhodobého majetku (§ 78d a § 78da ZDPH, ř. 60).
--
-- PROČ: prodej ve lhůtě 5/10 let mění nárok na odpočet na 0 % (osvobozené plnění) nebo 100 %
-- (zdanitelné plnění) za všechny zbývající roky lhůty. Přiznání úpravu nepočítalo.
--
-- Řádek = jeden samostatný dlouhodobý majetek prodané karty: pořízení, technické zhodnocení
-- (§ 78 odst. 5) nebo významná oprava nemovité věci (§ 78da). Částku počítá server při uložení.
-- Řádek s nulovou daní na vstupu znamená potvrzení, že úprava není potřeba.
-- Platí jen do vrácení vyřazení, to řádky smaže.
--
-- Idempotence: CREATE TABLE IF NOT EXISTS.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS asset_sale_vat_adjustments (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id        INT UNSIGNED NOT NULL,
  asset_id           BIGINT UNSIGNED NOT NULL,
  kind               ENUM('asset','improvement','repair') NOT NULL,
  label              VARCHAR(190) NOT NULL,
  acquired_on        DATE NOT NULL COMMENT 'pořízení nebo dokončení, od jeho roku běží lhůta',
  period_years       TINYINT UNSIGNED NOT NULL,
  input_vat          DECIMAL(14,2) NOT NULL COMMENT 'daň na vstupu v Kč',
  original_ratio_pct TINYINT UNSIGNED NOT NULL COMMENT 'původní nárok na odpočet v %',
  supply_ratio_pct   TINYINT UNSIGNED NOT NULL COMMENT '100 zdanitelné, 0 osvobozené bez nároku',
  amount             DECIMAL(14,2) NOT NULL COMMENT 'úprava odpočtu, kladná i záporná',
  created_by         BIGINT UNSIGNED NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_asva_supplier_asset (supplier_id, asset_id),
  CONSTRAINT fk_asva_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_asva_asset FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
  CONSTRAINT chk_asva_period CHECK (period_years IN (5, 10)),
  CONSTRAINT chk_asva_original CHECK (original_ratio_pct BETWEEN 0 AND 100),
  CONSTRAINT chk_asva_supply CHECK (supply_ratio_pct IN (0, 100))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
