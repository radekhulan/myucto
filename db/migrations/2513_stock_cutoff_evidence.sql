CREATE TABLE IF NOT EXISTS stock_cutoff_evidence (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    stock_document_line_id BIGINT UNSIGNED NOT NULL,
    invoice_item_id BIGINT UNSIGNED NULL,
    journal_entry_id BIGINT UNSIGNED NULL,
    decision_on DATE NOT NULL,
    quantity DECIMAL(14,3) NOT NULL,
    amount DECIMAL(15,2) NULL,
    evidence VARCHAR(500) NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    removed_on DATE NULL,
    PRIMARY KEY (id),
    KEY idx_sce_date (supplier_id, decision_on, id),
    KEY idx_sce_stock (supplier_id, stock_document_line_id, decision_on),
    KEY idx_sce_invoice (supplier_id, invoice_item_id, decision_on),
    KEY idx_sce_journal (supplier_id, journal_entry_id, decision_on),
    CONSTRAINT fk_sce_stock FOREIGN KEY (supplier_id, stock_document_line_id) REFERENCES stock_document_lines (supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_sce_invoice FOREIGN KEY (invoice_item_id) REFERENCES invoice_items (id) ON DELETE CASCADE,
    CONSTRAINT fk_sce_journal FOREIGN KEY (supplier_id, journal_entry_id) REFERENCES journal_entries (supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_sce_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_sce_reference CHECK (quantity > 0 AND
        ((invoice_item_id IS NOT NULL AND journal_entry_id IS NULL AND amount IS NULL)
        OR (invoice_item_id IS NULL AND journal_entry_id IS NOT NULL AND amount IS NOT NULL AND amount > 0))),
    CONSTRAINT chk_sce_removal CHECK (removed_on IS NULL OR removed_on >= decision_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
