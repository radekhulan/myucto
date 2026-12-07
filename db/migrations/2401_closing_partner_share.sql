-- 2401: Krok uzávěrky „Převod podílu na výsledku hospodaření společníkům"
--
-- Veřejná obchodní společnost a komanditní společnost (vůči komplementářům) při uzavírání
-- účetních knih zaúčtují nárok společníků na podíl na výsledku hospodaření na účet skupiny 59
-- proti závazkům ke společníkům (skupina 36), u ztráty proti pohledávkám za společníky
-- (skupina 35) (ČÚS 002 bod 2.2.4 a 2.2.5, ČÚS 017 body 3.8.3, 3.9.2 a 3.11.4). Výkazy
-- položku už mají (VZZ M. / účelové K., rozvaha C.II.8.1 a C.II.2.4.1), chyběl krok průvodce.
--
-- POZOR (vzor 1153/2331): `journal_entries` je system-versioned, ALTER historie vyžaduje
-- přepínač níž. MODIFY nesmí vynechat žádnou existující hodnotu ENUM, nová se přidává na konec.

SET NAMES utf8mb4;

ALTER TABLE accounting_closing_steps
  MODIFY COLUMN step_key
  ENUM('precheck','depreciation','fx_revaluation','estimates','deferrals',
       'provisions','income_tax','stock','close_books','open_next','deferred_tax','partner_share') NOT NULL;

SET @@system_versioning_alter_history = KEEP;

ALTER TABLE journal_entries MODIFY source_type ENUM('invoice','purchase_invoice','bank','cash','asset','manual','closing','opening','depreciation','asset_disposal','fx_revaluation','stock','provision','income_tax','profit_distribution','offset','small_asset_accrual','prepaid_expense_accrual','settlement','deferred_tax','payroll','vat_clearing','payroll_payment','gopay','card_settlement','card_writeoff','other_item','payroll_accident_insurance','payroll_travel','deferred_revenue_accrual','unit_charge','unit_payment','unit_payment_revision','property_service_settlement','property_service_lifecycle','property_funding','nonprofit_capital','nonprofit_membership','accrual_release','accrual_termination','partner_share') NOT NULL DEFAULT 'manual';

-- Kontace: zisk = nárok společníků (MD 596 / D 364 Závazky ke společníkům při rozdělování
-- zisku), ztráta = povinnost společníků ji uhradit (MD 355 Pohledávky za společníky / D 596).
INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, 'partner_share.profit', 'Převod podílu na zisku společníkům (596/364)', '596', '364', 0, 1
WHERE NOT EXISTS (SELECT 1 FROM posting_rules WHERE supplier_id IS NULL AND rule_key = 'partner_share.profit');

INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, 'partner_share.loss', 'Převod podílu na ztrátě společníkům (355/596)', '355', '596', 0, 1
WHERE NOT EXISTS (SELECT 1 FROM posting_rules WHERE supplier_id IS NULL AND rule_key = 'partner_share.loss');
