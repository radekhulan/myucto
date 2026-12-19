-- Volitelné texty dokladů. Všechny sloupce jsou prázdné nebo vypnuté, takže
-- dosavadní doklady i jejich výstupy zůstávají beze změny.
--
-- 1) supplier.commercial_register_en (#486): anglické znění zápisu v obchodním
--    rejstříku. Tiskne se na dokladech v angličtině, prázdné = české znění
--    z `commercial_register` jako dosud. ISDOC nese dál české znění.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS commercial_register_en VARCHAR(255) NULL DEFAULT NULL AFTER commercial_register;

-- 2) invoices.invoice_description a recurring_invoice_templates.invoice_description (#522):
--    krátký popis faktury pro přehled. V seznamu faktur se ukazuje pod odběratelem
--    místo zakázky, na PDF ani do ISDOC nejde. Šablona pravidelné fakturace ho nese
--    s placeholdery období, faktura dostane vyhodnocený text.

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS invoice_description VARCHAR(255) NULL DEFAULT NULL;

ALTER TABLE recurring_invoice_templates
  ADD COLUMN IF NOT EXISTS invoice_description VARCHAR(255) NULL DEFAULT NULL;

-- 3) supplier.invoice_internal_note_enabled a invoices.internal_note (#389): interní
--    poznámka vydané faktury jako volitelná funkce firmy (výchozí vypnuto). Netiskne
--    se na PDF, nejde do e-mailu, veřejné web faktury, účtenky ani ISDOC.

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_internal_note_enabled TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS internal_note TEXT NULL DEFAULT NULL;
