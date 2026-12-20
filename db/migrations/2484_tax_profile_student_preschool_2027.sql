SET NAMES utf8mb4;

-- Zákon č. 180/2026 Sb. (novela ZDP od 1. 1. 2027): sleva na studenta (§ 35ba odst. 1
-- písm. f), § 35bc ZDP, 4 020 Kč ročně, dvanáctina za každý měsíc, na jehož počátku byly
-- podmínky splněny) a sleva za umístění dítěte (§ 35ba odst. 1 písm. g), § 35bd ZDP,
-- výdaje za předškolní zařízení, nejvýše minimální mzda na dítě). Podmínky posoudí účetní.
ALTER TABLE tax_profiles
  ADD COLUMN IF NOT EXISTS student_months TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER sales_evidence_credit;

ALTER TABLE tax_profile_children
  ADD COLUMN IF NOT EXISTS preschool_expenses DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER other_parent_not_claimed_proved;
