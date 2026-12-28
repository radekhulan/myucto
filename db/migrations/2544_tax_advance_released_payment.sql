-- Zálohy na daň a pojistné: platba, jejíž spárování s předpisem uživatel zrušil.
--
-- Platby se párují při každém otevření přiznání, zrušené spárování by se tak hned vrátilo
-- na stejný nebo sousední předpis. Zapamatovaná platba se znovu použije jen po výslovném
-- „Spárovat platby" a jen u předpisu, na který její částka přesně sedí.
-- Není to vazba úhrady: pohyb zůstává volný pro jiné doklady a jde ho smazat.

SET NAMES utf8mb4;

ALTER TABLE tax_advance_schedules
  ADD COLUMN IF NOT EXISTS released_transaction_id BIGINT UNSIGNED NULL
    COMMENT 'pohyb banky, jehož spárování s předpisem uživatel zrušil'
    AFTER matched_transaction_id;

CREATE INDEX IF NOT EXISTS idx_tas_released ON tax_advance_schedules (released_transaction_id);

ALTER TABLE tax_advance_schedules DROP FOREIGN KEY IF EXISTS fk_tas_released_transaction;
ALTER TABLE tax_advance_schedules
  ADD CONSTRAINT fk_tas_released_transaction FOREIGN KEY (released_transaction_id) REFERENCES bank_transactions(id) ON DELETE SET NULL;
