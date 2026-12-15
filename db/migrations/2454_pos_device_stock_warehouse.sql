ALTER TABLE eet_devices
  ADD COLUMN IF NOT EXISTS stock_warehouse_id BIGINT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS ix_eet_device_stock_warehouse (supplier_id, stock_warehouse_id),
  ADD FOREIGN KEY IF NOT EXISTS fk_eet_device_stock_warehouse (supplier_id, stock_warehouse_id)
    REFERENCES warehouses (supplier_id, id);

ALTER TABLE quick_receipts
  ADD COLUMN IF NOT EXISTS stock_warehouse_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS stock_warehouse_context_invalid TINYINT(1) NOT NULL DEFAULT 0;
