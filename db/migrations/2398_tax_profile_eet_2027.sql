SET NAMES utf8mb4;

-- Zákon č. 180/2026 Sb. (novela ZDP od 1. 1. 2027): přirážka zprošťující povinnosti
-- evidovat tržby se v řádném přiznání doplácí podle § 16ab odst. 4 až 6 ZDP za měsíce
-- přihlášení k přirážce; sleva na evidenci tržeb podle § 35be ZDP náleží jen v prvním
-- zdaňovacím období s povinně evidovanou tržbou. Obojí posoudí účetní.
ALTER TABLE tax_profiles
  ADD COLUMN IF NOT EXISTS eet_surcharge_months TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER ztpp_months,
  ADD COLUMN IF NOT EXISTS sales_evidence_credit TINYINT(1) NOT NULL DEFAULT 0 AFTER eet_surcharge_months;
