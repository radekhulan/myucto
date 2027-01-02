-- Odkud se u majetku ve lhůtě pro úpravu odpočtu (§ 78 a 78a ZDPH) bere nárok v roce úpravy.
--
-- PROČ: majetek s kráceným odpočtem (§ 76) sleduje vypořádací koeficient roku, u poměrného odpočtu
-- (§ 75) a u změny použití rozhoduje skutečné použití, které z dokladů určit nejde. Bez rozlišení
-- by se koeficient použil i tam, kam nepatří.
--
-- Dosavadní řádky zůstávají na koeficientu, chování se jim nemění.
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE vat_deduction_adjustments
  ADD COLUMN IF NOT EXISTS ratio_source ENUM('coefficient','usage') NOT NULL DEFAULT 'coefficient'
    COMMENT 'coefficient = vypořádací koeficient § 76, usage = skutečné použití zadané za rok' AFTER original_ratio_pct;
