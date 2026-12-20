SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS stock_accounting_methods (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  method ENUM('A','B') NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stock_method_date (supplier_id, starts_on),
  CONSTRAINT fk_stock_method_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE stock_documents
  ADD COLUMN IF NOT EXISTS accounting_purpose VARCHAR(32) NULL,
  ADD COLUMN IF NOT EXISTS accounting_revision INT UNSIGNED NOT NULL DEFAULT 0;

SET @@system_versioning_alter_history = KEEP;
ALTER TABLE journal_entries MODIFY source_type ENUM('invoice','purchase_invoice','bank','cash','asset','manual','closing','opening','depreciation','asset_disposal','fx_revaluation','stock','provision','income_tax','profit_distribution','offset','small_asset_accrual','prepaid_expense_accrual','settlement','deferred_tax','payroll','vat_clearing','payroll_payment','gopay','card_settlement','card_writeoff','other_item','payroll_accident_insurance','payroll_travel','deferred_revenue_accrual','unit_charge','unit_payment','unit_payment_revision','property_service_settlement','property_service_lifecycle','property_funding','nonprofit_capital','nonprofit_membership','accrual_release','accrual_termination','partner_share','stock_adjustment') NOT NULL DEFAULT 'manual';

CREATE TABLE IF NOT EXISTS stock_accounting_adjustments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  document_id BIGINT UNSIGNED NOT NULL,
  revision INT UNSIGNED NOT NULL,
  journal_entry_id BIGINT UNSIGNED NULL,
  old_amount DECIMAL(17,2) NOT NULL,
  new_amount DECIMAL(17,2) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stock_adjustment_revision (supplier_id, document_id, revision),
  UNIQUE KEY uq_stock_adjustment_entry (journal_entry_id),
  CONSTRAINT fk_stock_adjustment_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_stock_adjustment_document FOREIGN KEY (document_id) REFERENCES stock_documents(id) ON DELETE CASCADE,
  CONSTRAINT fk_stock_adjustment_entry FOREIGN KEY (journal_entry_id) REFERENCES journal_entries(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, s.rule_key, s.description, s.debit_account_code, s.credit_account_code, 0, 1
FROM (
  SELECT 'stock.a.receipt.goods' AS rule_key, 'Způsob A - Příjem, zboží' AS description, '132' AS debit_account_code, '131' AS credit_account_code
  UNION ALL SELECT 'stock.a.receipt.material' AS rule_key, 'Způsob A - Příjem, materiál' AS description, '112' AS debit_account_code, '111' AS credit_account_code
  UNION ALL SELECT 'stock.a.receipt.product' AS rule_key, 'Způsob A - Příjem, výrobky' AS description, '123' AS debit_account_code, '583' AS credit_account_code
  UNION ALL SELECT 'stock.a.sale.goods' AS rule_key, 'Způsob A - Prodej, zboží' AS description, '504' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.sale.material' AS rule_key, 'Způsob A - Prodej, materiál' AS description, '542' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.sale.product' AS rule_key, 'Způsob A - Prodej, výrobky' AS description, '583' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.consumption.goods' AS rule_key, 'Způsob A - Spotřeba, zboží' AS description, '501' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.consumption.material' AS rule_key, 'Způsob A - Spotřeba, materiál' AS description, '501' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.consumption.product' AS rule_key, 'Způsob A - Spotřeba, výrobky' AS description, '583' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.supplier_return.goods' AS rule_key, 'Způsob A - Vrácení dodavateli, zboží' AS description, '131' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.supplier_return.material' AS rule_key, 'Způsob A - Vrácení dodavateli, materiál' AS description, '111' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.shortage.goods' AS rule_key, 'Způsob A - Manko, zboží' AS description, '549' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.shortage.material' AS rule_key, 'Způsob A - Manko, materiál' AS description, '549' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.shortage.product' AS rule_key, 'Způsob A - Manko, výrobky' AS description, '549' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.damage.goods' AS rule_key, 'Způsob A - Škoda, zboží' AS description, '549' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.damage.material' AS rule_key, 'Způsob A - Škoda, materiál' AS description, '549' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.damage.product' AS rule_key, 'Způsob A - Škoda, výrobky' AS description, '549' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.normal_loss.goods' AS rule_key, 'Způsob A - Normovaný úbytek, zboží' AS description, '504' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.normal_loss.material' AS rule_key, 'Způsob A - Normovaný úbytek, materiál' AS description, '501' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.normal_loss.product' AS rule_key, 'Způsob A - Normovaný úbytek, výrobky' AS description, '583' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.donation.goods' AS rule_key, 'Způsob A - Dar, zboží' AS description, '543' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.donation.material' AS rule_key, 'Způsob A - Dar, materiál' AS description, '543' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.donation.product' AS rule_key, 'Způsob A - Dar, výrobky' AS description, '543' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.disposal.goods' AS rule_key, 'Způsob A - Likvidace, zboží' AS description, '548' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.disposal.material' AS rule_key, 'Způsob A - Likvidace, materiál' AS description, '548' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.disposal.product' AS rule_key, 'Způsob A - Likvidace, výrobky' AS description, '548' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.surplus.goods' AS rule_key, 'Způsob A - Přebytek, zboží' AS description, '132' AS debit_account_code, '648' AS credit_account_code
  UNION ALL SELECT 'stock.a.surplus.material' AS rule_key, 'Způsob A - Přebytek, materiál' AS description, '112' AS debit_account_code, '648' AS credit_account_code
  UNION ALL SELECT 'stock.a.surplus.product' AS rule_key, 'Způsob A - Přebytek, výrobky' AS description, '123' AS debit_account_code, '583' AS credit_account_code
  UNION ALL SELECT 'stock.a.customer_return.goods' AS rule_key, 'Způsob A - Vratka od zákazníka, zboží' AS description, '132' AS debit_account_code, '504' AS credit_account_code
  UNION ALL SELECT 'stock.a.customer_return.material' AS rule_key, 'Způsob A - Vratka od zákazníka, materiál' AS description, '112' AS debit_account_code, '542' AS credit_account_code
  UNION ALL SELECT 'stock.a.customer_return.product' AS rule_key, 'Způsob A - Vratka od zákazníka, výrobky' AS description, '123' AS debit_account_code, '583' AS credit_account_code
  UNION ALL SELECT 'stock.a.assembly_issue.goods' AS rule_key, 'Způsob A - Kompletace, výdej, zboží' AS description, '501' AS debit_account_code, '132' AS credit_account_code
  UNION ALL SELECT 'stock.a.assembly_issue.material' AS rule_key, 'Způsob A - Kompletace, výdej, materiál' AS description, '501' AS debit_account_code, '112' AS credit_account_code
  UNION ALL SELECT 'stock.a.assembly_issue.product' AS rule_key, 'Způsob A - Kompletace, výdej, výrobky' AS description, '583' AS debit_account_code, '123' AS credit_account_code
  UNION ALL SELECT 'stock.a.assembly_receipt.product' AS rule_key, 'Způsob A - Kompletace, příjem, výrobky' AS description, '123' AS debit_account_code, '583' AS credit_account_code
) AS s
WHERE NOT EXISTS (
  SELECT 1 FROM posting_rules pr
  WHERE pr.supplier_id IS NULL AND pr.rule_key = s.rule_key AND pr.priority = 0
);
