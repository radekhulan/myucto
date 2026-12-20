-- 2486: Super-snížené a parkovací sazby v číselníku členských států (OSS)
--
-- Migrace 1292 super-snížené sazby (FR 2,1 %, IT a ES 4 %, IE 4,8 %, LU 3 %, CY 3 %)
-- vědomě vynechala, protože pro ně v ENUMu nebyla hodnota. Doklad se správnou sazbou
-- 4 % do Itálie tak dostával varování „neodpovídá žádné sazbě" a typ sazby se z číselníku
-- neodvodil, takže řádek neprošel do podání. Totéž platí pro parkovací sazby LU 14 %
-- a MT 12 %, které v číselníku chyběly úplně.
--
-- ── Nový typ `super_reduced` ────────────────────────────────────────────────────────
-- Unijní kategorie sazby nižší než 5 % (čl. 98 a 110 směrnice 2006/112/ES). Do podání
-- OSS se vykazuje jako snížená: XSD ossei1 zná u `vat_rate_type_code` jen „Z" a „S"
-- ({@see OssXmlExporter::rateTypeCode()}), rozliší ji až procento ve `vat_rate`.
-- `invoice_items.oss_rate_type` i `recurring_invoice_template_items.oss_rate_type` jsou
-- VARCHAR, ENUM je jen tady. MODIFY se stejnou definicí je opakovatelný.
--
-- ── Co se nepřidává ─────────────────────────────────────────────────────────────────
-- * Parkovací sazby BE 12 %, AT 13 %, PT 13 % a IE 13,5 % mají v číselníku stejné procento
--   už pod typem `reduced`/`second_reduced`. Druhý řádek se stejným procentem by učinil typ
--   nejednoznačným (kontrola páruje podle procenta a bere první shodu), a v podání jde obojí
--   jako „S".
-- * Ostrovní sazby GR (4 / 9 / 17 %), Korsika a zámořské departementy FR, Kanárské ostrovy,
--   Madeira a Azory: regionální sazby číselník podle země nerozliší.
-- * Dočasné sazby ES na potraviny 2023–2024 (0 / 2 / 5 / 7,5 %) a nulové sazby obecně.
-- * AT 4,9 % od 1. 7. 2026 zůstává jako `second_reduced` (migrace se změnami 2026), seedovaný
--   řádek se nepřepisuje.
--
-- Pravidla stejná jako 1152/1296: vkládá se přes `WHERE NOT EXISTS` po identitě `uq_osmr`,
-- uzavírá se jen seed (`is_custom = 0`) s otevřenou platností, uživatelský překryv
-- (`valid_to_override`, `disabled_at`) zůstává beze změny.

SET NAMES utf8mb4;

ALTER TABLE `oss_member_state_rates`
  MODIFY `rate_type` ENUM('standard','reduced','second_reduced','super_reduced','parking') NOT NULL;

INSERT INTO `oss_member_state_rates` (`country`, `rate_type`, `rate_percent`, `valid_from`, `valid_to`, `note`)
SELECT * FROM (
    -- Francie (pevnina): 2,1 % léky hrazené pojištěním, tisk, první představení (CGI
    -- čl. 281 quater a 281 octies). Beze změny od spuštění OSS.
    -- Zdroj: https://bofip.impots.gouv.fr/doctrine/BOI-TVA-LIQ-40 (ověřeno 20. 12. 2026)
    SELECT 'FR' AS c, 'super_reduced' AS t, 2.10 AS r, '2021-07-01' AS f, NULL AS u,
           'super-snížená sazba' AS n UNION ALL
    -- Itálie: 4 % základní potraviny, knihy a tisk, zdravotní pomůcky. Od 1. 1. 2027 se
    -- přesouvá do Testo Unico IVA (D.Lgs. 10/2026) beze změny výše.
    -- Zdroje: https://europa.eu/youreurope/business/taxation/vat/vat-rules-rates/index_en.htm
    -- (Evropská komise, stav 13. 7. 2026), https://taxfoundation.org/data/all/eu/value-added-tax-vat-rates-europe/
    -- (Tax Foundation, leden 2026; oba ověřeny 20. 12. 2026)
    SELECT 'IT', 'super_reduced', 4.00, '2021-07-01', NULL, 'super-snížená sazba' UNION ALL
    -- Španělsko (pevnina a Baleáry): 4 % knihy, léky, základní potraviny. U knih a léků
    -- platila nepřetržitě i v době dočasných sazeb na potraviny 2023–2024.
    -- Zdroj: https://sede.agenciatributaria.gob.es/static_files/Sede/Tema/IVA/Novedades/Empresas/2023/Tipos_IVA%20_2023.pdf
    -- (AEAT, ověřeno 20. 12. 2026)
    SELECT 'ES', 'super_reduced', 4.00, '2021-07-01', NULL, 'super-snížená sazba' UNION ALL
    -- Irsko: 4,8 % živá zvířata a koně pro produkci potravin (VATCA 2010, § 46).
    -- Zdroj: https://www.irishstatutebook.ie/2010/en/act/pub/0031/sec0046.html (ověřeno 20. 12. 2026)
    SELECT 'IE', 'super_reduced', 4.80, '2021-07-01', NULL, 'super-snížená sazba (hospodářská zvířata)' UNION ALL
    -- Lucembursko: 3 % beze změny i v roce 2023; parkovací 14 %, v roce 2023 dočasně 13 %
    -- spolu s 16 % a 7 % (zákon z 26. 10. 2022, 1. 1. – 31. 12. 2023), od 1. 1. 2024 zpět
    -- na 17 / 14 / 8.
    -- Zdroje: https://pfi.public.lu/dam-assets/pdf/legislation/tva/loi/loi-tva-2024-01-01.pdf
    -- (konsolidovaný zákon o DPH k 1. 1. 2024, čl. 40: 17 / 14 / 8 / 3 %),
    -- https://pfi.public.lu/dam-assets/pdf/legislation/tva/circulaires/812-1-tva-taux-applicables-partir-01012024.pdf
    -- (oběžník AED k návratu sazeb od 1. 1. 2024),
    -- https://gouvernement.lu/fr/actualites/toutes_actualites/communiques/2022/12-decembre/31-nouveautes-2023.html
    -- (vláda LU, sazby 2023), https://www.deloitte.com/lu/en/services/tax/perspectives/will-the-temporary-decrease-in-Luxembourg-VAT-rates-for-2023-be-extended.html
    -- (Deloitte; vše ověřeno 20. 12. 2026)
    SELECT 'LU', 'super_reduced', 3.00, '2021-07-01', NULL, 'super-snížená sazba' UNION ALL
    SELECT 'LU', 'parking', 14.00, '2021-07-01', '2022-12-31', 'parkovací sazba' UNION ALL
    SELECT 'LU', 'parking', 13.00, '2023-01-01', '2023-12-31', 'parkovací sazba dočasně snížená v roce 2023' UNION ALL
    SELECT 'LU', 'parking', 14.00, '2024-01-01', NULL, 'parkovací sazba' UNION ALL
    SELECT 'LU', 'standard', 16.00, '2023-01-01', '2023-12-31', 'základní sazba dočasně snížená v roce 2023' UNION ALL
    SELECT 'LU', 'reduced', 7.00, '2023-01-01', '2023-12-31', 'snížená sazba dočasně snížená v roce 2023' UNION ALL
    SELECT 'LU', 'standard', 17.00, '2024-01-01', NULL, 'základní sazba po dočasném snížení v roce 2023' UNION ALL
    SELECT 'LU', 'reduced', 8.00, '2024-01-01', NULL, 'snížená sazba po dočasném snížení v roce 2023' UNION ALL
    -- Malta: parkovací 12 % od 1. 1. 2024 (Legal Notice 231/2023): správa a úschova cenných
    -- papírů, úvěrové záruky, pronájem rekreačních plavidel, některé zdravotní služby.
    -- Zdroje: https://kpmg.com/mt/en/insights/2023/10/introduction-of-reduced-vat-rate-on-four-types-of-services-as-from-1-january-2024.html
    -- (KPMG), https://www.deloitte.com/mt/en/services/tax/perspectives/tax-alerts/2023/vat-amendments-introduction-of-a-new-reduced-vat-rate-of-12-percent.html
    -- (Deloitte; oba ověřeny 20. 12. 2026)
    SELECT 'MT', 'parking', 12.00, '2024-01-01', NULL, 'parkovací sazba' UNION ALL
    -- Kypr: 3 % od 21. 7. 2023 (knihy a tisk, pomůcky pro zdravotně postižené, svoz odpadu,
    -- premiéry představení); tyto položky měly do té doby 5 %, ta zůstává pro jiné.
    -- Zdroje: https://www.ey.com/en_gl/technical/tax-alerts/cyprus-introduces-3--vat-rate-and-adds-goods-to-0--vat-list
    -- (EY), https://kpmg.com/cy/en/insights/2023/07/new-vat-rates-as-from-21-july-2023.html
    -- (KPMG; oba ověřeny 20. 12. 2026)
    SELECT 'CY', 'super_reduced', 3.00, '2023-07-21', NULL, 'super-snížená sazba'
) AS seed
WHERE NOT EXISTS (
    SELECT 1 FROM `oss_member_state_rates` x
     WHERE x.country = seed.c AND x.rate_type = seed.t
       AND x.rate_percent = seed.r AND x.valid_from = seed.f
);

-- Lucembursko 2023: seedované 17 % a 8 % platí od spuštění OSS nepřetržitě, ve skutečnosti
-- je v roce 2023 nahradily 16 % a 7 %. Uzavírají se k 31. 12. 2022, na 1. 1. 2024 navazují
-- nové řádky výše.
UPDATE `oss_member_state_rates` SET `valid_to` = '2022-12-31'
 WHERE `country` = 'LU' AND `rate_type` IN ('standard', 'reduced') AND `rate_percent` IN (17.00, 8.00)
   AND `valid_from` = '2021-07-01' AND `is_custom` = 0 AND `valid_to` IS NULL;
