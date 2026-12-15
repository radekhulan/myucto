-- Daňová evidence nemá účtovou osnovu, rozpis odpočtu a výdaje přijaté faktury
-- proto v ní ukládá alokace bez účtu. Podvojné účetnictví účet dál vyžaduje v aplikaci.
ALTER TABLE purchase_invoice_vat_allocations
  MODIFY COLUMN account_code VARCHAR(10) NULL;
