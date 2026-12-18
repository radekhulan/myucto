-- Účtová osnova neziskových organizací (rámec 504): zálohy na zásoby, dlouhodobé
-- dohadné účty pasivní a názvy podle aktuálního vzorového rozvrhu
--
-- Navazuje na 2477 (osnova podnikatelů). Šablona 504 proti vzorovému rozvrhu 2024
-- (vzdelaniprovas.cz, osnovy STAN a SZ z výročních zpráv ÚDH) syntetiky nepostrádala,
-- ale dva řádky rozvahy nešlo naplnit a pět názvů zůstalo z doby před rokem 2016:
--
-- 1) UR.51 Poskytnuté zálohy na zásoby. Šablona vedla zálohy na zásoby na 314
--    s poznámkou „rozděluje se dle účelu", jenže mapa výkazu zná jen 314 → UR.56 a
--    vlastní mapování předepsaný řádek změnit nesmí. Doplněny syntetiky 151 a 152
--    (skupina 15 je ve vzorových rozvrzích, mapa 2081 je na UR.51 už vede).
-- 2) US.19 Dohadné účty pasivní (dlouhodobé, B.II.6.). 389 vede mapa na krátkodobé
--    US.43; dlouhodobou část nese nová analytika 389.900 s vlastním řádkem.
-- 3) Názvy: 941 Rezervy (rozvaha US.12, ne jen zákonné), 556/559 tvorba a použití
--    rezerv / opravných položek (VZZ UT.34), 346/348 nároky na dotace a ostatní
--    zúčtování (rozvaha UR.64/UR.65). Mění se jen tam, kde účet nese pořád název ze
--    šablony a nemá datovanou definici. 367 zůstává „…a podílů" jako řádek US.35.
--
-- Firmy rámce 504 = osnova s 901 a bez 411 (zrcadlo 2477). Daňově beze změny: 151,
-- 152 a 389.900 jsou rozvahové, posouzení daně neziskovky řídí činnost a tituly
-- řádků, ne účet.
--
-- Idempotentní: INSERT IGNORE nad uq_coa_supplier_code / uq_sam, UPDATE jen ze staré
-- hodnoty.

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

-- ── 1) Syntetiky 151, 152 ───────────────────────────────────────────────────
INSERT IGNORE INTO chart_of_accounts
    (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
SELECT s.id, x.code, x.name, 'asset', 'debit', 1, NULL, 1, 'deductible'
FROM supplier s
JOIN (
    SELECT '151' AS code, 'Poskytnuté zálohy na materiál' AS name
    UNION ALL SELECT '152', 'Poskytnuté zálohy na zboží'
) x
WHERE EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = s.id AND c.account_code = '901')
  AND NOT EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = s.id AND c.account_code = '411');

-- ── 2) Analytika 389.900 ────────────────────────────────────────────────────
INSERT IGNORE INTO chart_of_accounts
    (supplier_id, account_code, name, account_type, normal_side, is_synthetic, parent_id, is_active, tax_deductibility)
SELECT p.supplier_id, '389.900', 'Dlouhodobé dohadné účty pasivní', 'liability', 'credit', 0, p.id, 1, 'deductible'
FROM chart_of_accounts p
WHERE p.account_code = '389'
  AND EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = p.supplier_id AND c.account_code = '901')
  AND NOT EXISTS (SELECT 1 FROM chart_of_accounts c WHERE c.supplier_id = p.supplier_id AND c.account_code = '411');

SET @bs504 := (
    SELECT id FROM statement_versions
     WHERE statement_type = 'balance_sheet'
       AND framework = 'cz_504'
       AND version_code = 'vyhl504-2002/2016'
     LIMIT 1
);

INSERT IGNORE INTO statement_account_map (version_id, row_code, account_prefix, target, balance_condition, sign) VALUES
(@bs504, 'UR.51', '151',     'gross', 'any', 1),
(@bs504, 'UR.51', '152',     'gross', 'any', 1),
(@bs504, 'US.19', '389.900', 'gross', 'any', -1);

-- ── 3) Názvy podle aktuálního rozvrhu ───────────────────────────────────────
UPDATE chart_of_accounts c
  JOIN (
    SELECT '941' AS code, 'Zákonné rezervy' AS old_name, 'Rezervy' AS new_name
    UNION ALL SELECT '556', 'Tvorba a použití zákonných rezerv', 'Tvorba a použití rezerv'
    UNION ALL SELECT '559', 'Tvorba a použití zákonných opravných položek', 'Tvorba a použití opravných položek'
    UNION ALL SELECT '346', 'Zúčtování se státním rozpočtem', 'Nároky na dotace a ostatní zúčtování se státním rozpočtem'
    UNION ALL SELECT '348', 'Zúčtování s rozpočtem orgánů územních samosprávných celků',
                     'Nároky na dotace a ostatní zúčtování s rozpočtem orgánů územních samosprávných celků'
  ) x ON x.code = c.account_code AND x.old_name = c.name
   SET c.name = x.new_name
 WHERE NOT EXISTS (
       SELECT 1 FROM accounting_account_definition_history h
        WHERE h.supplier_id = c.supplier_id AND h.account_id = c.id
   );
