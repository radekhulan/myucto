SET @@system_versioning_alter_history = KEEP;
ALTER TABLE journal_entries MODIFY source_type ENUM('invoice','purchase_invoice','bank','cash','asset','manual','closing','opening','depreciation','asset_disposal','fx_revaluation','stock','provision','income_tax','profit_distribution','offset','small_asset_accrual','prepaid_expense_accrual','settlement','deferred_tax','payroll','vat_clearing','payroll_payment','gopay','card_settlement','card_writeoff','other_item','payroll_accident_insurance','payroll_travel','deferred_revenue_accrual','unit_charge','unit_payment','unit_payment_revision','property_service_settlement','property_service_lifecycle','property_funding','nonprofit_capital','nonprofit_membership','accrual_release','accrual_termination','partner_share','stock_adjustment','stock_acquisition','stock_tax','stock_return_match','stock_tax_vat') NOT NULL DEFAULT 'manual';

ALTER TABLE stock_tax_assessments
    ADD COLUMN IF NOT EXISTS vat_journal_entry_id BIGINT UNSIGNED NULL,
    ADD UNIQUE KEY IF NOT EXISTS uq_stock_tax_vat_journal (supplier_id, vat_journal_entry_id);
