ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS procurement_order_reference VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS procurement_contract_reference VARCHAR(120) NULL;

CREATE TABLE IF NOT EXISTS procurement_allocations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    line_id BIGINT UNSIGNED NOT NULL,
    document_revision INT UNSIGNED NOT NULL,
    purchase_invoice_id BIGINT UNSIGNED NOT NULL,
    purchase_invoice_item_id BIGINT UNSIGNED NOT NULL,
    net_amount DECIMAL(18,2) NOT NULL,
    gross_amount DECIMAL(18,2) NOT NULL,
    quantity DECIMAL(18,4) NULL,
    confirmed_by INT UNSIGNED NULL,
    confirmed_at DATETIME NULL,
    consumed_at DATETIME NULL,
    item_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_procurement_allocation_item_source (supplier_id, purchase_invoice_item_id, line_id),
    KEY idx_procurement_allocation_invoice (supplier_id, purchase_invoice_id, purchase_invoice_item_id),
    KEY idx_procurement_allocation_line (supplier_id, line_id, consumed_at),
    KEY idx_procurement_allocation_document (supplier_id, document_id, consumed_at),
    KEY idx_procurement_allocation_piid (purchase_invoice_id),
    CONSTRAINT fk_procurement_allocation_invoice FOREIGN KEY (purchase_invoice_id) REFERENCES purchase_invoices(id) ON DELETE CASCADE,
    CONSTRAINT fk_procurement_allocation_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
