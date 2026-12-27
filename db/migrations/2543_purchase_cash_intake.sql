CREATE TABLE IF NOT EXISTS purchase_cash_intake_settings (
    supplier_id INT UNSIGNED NOT NULL PRIMARY KEY,
    mode ENUM('invoice','receipt','auto') NOT NULL DEFAULT 'invoice',
    cash_register_id BIGINT UNSIGNED NULL,
    settle_invoices TINYINT(1) NOT NULL DEFAULT 0,
    suggest_accounts TINYINT(1) NOT NULL DEFAULT 1,
    suggest_dimensions TINYINT(1) NOT NULL DEFAULT 1,
    auto_issue TINYINT(1) NOT NULL DEFAULT 0,
    CONSTRAINT fk_intake_settings_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_cash_intake (
    supplier_id INT UNSIGNED NOT NULL,
    purchase_invoice_id BIGINT UNSIGNED NOT NULL,
    cash_document_id BIGINT UNSIGNED NOT NULL,
    action ENUM('receipt','settle') NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id,purchase_invoice_id),
    UNIQUE KEY uq_intake_document (supplier_id,cash_document_id),
    CONSTRAINT fk_intake_purchase FOREIGN KEY (supplier_id,purchase_invoice_id) REFERENCES purchase_invoices (supplier_id,id) ON DELETE RESTRICT,
    CONSTRAINT fk_intake_cash FOREIGN KEY (supplier_id,cash_document_id) REFERENCES cash_documents (supplier_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE cash_documents ADD INDEX IF NOT EXISTS idx_cash_intake_vendor (supplier_id,partner_ic,purpose,status,issue_date,id);
ALTER TABLE purchase_invoices ADD INDEX IF NOT EXISTS idx_pi_intake_vendor (supplier_id,vendor_id,issue_date,id);
