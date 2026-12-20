ALTER TABLE supplier ADD COLUMN IF NOT EXISTS stock_a_consumption TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS stock_direct_consumption_rules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  policy_ref VARCHAR(255) NOT NULL,
  reason VARCHAR(1000) NOT NULL,
  approved_by BIGINT UNSIGNED NOT NULL,
  approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_stock_direct_consumption_rule (supplier_id, stock_item_id, starts_on),
  FOREIGN KEY fk_stock_direct_consumption_supplier (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT chk_stock_direct_consumption_dates CHECK (starts_on <= ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE purchase_invoice_items ADD COLUMN IF NOT EXISTS stock_direct_consumption TINYINT(1) NOT NULL DEFAULT 0;
