SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_document_collection_settings (
    supplier_id INT UNSIGNED NOT NULL PRIMARY KEY,
    enabled TINYINT UNSIGNED NOT NULL,
    cadence_months TINYINT UNSIGNED NOT NULL,
    due_day TINYINT UNSIGNED NOT NULL,
    checklist JSON NOT NULL,
    reminders_enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_period_start DATE NOT NULL,
    next_period_end DATE NOT NULL,
    KEY idx_collection_schedule_due (enabled, next_period_end, supplier_id),
    CONSTRAINT fk_collection_settings_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_document_collections (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    due_date DATE NOT NULL,
    state ENUM('pending', 'submitted', 'received') NOT NULL DEFAULT 'pending',
    no_documents TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_reminded_at DATETIME NULL,
    submitted_at DATETIME NULL,
    received_at DATETIME NULL,
    UNIQUE KEY uq_collection_period (supplier_id, period_start),
    UNIQUE KEY uq_collection_supplier_id (supplier_id, id),
    KEY idx_collection_state (supplier_id, state, due_date),
    CONSTRAINT fk_collection_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_document_collection_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    collection_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(160) NOT NULL,
    state ENUM('missing', 'provided', 'not_applicable') NOT NULL DEFAULT 'missing',
    UNIQUE KEY uq_collection_item_supplier_id (supplier_id, id),
    KEY idx_collection_items (supplier_id, collection_id, state),
    CONSTRAINT fk_collection_item_period FOREIGN KEY (supplier_id, collection_id)
        REFERENCES client_document_collections(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_document_collection_uploads (
    supplier_id INT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    submission_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (supplier_id, item_id, submission_id),
    CONSTRAINT fk_collection_upload_item FOREIGN KEY (supplier_id, item_id)
        REFERENCES client_document_collection_items(supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_collection_upload_submission FOREIGN KEY (submission_id)
        REFERENCES purchase_invoice_submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
