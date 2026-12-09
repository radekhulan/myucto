-- Režim zaokrouhlení „Na celé Kč včetně karty" (`whole_czk_card`).
--
-- PROČ: `whole_czk` zaokrouhluje dobírku a převod, platbu kartou ne. Prodejna, která
-- zadává částku do platebního terminálu ručně, chce celé koruny i u karty. Nový režim
-- zaokrouhlí každý způsob úhrady včetně karty (InvoiceRounding::adjustment()). Význam
-- `whole_czk` se nemění, takže firmy, které ho mají, nic nepoznají a uložené doklady
-- zůstávají, jak jsou.
--
-- Rozšiřuje ENUM na dokladu i výchozí volbu firmy (migrace 1900 a 2031). Hodnoty,
-- DEFAULT a komentář sloupce zůstávají.
--
-- Idempotence: MODIFY COLUMN je samo o sobě opakovatelné.

SET NAMES utf8mb4;

ALTER TABLE invoices
  MODIFY COLUMN rounding_mode ENUM('auto', 'none', 'whole_czk', 'whole_czk_card') NOT NULL DEFAULT 'none';

ALTER TABLE supplier
  MODIFY COLUMN default_rounding_mode ENUM('auto', 'none', 'whole_czk', 'whole_czk_card') NOT NULL DEFAULT 'auto'
      COMMENT 'režim zaokrouhlení nové faktury (InvoiceRounding::MODES)';
