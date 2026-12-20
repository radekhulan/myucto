-- 2484: Změny sazeb DPH členských států v letech 2025–2027 (číselník OSS)
--
-- Seed migrace 1152 je ke stavu 1. 1. 2026 a od té doby několik států sazby změnilo.
-- Bez dotažení dostane doklad se správnou novou sazbou varování „neodpovídá" a doklad
-- se zrušenou sazbou projde bez povšimnutí (a odvodí se z něj typ sazby do podání).
--
-- ── Pravidla stejná jako u 1152/1292/1296 ───────────────────────────────────────────
-- Seedovaný řádek se nepřepisuje: nahrazená sazba se jen UZAVŘE (`valid_to`) a nová
-- přibude jako další řádek s pozdějším `valid_from`. UPDATE sahá výhradně na seed
-- (`is_custom = 0`) s dosud otevřenou platností; uživatelské zkrácení
-- (`valid_to_override`) má přednost dál, protože efektivní konec je
-- COALESCE(valid_to_override, valid_to). Vlastní řádek se stejnou identitou
-- (country, rate_type, rate_percent, valid_from) zablokuje vložení seedu přes
-- `WHERE NOT EXISTS`, takže zůstane jen uživatelova verze.
--
-- ── Mapování na čtyři typy číselníku ────────────────────────────────────────────────
-- Do podání jde jen „základní / snížená" (`OssXmlExporter::rateTypeCode()`), typ u snížených
-- sazeb tedy nese jen „není základní". Sazba, která nahrazuje existující, přebírá její typ
-- (LT 12 % místo 9 %, FI 13,5 % místo 14 %). Sazba, která přibývá vedle stávajících,
-- dostává `second_reduced` jako ostatní dodatečné snížené sazby z migrace 1292, i když už
-- jeden `second_reduced` řádek stát má (AT 13 % a 4,9 %): kontrola páruje podle procenta,
-- typ se z nalezeného řádku jen přebírá. `parking` se nepoužívá, to je unijní kategorie
-- pro sazby od 12 % zachované z doby před rokem 1991.
--
-- Nulové sazby (AT 0 % menstruační potřeby od 2026, CY, HU léky na předpis od 9/2026)
-- číselník nevede u žádného státu, tady se proto také nepřidávají. Změny okruhu zboží
-- a služeb v rámci existujících procent (BE ubytování 6 → 12 %, NL ubytování 9 → 21 %,
-- SE potraviny 12 → 6 %, IE restaurace 13,5 → 9 %, SK vybrané potraviny 19 → 23 %,
-- DE restaurace 7 %) číselník nemění, protože procenta v něm už jsou.

SET NAMES utf8mb4;

INSERT INTO `oss_member_state_rates` (`country`, `rate_type`, `rate_percent`, `valid_from`, `note`)
SELECT * FROM (
    -- Finsko: snížená sazba 14 % klesla na 13,5 % od 1. 1. 2026 (potraviny, restaurace,
    -- léky, osobní doprava, ubytování; od 2026 i veřejnoprávní vysílání z 10 %).
    -- Zdroj: https://vero.fi/yritykset-ja-yhteisot/verot-ja-maksut/arvonlisaverotus/arvonlisaveroprosentit/
    -- (Verohallinto, ověřeno 20. 12. 2026)
    SELECT 'FI' AS c, 'reduced' AS t, 13.50 AS r, '2026-01-01' AS f,
           'snížená sazba 13,5 % místo 14 % od 1. 1. 2026' AS n UNION ALL
    -- Litva: zákon XV-287 zrušil 9 % k 1. 1. 2026; ubytování, osobní doprava a kultura
    -- přešly na 12 %, knihy na 5 %, teplo a palivové dřevo na 21 %.
    -- Zdroje: https://finmin.lrv.lt/en/news/amendments-to-tax-laws-adopted-by-the-seimas
    -- (Ministerstvo financí LR), https://sc.bns.lt/view/item/seimas-approves-changes-in-reduced-vat-rates-509552
    -- (BNS, 17. 6. 2025), https://taxsummaries.pwc.com/lithuania/corporate/other-taxes
    -- (PwC; vše ověřeno 20. 12. 2026)
    SELECT 'LT', 'reduced', 12.00, '2026-01-01',
           'snížená sazba 12 % místo zrušených 9 % od 1. 1. 2026' UNION ALL
    -- Estonsko: ubytování (i se snídaní) 13 % místo 9 % od 1. 1. 2025; 9 % zůstává pro
    -- knihy, tisk a léky. Základní sazba 24 % od 1. 7. 2025 platí trvale (vede ji 1152).
    -- Zdroj: https://emta.ee/ariklient/maksud-ja-tasumine/kaibemaks/kaibemaksumaarad-ja-maksuvaba-kaive/kaibemaksumaaraga-13-maksustatav-kaive
    -- (Maksu- ja Tolliamet, ověřeno 20. 12. 2026)
    SELECT 'EE', 'second_reduced', 13.00, '2025-01-01',
           'snížená sazba 13 % pro ubytování od 1. 1. 2025' UNION ALL
    -- Rakousko: nová sazba 4,9 % na základní potraviny (§ 10 odst. 1a a příloha 3 UStG)
    -- pro plnění po 30. 6. 2026, bez časového omezení; 10 % a 13 % zůstávají.
    -- Zdroje: https://ris.bka.gv.at/Dokumente/BgblAuth/BGBLA_2026_I_37/BGBLA_2026_I_37.pdf
    -- (BGBl. I Nr. 37/2026), https://www.usp.gv.at/aktuelles/newsliste/neuer_ustsatz.html
    -- (USP, oba ověřeny 20. 12. 2026)
    SELECT 'AT', 'second_reduced', 4.90, '2026-07-01',
           'snížená sazba 4,9 % pro základní potraviny od 1. 7. 2026'
) AS seed
WHERE NOT EXISTS (
    SELECT 1 FROM `oss_member_state_rates` x
     WHERE x.country = seed.c AND x.rate_type = seed.t
       AND x.rate_percent = seed.r AND x.valid_from = seed.f
);

-- Uzavření nahrazených seedovaných sazeb, jinak by k datu plnění v roce 2026 platila
-- stará i nová a kontrola by tiše přijala i tu zrušenou.
UPDATE `oss_member_state_rates` SET `valid_to` = '2025-12-31'
 WHERE `country` = 'FI' AND `rate_type` = 'reduced' AND `rate_percent` = 14.00
   AND `valid_from` = '2021-07-01' AND `is_custom` = 0 AND `valid_to` IS NULL;
UPDATE `oss_member_state_rates` SET `valid_to` = '2025-12-31'
 WHERE `country` = 'LT' AND `rate_type` = 'reduced' AND `rate_percent` = 9.00
   AND `valid_from` = '2021-07-01' AND `is_custom` = 0 AND `valid_to` IS NULL;
