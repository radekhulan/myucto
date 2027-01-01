-- Název firmy vedle loga v hlavičce e-mailů: přepínač firmy i brandingového profilu.
--
-- PROČ: logo často název firmy už obsahuje a hlavička e-mailu ho pak opakuje.
-- Pro PDF existuje `pdf_logo_show_name`, e-mail název vypisoval vždy.
--
-- Výchozí 1 = e-maily beze změny. Nulu šablona uplatní, jen když se logo opravdu
-- zobrazí; bez loga zůstává název vždy.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS email_logo_show_name TINYINT(1) NOT NULL DEFAULT 1 AFTER pdf_logo_show_name;

ALTER TABLE branding_profiles
  ADD COLUMN IF NOT EXISTS email_logo_show_name TINYINT(1) NOT NULL DEFAULT 1 AFTER pdf_logo_show_name;
