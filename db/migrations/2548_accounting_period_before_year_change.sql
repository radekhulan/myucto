-- Období, kterým skončil dosavadní účetní rok (§ 3 odst. 2 ZoÚ). Z hranic to nejde poznat u prvního vedeného období,
-- příznak nastavuje změna účetního roku a ruší její vrácení. Vstup do likvidace druhý nebo poslední den období
-- (§ 17 odst. 2 písm. d) ZoÚ) dává období dlouhé jediný den.
SET NAMES utf8mb4;

ALTER TABLE accounting_periods
  ADD COLUMN IF NOT EXISTS before_year_change TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = období před změnou účetního roku'
    AFTER ends_on;

ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS chk_ap_dates_ordered;
ALTER TABLE accounting_periods ADD CONSTRAINT chk_ap_dates_ordered CHECK (starts_on <= ends_on);
