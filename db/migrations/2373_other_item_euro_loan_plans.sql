SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE other_items
    ADD COLUMN IF NOT EXISTS loan_plan_reference VARCHAR(120) NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_other_item_loan_plan (supplier_id, loan_plan_reference);

CREATE TABLE IF NOT EXISTS other_item_loan_plan_rows (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    other_item_id BIGINT UNSIGNED NOT NULL,
    loan_reference VARCHAR(120) NOT NULL,
    due_on DATE NOT NULL,
    component ENUM('principal','interest','fee') NOT NULL,
    amount DECIMAL(14,2) NULL,
    quality ENUM('documented','estimate','unknown') NOT NULL,
    source_document_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_other_loan_plan_row (supplier_id, loan_reference, due_on, component),
    KEY idx_other_loan_plan_item (other_item_id, supplier_id, due_on, component),
    KEY idx_other_loan_plan_due (supplier_id, due_on),
    CONSTRAINT fk_other_loan_plan_item FOREIGN KEY (other_item_id, supplier_id)
        REFERENCES other_items (id, supplier_id) ON DELETE CASCADE,
    CONSTRAINT fk_other_loan_plan_document FOREIGN KEY (source_document_id)
        REFERENCES documents (id) ON DELETE SET NULL,
    CONSTRAINT chk_other_loan_plan_amount CHECK (
        (quality = 'unknown' AND amount IS NULL) OR (quality <> 'unknown' AND amount IS NOT NULL AND amount >= 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
