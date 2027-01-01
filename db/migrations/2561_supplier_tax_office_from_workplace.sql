-- Kód územního pracoviště zapsaný v poli finančního úřadu rozdělí do správných polí.
--
-- PROČ: starší nastavení firmy dovolilo do pole úřadu uložit čtyřmístný kód pracoviště (např. 2707).
-- Výkaz s ním neprojde schématem EPO. Kód pracoviště určuje úřad jednoznačně: první dvě číslice
-- jsou kraj a úřad kraje má v EPO číslo 451 až 464.
-- Mění se jen řádek, kde pracoviště chybí nebo je stejné.
-- Idempotence: po opravě je v poli úřadu trojmístný kód, podmínka už neplatí.

SET NAMES utf8mb4;

-- Kód úřadu pro mzdová podání (2700) pracoviště nenese, opraví se jen úřad.
UPDATE supplier
   SET workplace_code = IF(financial_office_code LIKE '%00', workplace_code, financial_office_code),
       financial_office_code = CAST(451 + CAST(LEFT(financial_office_code, 2) AS UNSIGNED) - 20 AS CHAR)
 WHERE financial_office_code REGEXP '^(2[0-9]|3[0-3])[0-9]{2}$'
   AND (workplace_code IS NULL OR workplace_code = '' OR workplace_code = financial_office_code);
