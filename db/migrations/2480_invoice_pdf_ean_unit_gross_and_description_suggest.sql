-- Volitelné sloupce EAN a „Cena/j s DPH" v tabulce položek PDF faktury a našeptávač
-- popisu položky v editoru vystavené faktury, tři per-supplier přepínače (issues #376, #446).
--
-- PROČ: odběratelé (řetězce, velkoobchod) párují dodávky podle EAN přímo z faktury, jiní
-- chtějí u položky vidět jednotkovou cenu včetně DPH. Firmy, které fakturují stále stejné
-- obsáhlé položky, chtějí popis vybrat z dříve použitých místo opisování.
--   invoice_pdf_show_ean                 = sloupec „EAN" (s kódem položky společný sloupec
--                                          „Kód / EAN"): snímek EAN řádku (`invoice_items.stock_item_ean`).
--   invoice_pdf_show_unit_price_with_vat = plátce DPH tiskne za cenou za jednotku sloupec
--                                          „Cena/j s DPH".
--   invoice_item_description_suggest     = editor vystavené faktury nabízí v popisu položky
--                                          dříve použité popisy firmy.
--
-- Výchozí 0 = PDF i editor beze změny. Volby PDF se čtou z živého dodavatele jako
-- ostatní volby vzhledu (2385).
--
--   invoice_items.stock_item_ean = EAN uložený s řádkem dokladu: EAN prodejního balení
--                                  v jednotce řádku, jinak EAN karty. Drží se, dokud se karta
--                                  ani jednotka řádku nezmění, takže pozdější změna EAN na kartě
--                                  vystavený doklad nezmění. Starší řádky zůstávají NULL, PDF
--                                  pro ně vezme dnešní EAN karty.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_pdf_show_ean TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_show_item_code;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_pdf_show_unit_price_with_vat TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_show_ean;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_item_description_suggest TINYINT(1) NOT NULL DEFAULT 0 AFTER tags_enabled;

ALTER TABLE invoice_items
  ADD COLUMN IF NOT EXISTS stock_item_ean VARCHAR(20) NULL DEFAULT NULL AFTER stock_item_code;
