INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, 'invoice.rounding.loss', 'Zaokrouhlení - náklad', '548', NULL, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM posting_rules WHERE supplier_id IS NULL AND rule_key = 'invoice.rounding.loss' AND priority = 0);

INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, 'invoice.rounding.gain', 'Zaokrouhlení - výnos', NULL, '648', 0, 1
WHERE NOT EXISTS (SELECT 1 FROM posting_rules WHERE supplier_id IS NULL AND rule_key = 'invoice.rounding.gain' AND priority = 0);
