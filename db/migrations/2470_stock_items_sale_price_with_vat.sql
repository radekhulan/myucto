-- Prodejní cena skladové karty zadaná včetně DPH. Firma, která prodává za ceny
-- s DPH, potřebuje, aby zadaná cena (např. 149,90 Kč) prošla na doklad s cenami
-- včetně DPH beze změny. Cena bez DPH na šest míst (149,90 / 1,21 = 123,884298)
-- zpět dává 149,900001, proto se zadaná cena s DPH ukládá jako zdroj pravdy.
-- NULL = zadaná je cena bez DPH (dosavadní chování všech existujících karet).
-- sale_price_without_vat se dál plní dopočtem a čtou ji všechna ostatní místa.

ALTER TABLE stock_items
  ADD COLUMN IF NOT EXISTS sale_price_with_vat DECIMAL(16,6) NULL DEFAULT NULL
    COMMENT 'prodejní cena zadaná s DPH (zdroj pravdy); NULL = zadaná bez DPH'
    AFTER sale_price_without_vat;
