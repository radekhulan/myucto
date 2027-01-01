-- Od kterého termínu Přehled firem hlídá podání a platby daní firmy.
--
-- PROČ: kancelář, která přešla z jiného programu, má starší přiznání podaná tam a v MyÚčtu o nich
-- není doklad. Přehled je pak všechna hlásil jako nepodaná a skutečný rest v nich zanikl.
--
-- NULL = datum nenastavené, hlídá se jen firma, která už z aplikace něco podala.
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS portfolio_watch_from DATE NULL DEFAULT NULL;
