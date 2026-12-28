-- Roční pevný kurz platí po celé účetní období (§ 24 odst. 7 ZoÚ), hledá se podle označení období, ne podle kalendářního
-- roku. NULL = platí pro všechny dny. Firma s hospodářským rokem nebo prodlouženým prvním obdobím, která už roční kurzy
-- uložené má, dostane 9999-12-31: nic se jí nemění, dokud v nastavení kurzů nezvolí období, od kterého to má platit.
-- Zaúčtované doklady kurz drží.
SET NAMES utf8mb4;

ALTER TABLE accounting_supplier_settings
  ADD COLUMN IF NOT EXISTS fx_annual_period_from DATE NULL DEFAULT NULL
    COMMENT 'Den, od kterého roční pevný kurz platí po celé účetní období; NULL = vždy, 9999-12-31 = nezvoleno'
    AFTER fx_rate_mode;

UPDATE accounting_supplier_settings s
  JOIN supplier f ON f.id = s.supplier_id
   SET s.fx_annual_period_from = '9999-12-31'
 WHERE s.fx_annual_period_from IS NULL
   AND EXISTS (SELECT 1 FROM accounting_fixed_exchange_rates r WHERE r.supplier_id = s.supplier_id AND r.month = 0)
   AND (f.fiscal_year_start_month <> 1
        OR EXISTS (SELECT 1 FROM accounting_periods p WHERE p.supplier_id = s.supplier_id AND (p.ends_on NOT LIKE '%-12-31' OR YEAR(p.starts_on) <> p.fiscal_year)));
