-- Průměrný přepočtený počet zaměstnanců za konkrétní účetní období (§ 1d odst. 6 ZoÚ,
-- metodika ČSÚ). Kategorizace účetní jednotky, příloha účetní závěrky a tabulka K
-- přiznání k DPPO čtou údaj daného období; dosavadní accounting_supplier_settings.avg_employees
-- zůstává jako výchozí hodnota pro období bez vlastního údaje. Jedno desetinné místo
-- podle metodiky ČSÚ, do DPPO se zaokrouhluje na celé číslo.
ALTER TABLE accounting_periods
    ADD COLUMN IF NOT EXISTS avg_employees DECIMAL(9,1) NULL DEFAULT NULL
        COMMENT 'průměrný přepočtený počet zaměstnanců za období (metodika ČSÚ); NULL = výchozí z nastavení firmy, případně návrh ze mzdové evidence';

