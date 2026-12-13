ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS stock_fifo_from DATE NULL,
  ADD COLUMN IF NOT EXISTS stock_fifo_opening_basis ENUM('book','history') NOT NULL DEFAULT 'book';

CREATE TABLE IF NOT EXISTS stock_fifo_pools (
  supplier_id INT UNSIGNED NOT NULL,
  warehouse_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  last_date DATE NOT NULL,
  PRIMARY KEY (supplier_id, warehouse_id, stock_item_id),
  CONSTRAINT fk_fifo_pool_level FOREIGN KEY (supplier_id, warehouse_id, stock_item_id)
    REFERENCES stock_levels(supplier_id, warehouse_id, stock_item_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_fifo_layers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  warehouse_id BIGINT UNSIGNED NOT NULL,
  stock_item_id BIGINT UNSIGNED NOT NULL,
  received_on DATE NOT NULL,
  created_by_line_id BIGINT UNSIGNED NULL,
  source_line_id BIGINT UNSIGNED NULL,
  basis ENUM('receipt','opening','estimated') NOT NULL,
  initial_qty_t BIGINT UNSIGNED NOT NULL,
  initial_value_c BIGINT UNSIGNED NOT NULL,
  remaining_qty_t BIGINT UNSIGNED NOT NULL,
  remaining_value_c BIGINT UNSIGNED NOT NULL,
  is_open TINYINT(1) AS (remaining_qty_t > 0) PERSISTENT,
  UNIQUE KEY uq_fifo_layer_owner (supplier_id, id),
  KEY ix_fifo_layer_open (supplier_id, warehouse_id, stock_item_id, is_open, received_on, id),
  KEY ix_fifo_layer_created (supplier_id, created_by_line_id),
  KEY ix_fifo_layer_source (supplier_id, source_line_id),
  CONSTRAINT fk_fifo_layer_pool FOREIGN KEY (supplier_id, warehouse_id, stock_item_id)
    REFERENCES stock_fifo_pools(supplier_id, warehouse_id, stock_item_id) ON DELETE CASCADE,
  CONSTRAINT fk_fifo_layer_created FOREIGN KEY (supplier_id, created_by_line_id)
    REFERENCES stock_document_lines(supplier_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_fifo_layer_qty CHECK (initial_qty_t > 0 AND remaining_qty_t <= initial_qty_t),
  CONSTRAINT chk_fifo_layer_value CHECK (remaining_value_c <= initial_value_c AND (remaining_qty_t > 0 OR remaining_value_c = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_fifo_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT UNSIGNED NOT NULL,
  stock_document_line_id BIGINT UNSIGNED NOT NULL,
  layer_id BIGINT UNSIGNED NOT NULL,
  movement_kind ENUM('issue','return') NOT NULL,
  quantity_t BIGINT UNSIGNED NOT NULL,
  value_c BIGINT UNSIGNED NOT NULL,
  basis ENUM('receipt','opening','estimated') NOT NULL,
  source_line_id BIGINT UNSIGNED NULL,
  return_of_movement_id BIGINT UNSIGNED NULL,
  UNIQUE KEY uq_fifo_movement_owner (supplier_id, id),
  KEY ix_fifo_movement_line (supplier_id, stock_document_line_id, movement_kind),
  KEY ix_fifo_movement_layer (supplier_id, layer_id),
  KEY ix_fifo_movement_source (supplier_id, source_line_id),
  KEY ix_fifo_movement_return (supplier_id, return_of_movement_id),
  CONSTRAINT fk_fifo_movement_line FOREIGN KEY (supplier_id, stock_document_line_id)
    REFERENCES stock_document_lines(supplier_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_fifo_movement_layer FOREIGN KEY (supplier_id, layer_id)
    REFERENCES stock_fifo_layers(supplier_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_fifo_movement_return FOREIGN KEY (supplier_id, return_of_movement_id)
    REFERENCES stock_fifo_movements(supplier_id, id) ON DELETE CASCADE,
  CONSTRAINT chk_fifo_movement_qty CHECK (quantity_t > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE invoice_items
  ADD COLUMN IF NOT EXISTS sales_order_line_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_invoice_item_sales_order_line (invoice_id, sales_order_line_uuid);
