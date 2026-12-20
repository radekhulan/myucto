CREATE TABLE IF NOT EXISTS stock_warehouse_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    warehouse_id BIGINT UNSIGNED NOT NULL,
    item_type ENUM('material', 'goods', 'product') NOT NULL,
    starts_on DATE NOT NULL,
    account_code VARCHAR(10) NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_swa_effective (supplier_id, warehouse_id, item_type, starts_on),
    KEY idx_swa_supplier_date (supplier_id, starts_on),
    CONSTRAINT fk_swa_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_swa_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE CASCADE,
    CONSTRAINT fk_swa_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
