CREATE TABLE IF NOT EXISTS stock_accounting_tax_settings (
  supplier_id INT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  enabled TINYINT(1) NOT NULL,
  PRIMARY KEY (supplier_id, starts_on),
  CONSTRAINT fk_stock_accounting_tax_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
