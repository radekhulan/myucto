-- MyÚčto.cz: dodatečné prohlášení k dani pro roční zúčtování (§ 38k odst. 7 ZDP).
--
-- Poplatník může prohlášení k dani učinit ještě do 15. února následujícího roku
-- a plátce k němu přihlédne až při ročním zúčtování. Měsíční evidence prohlášení
-- je po schválení mezd zmrazená, proto se dodatečné prohlášení vede u žádosti
-- o roční zúčtování a schválené mzdy se nemění.

SET NAMES utf8mb4;

ALTER TABLE payroll_annual_settlement_requests
  ADD COLUMN IF NOT EXISTS late_declaration_signed_on DATE NULL
    COMMENT '§ 38k odst. 7: den podpisu dodatečného prohlášení.',
  ADD COLUMN IF NOT EXISTS late_declaration_months_mask CHAR(12) NULL
    COMMENT 'Měsíce, za které dodatečné prohlášení platí (A = ano, N = ne, leden první).',
  ADD COLUMN IF NOT EXISTS late_declaration_evidence_reference VARCHAR(500) NULL
    COMMENT 'Kde je podepsané prohlášení uložené.';

ALTER TABLE payroll_annual_settlement_requests
  DROP CONSTRAINT IF EXISTS chk_payroll_annual_settlement_request_late_months;

ALTER TABLE payroll_annual_settlement_requests
  ADD CONSTRAINT chk_payroll_annual_settlement_request_late_months
    CHECK (late_declaration_months_mask IS NULL
      OR (late_declaration_months_mask REGEXP '^[AN]{12}$' AND late_declaration_months_mask LIKE '%A%'));
