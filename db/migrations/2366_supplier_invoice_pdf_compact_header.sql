-- Kompaktní hlavička: per-supplier přepínač vzhledu hlavičky PDF faktury.
--
-- PROČ: dnešní hlavička (logo nebo název firmy, typ a číslo dokladu, bloky Dodavatel
-- a Odběratel, údaje dokladu) zabírá zhruba polovinu první strany A4 a bez loga tiskne
-- název firmy dvakrát. Faktury s mnoha položkami pak mají zbytečně víc stran. Zapnutá
-- volba dá označení a číslo dokladu na jeden řádek, název firmy jen do bloku Dodavatel
-- a zmenší písmo a mezery stran i údajů dokladu. Hlavička tak zabere zhruba čtvrtinu strany.
--
-- Výchozí 0 = PDF beze změny. Hodnota se čte z živého dodavatele (snapshot dokladu
-- ji nenese). Po změně se zneplatní PDF konceptů; už vygenerovaná PDF vystavených
-- dokladů zůstávají, dokud se nevytvoří znovu.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS invoice_pdf_compact_header TINYINT(1) NOT NULL DEFAULT 0 AFTER invoice_pdf_monochrome;
