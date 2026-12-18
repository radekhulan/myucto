-- Účtová osnova: doplnění syntetických účtů směrného účtového rozvrhu pro podnikatele
--
-- Šablona MyÚčta (ChartOfAccountsTemplate) neměla 40 syntetik, které směrný rozvrh po
-- novele vyhlášky 500/2002 Sb. (od 2016) doporučuje a které účetní znají z POHODY i
-- Money. Účetní si syntetiku sama založit nemůže (jde jen analytika), takže chyběl
-- např. 417 Rozdíly z přeměn obchodních korporací (FORTOM, Trello #124).
-- Podklad: rozvrh Daňové unie 2016 (ukázka 2026), osnova POHODY (tabulka pOS) a vzorové
-- rozvrhy ucetnicek.cz 2022, MáDáti 2024 a PEF ČZU — doplněny účty, na kterých se
-- zdroje shodují. 254 má význam podle směrného rozvrhu (podíly, C.III.1.), ne starší
-- „směnky k inkasu" POHODY; 197–199 rozlišují materiál, zboží a zvířata jako POHODA. Vědomě vynechány zastaralé mimořádné náklady a
-- výnosy (547, 565, 647, 649, 669) a převodové účty (597, 598, 697, 698), které výkazy
-- po roce 2016 neznají, a čísla, která zdroje vedou s různým obsahem nebo duplikují
-- existující účet (027/087 — oceňovací rozdíl vede šablona na 097/098 jako POHODA;
-- 064 vedle 043; 424 vedle 427; starší 455, 571, 593; podrozvahové 762–792).
--
-- 1) Účty se zakládají ve všech firmách se směrnou osnovou rámce 500 (má 411, nemá 901
--    z osnovy 504). Hodnoty jsou shodné se šablonou, aby nedotčená osnova zůstala
--    nedotčenou (PristineChart500::chartEqualsTemplate). Kód, který firma už má (např.
--    z převodu z POHODY), se nemění.
-- 2) Rozvaha dostává řádky A.II.2.3.–A.II.2.5. (příloha 1 vyhlášky, DPPO ř. 12–14) pro
--    účty 418, 417 a 416.
-- 3) Mapa výkazů pro nové účty, které ji ještě neměly. Opraveno přiřazení 067/068:
--    067 Ostatní zápůjčky a úvěry patří do B.III.6., 068 (podstatný vliv) do B.III.4.
--    Dřív to bylo obráceně a zápůjčky třetím osobám se vykazovaly jako podstatný vliv.
-- 4) 066 v šabloně nese název bez „podstatný vliv" (ten má nyní vlastní 068). Název se
--    mění jen tam, kde je pořád šablonový a účet nemá datovanou definici.
--
-- Daňový dopad: 579 (opravné položky ve finanční činnosti) je daňově neuznatelný jako
-- 559 — opravné položky podle zákona o rezervách se účtují na 558. Ostatní nové účty
-- jsou rozvahové, 643 a 667 jsou výnosy (zdanitelné, mapa VZZ už je má).
--
-- Idempotentní: INSERT IGNORE nad uq_coa_supplier_code / uq_sr_version_code / uq_sam,
-- posun pozic řádků jen při prvním běhu (@fresh), UPDATE jen ze staré hodnoty.

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ── 1) Syntetiky do osnov existujících firem ────────────────────────────────
INSERT IGNORE INTO chart_of_accounts
    (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
SELECT s.id, x.code, x.name, x.account_type, x.normal_side, 1, NULL, 1, x.tax_deductibility
FROM supplier s
JOIN (
    SELECT '016' AS code, 'Povolenky na emise' AS name, 'asset' AS account_type, 'debit' AS normal_side, 'deductible' AS tax_deductibility
    UNION ALL SELECT '017', 'Preferenční limity', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '068', 'Zápůjčky a úvěry — podstatný vliv', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '093', 'Opravná položka k nedokončenému dlouhodobému nehmotnému majetku', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '094', 'Opravná položka k nedokončenému dlouhodobému hmotnému majetku', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '197', 'Opravná položka k poskytnutým zálohám na materiál', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '198', 'Opravná položka k poskytnutým zálohám na zboží', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '199', 'Opravná položka k poskytnutým zálohám na zvířata', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '252', 'Vlastní podíly', 'equity', 'debit', 'deductible'
    UNION ALL SELECT '254', 'Podíly — ovládaná nebo ovládající osoba', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '255', 'Vlastní dluhopisy', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '291', 'Opravná položka ke krátkodobému finančnímu majetku', 'asset', 'credit', 'deductible'
    UNION ALL SELECT '347', 'Ostatní dotace', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '349', 'Vyrovnávací účet pro DPH', 'liability', NULL, 'deductible'
    UNION ALL SELECT '352', 'Pohledávky — podstatný vliv', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '354', 'Pohledávky za společníky při úhradě ztráty', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '358', 'Pohledávky za společníky sdruženými ve společnosti', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '362', 'Závazky — podstatný vliv', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '367', 'Závazky z upsaných nesplacených cenných papírů a vkladů', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '368', 'Závazky ke společníkům sdruženým ve společnosti', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '371', 'Pohledávky z prodeje obchodního závodu', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '372', 'Závazky z koupě obchodního závodu', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '373', 'Pohledávky a závazky z pevných termínových operací', 'asset', NULL, 'deductible'
    UNION ALL SELECT '374', 'Pohledávky z pachtu', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '375', 'Pohledávky z emitovaných dluhopisů', 'asset', 'debit', 'deductible'
    UNION ALL SELECT '376', 'Nakoupené opce', 'asset', NULL, 'deductible'
    UNION ALL SELECT '377', 'Prodané opce', 'asset', NULL, 'deductible'
    UNION ALL SELECT '398', 'Spojovací účet ve společnosti', 'asset', NULL, 'deductible'
    UNION ALL SELECT '416', 'Rozdíly z ocenění při přeměnách obchodních korporací', 'equity', NULL, 'deductible'
    UNION ALL SELECT '417', 'Rozdíly z přeměn obchodních korporací', 'equity', NULL, 'deductible'
    UNION ALL SELECT '418', 'Oceňovací rozdíly z přecenění při přeměnách obchodních korporací', 'equity', NULL, 'deductible'
    UNION ALL SELECT '422', 'Nedělitelný fond', 'equity', 'credit', 'deductible'
    UNION ALL SELECT '452', 'Rezerva na důchody a podobné závazky', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '472', 'Dlouhodobé závazky — podstatný vliv', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '476', 'Dlouhodobé závazky z obchodních vztahů', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '477', 'Dlouhodobé závazky ke společníkům', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '478', 'Dlouhodobé směnky k úhradě', 'liability', 'credit', 'deductible'
    UNION ALL SELECT '579', 'Tvorba a zúčtování opravných položek ve finanční činnosti', 'expense', NULL, 'non_deductible'
    UNION ALL SELECT '643', 'Přijaté dary v provozní oblasti', 'revenue', 'credit', 'deductible'
    UNION ALL SELECT '667', 'Výnosy z derivátových operací', 'revenue', 'credit', 'deductible'
) x
WHERE EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = s.id AND c.account_code = '411')
  AND NOT EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = s.id AND c.account_code = '901');

UPDATE chart_of_accounts c
   SET c.name = 'Zápůjčky a úvěry — ovládaná nebo ovládající osoba'
 WHERE c.account_code = '066'
   AND c.name = 'Zápůjčky a úvěry — ovládaná nebo ovládající osoba, podstatný vliv'
   AND NOT EXISTS (
       SELECT 1 FROM accounting_account_definition_history h
        WHERE h.supplier_id = c.supplier_id AND h.account_id = c.id
   );

-- ── 2) Řádky rozvahy A.II.2.3.–A.II.2.5. ────────────────────────────────────
SET @bs := (
    SELECT id FROM statement_versions
     WHERE statement_type = 'balance_sheet'
       AND version_code = 'vyhl500-2002/2024'
     LIMIT 1
);
SET @is := (
    SELECT id FROM statement_versions
     WHERE statement_type = 'income_statement'
       AND version_code = 'vyhl500-2002/2024'
     LIMIT 1
);

SET @fresh := (
    SELECT COUNT(*) = 0 FROM statement_rows
     WHERE version_id = @bs AND row_code = 'P.A.II.2.3.'
);

SET @p := (SELECT position FROM statement_rows WHERE version_id = @bs AND row_code = 'P.A.II.2.2.');
UPDATE statement_rows SET position = position + 3
 WHERE version_id = @bs AND position > @p AND @fresh = 1;
INSERT IGNORE INTO statement_rows
    (version_id, row_code, parent_row_code, section, label, level, position, row_type, calc_key)
VALUES
(@bs, 'P.A.II.2.3.', 'P.A.II.2.', 'liabilities', 'Oceňovací rozdíly z přecenění při přeměnách obchodních korporací (±)', 4, @p + 1, 'detail', NULL),
(@bs, 'P.A.II.2.4.', 'P.A.II.2.', 'liabilities', 'Rozdíly z přeměn obchodních korporací (±)',                             4, @p + 2, 'detail', NULL),
(@bs, 'P.A.II.2.5.', 'P.A.II.2.', 'liabilities', 'Rozdíly z ocenění při přeměnách obchodních korporací (±)',              4, @p + 3, 'detail', NULL);

-- ── 3) Mapa výkazů ──────────────────────────────────────────────────────────
UPDATE statement_account_map SET row_code = 'B.III.6.'
 WHERE version_id = @bs AND account_prefix = '067' AND row_code = 'B.III.4.';
UPDATE statement_account_map SET row_code = 'B.III.4.'
 WHERE version_id = @bs AND account_prefix = '068' AND row_code = 'B.III.6.';

INSERT IGNORE INTO statement_account_map (version_id, row_code, account_prefix, target, balance_condition, sign) VALUES
(@bs, 'B.I.4.',      '016', 'gross',      'any',    1),
(@bs, 'B.I.4.',      '017', 'gross',      'any',    1),
(@bs, 'B.I.5.2.',    '093', 'correction', 'any',    1),
(@bs, 'C.I.5.',      '197', 'correction', 'any',    1),
(@bs, 'C.I.5.',      '198', 'correction', 'any',    1),
(@bs, 'C.I.5.',      '199', 'correction', 'any',    1),
(@bs, 'C.III.2.',    '291', 'correction', 'any',    1),
(@bs, 'C.II.2.4.3.', '347', 'gross',      'debit',  1),
(@bs, 'P.C.II.8.5.', '347', 'gross',      'credit', 1),
(@bs, 'C.II.2.4.1.', '354', 'gross',      'any',    1),
(@bs, 'P.C.II.8.1.', '368', 'gross',      'any',    1),
(@bs, 'C.II.2.4.6.', '371', 'gross',      'any',    1),
(@bs, 'C.II.2.4.6.', '398', 'gross',      'debit',  1),
(@bs, 'P.C.II.8.7.', '398', 'gross',      'credit', 1),
(@bs, 'P.A.II.2.3.', '418', 'gross',      'any',    1),
(@bs, 'P.A.II.2.4.', '417', 'gross',      'any',    1),
(@bs, 'P.A.II.2.5.', '416', 'gross',      'any',    1),
(@bs, 'P.A.III.2.',  '422', 'gross',      'any',    1),
(@bs, 'P.B.1.',      '452', 'gross',      'any',    1),
(@bs, 'P.C.I.4.',    '476', 'gross',      'any',    1),
(@bs, 'P.C.I.9.1.',  '477', 'gross',      'any',    1);
