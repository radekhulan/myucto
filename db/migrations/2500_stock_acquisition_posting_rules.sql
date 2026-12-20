SET NAMES utf8mb4;

INSERT INTO posting_rules (supplier_id, rule_key, description, debit_account_code, credit_account_code, priority, is_active)
SELECT NULL, r.rule_key, r.description, r.debit_account_code, r.credit_account_code, 0, 1
FROM (
    SELECT 'stock.a.transit.goods' AS rule_key, 'Způsob A - Zboží na cestě' AS description,
           '139' AS debit_account_code, '131' AS credit_account_code
    UNION ALL SELECT 'stock.a.transit.material', 'Způsob A - Materiál na cestě', '119', '111'
    UNION ALL SELECT 'stock.a.unbilled.goods', 'Způsob A - Nevyfakturované zboží', '131', '389'
    UNION ALL SELECT 'stock.a.unbilled.material', 'Způsob A - Nevyfakturovaný materiál', '111', '389'
) r
WHERE NOT EXISTS (SELECT 1 FROM posting_rules p WHERE p.supplier_id IS NULL AND p.rule_key = r.rule_key);
