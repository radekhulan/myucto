CREATE TABLE IF NOT EXISTS purchase_recurring_contracts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    vendor_id BIGINT UNSIGNED NOT NULL,
    currency_id INT UNSIGNED NOT NULL,
    document_kind VARCHAR(24) NOT NULL,
    contract_reference VARCHAR(120) NOT NULL DEFAULT '',
    name VARCHAR(120) NOT NULL,
    period_unit ENUM('month','quarter','year') NOT NULL,
    valid_from DATE NOT NULL,
    valid_to DATE NULL,
    amount_min DECIMAL(14,2) NULL,
    amount_max DECIMAL(14,2) NULL,
    period_limit DECIMAL(14,2) NULL,
    expected_account VARCHAR(64) NULL,
    prevent_duplicates BOOLEAN NOT NULL DEFAULT TRUE,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_recurring_scope (supplier_id, vendor_id, currency_id, document_kind, contract_reference),
    CONSTRAINT fk_purchase_recurring_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_recurring_contract_documents (
    supplier_id INT UNSIGNED NOT NULL,
    purchase_invoice_id BIGINT UNSIGNED NOT NULL,
    contract_id BIGINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    exception_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    exception_reason VARCHAR(1000) NULL,
    exception_by BIGINT UNSIGNED NULL,
    exception_at DATETIME NULL,
    PRIMARY KEY (supplier_id, purchase_invoice_id),
    KEY idx_purchase_recurring_documents_period (supplier_id, contract_id, period_start, purchase_invoice_id),
    KEY idx_purchase_recurring_documents_invoice (purchase_invoice_id),
    KEY idx_purchase_recurring_documents_contract (contract_id),
    CONSTRAINT fk_purchase_recurring_document_invoice FOREIGN KEY (purchase_invoice_id) REFERENCES purchase_invoices(id) ON DELETE CASCADE,
    CONSTRAINT fk_purchase_recurring_document_contract FOREIGN KEY (contract_id) REFERENCES purchase_recurring_contracts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE purchase_invoices
    ADD INDEX IF NOT EXISTS idx_purchase_recurring_invoice_scope (supplier_id, vendor_id, currency_id, document_kind, issue_date);

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT id, 'purchase_invoices.recurring_contracts', 2 FROM roles
 WHERE system_key IN ('admin', 'admin_plus');
