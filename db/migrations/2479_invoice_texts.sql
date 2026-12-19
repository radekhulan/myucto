-- Volitelné texty dokladů. Všechny sloupce jsou prázdné nebo vypnuté, takže
-- dosavadní doklady i jejich výstupy zůstávají beze změny.
--
-- 1) supplier.commercial_register_en (#486): anglické znění zápisu v obchodním
--    rejstříku. Tiskne se na dokladech v angličtině, prázdné = české znění
--    z `commercial_register` jako dosud. ISDOC nese dál české znění.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS commercial_register_en VARCHAR(255) NULL DEFAULT NULL AFTER commercial_register;
