ALTER TABLE stock_levels
    ADD COLUMN IF NOT EXISTS quarantine_qty DECIMAL(14,3) NOT NULL DEFAULT 0,
    ADD CONSTRAINT IF NOT EXISTS chk_stock_quarantine CHECK (quarantine_qty >= 0 AND (quarantine_qty = 0 OR qty >= quarantine_qty));

CREATE TABLE IF NOT EXISTS stock_delivery_cases (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    kind ENUM('quarantine','claim','short','transit','credit') NOT NULL,
    stock_document_line_id BIGINT UNSIGNED NOT NULL,
    stock_item_id BIGINT UNSIGNED NOT NULL,
    warehouse_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(14,3) NOT NULL,
    opened_on DATE NOT NULL,
    due_on DATE NOT NULL,
    owner_name VARCHAR(120) NOT NULL,
    evidence VARCHAR(500) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    closed_on DATE NULL,
    resolution VARCHAR(500) NULL,
    closed_by BIGINT UNSIGNED NULL,
    closed_at DATETIME(6) NULL,
    request_key CHAR(36) NOT NULL,
    UNIQUE KEY uq_delivery_request (supplier_id, request_key),
    KEY ix_delivery_queue (supplier_id, closed_on, due_on, id),
    KEY ix_delivery_source (supplier_id, stock_document_line_id, closed_on),
    FOREIGN KEY fk_delivery_company (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT chk_delivery_case CHECK (quantity > 0 AND due_on >= opened_on AND (closed_on IS NULL OR closed_on >= opened_on))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
