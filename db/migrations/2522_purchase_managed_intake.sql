ALTER TABLE purchase_invoice_submissions
    MODIFY COLUMN submitted_via ENUM('portal','document_request','staff','email','cloud','folder') NOT NULL DEFAULT 'portal',
    ADD COLUMN IF NOT EXISTS intake_parent_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS intake_attachment_kind ENUM('supporting','representation') NULL,
    ADD COLUMN IF NOT EXISTS intake_attachment_warning TEXT NULL,
    ADD KEY IF NOT EXISTS idx_pis_intake_parent (supplier_id, intake_parent_id),
    ADD CONSTRAINT fk_pis_intake_parent
        FOREIGN KEY IF NOT EXISTS (intake_parent_id)
        REFERENCES purchase_invoice_submissions(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS purchase_intake_deliveries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    submission_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(24) NOT NULL,
    delivery_ref CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    duplicate BOOLEAN NOT NULL DEFAULT FALSE,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_intake_delivery (supplier_id, submission_id, source, delivery_ref),
    KEY idx_purchase_intake_batch (supplier_id, source, delivery_ref),
    CONSTRAINT fk_purchase_intake_delivery_submission FOREIGN KEY (submission_id)
        REFERENCES purchase_invoice_submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_intake_ai_settings (
    supplier_id INT UNSIGNED NOT NULL,
    permitted_sources JSON NOT NULL,
    monthly_limit INT UNSIGNED NULL,
    PRIMARY KEY (supplier_id),
    CONSTRAINT fk_purchase_intake_ai_supplier FOREIGN KEY (supplier_id)
        REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_intake_ai_usage (
    supplier_id INT UNSIGNED NOT NULL,
    month_start DATE NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (supplier_id, month_start),
    CONSTRAINT fk_purchase_intake_usage_supplier FOREIGN KEY (supplier_id)
        REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
