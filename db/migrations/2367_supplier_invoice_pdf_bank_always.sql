-- Bankovní spojení na všech dokladech: per-supplier přepínač pro PDF faktury.
--
-- PROČ: část firem chce mít bankovní spojení na každém dokladu jako údaj firmy,
-- bez ohledu na formu úhrady (hotově, kartou, již uhrazeno). Dosud ho PDF tisklo jen
-- u převodu k úhradě. Zapnutá volba ho vytiskne u každé formy úhrady v údajích dokladu
-- pod řádkem Úhrada (panel převodu k úhradě pak nese jen QR a VS), s volbou
-- invoice_pdf_bank_in_footer v patičce každé strany.
-- Účet je u plateb bez převodu, uhrazených faktur a vratek informativní.
-- Pokyny k úhradě a stav zaplacení zůstávají v platebním panelu.
--
-- Výchozí 0 = PDF beze změny. Hodnota se čte z živého dodavatele (snapshot dokladu
-- ji nenese). Po změně se zneplatní PDF konceptů; už vygenerovaná PDF vystavených
-- dokladů zůstávají, dokud se nevytvoří znovu.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_pdf_bank_always TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_bank_in_footer;
