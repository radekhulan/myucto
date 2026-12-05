-- Kód položky a skrytý sloupec „S DPH" v tabulce položek PDF faktury, dva per-supplier přepínače.
--
-- PROČ: firmy s velkým sortimentem (náhradní díly, spotřební materiál) potřebují
-- u každé položky na faktuře kód zboží, podle kterého ji odběratel dohledá a objedná
-- znovu, a víc položek na stranu.
--   invoice_pdf_show_item_code     = první sloupec „Kód" s kódem položky řádku: kód z importu
--                                    (`invoice_items.seller_item_code`), jinak snímek kódu
--                                    skladové karty (`invoice_items.stock_item_code`).
--   invoice_pdf_hide_item_with_vat = plátce DPH netiskne u řádků celkovou cenu s DPH;
--                                    součty a rekapitulace DPH zůstávají.
--
-- Výchozí 0 = PDF beze změny. Hodnoty se čtou z živého dodavatele (snapshot dokladu
-- je nenese). Po změně se zneplatní PDF konceptů; už vygenerovaná PDF vystavených
-- dokladů zůstávají, dokud se nevytvoří znovu.
--
--   invoice_items.stock_item_code  = kód skladové karty (sku) uložený s řádkem dokladu, aby
--                                    pozdější přejmenování karty nezměnilo vystavený doklad.
--                                    Samostatný sloupec: `seller_item_code` (2216) dál nese jen
--                                    kód z importu, podle něj párují pravidla výnosů a hledání.
--                                    Starší řádky zůstávají NULL, PDF pro ně vezme kód karty.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_pdf_show_item_code TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_monochrome,
  ADD COLUMN IF NOT EXISTS invoice_pdf_hide_item_with_vat TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_monochrome;

ALTER TABLE invoice_items
  ADD COLUMN IF NOT EXISTS stock_item_code VARCHAR(64) NULL DEFAULT NULL AFTER seller_item_code;
