CREATE TABLE IF NOT EXISTS pos_shifts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    cash_register_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NULL,
    opened_at DATETIME(6) NOT NULL,
    opened_by BIGINT UNSIGNED NULL,
    opening_amount DECIMAL(17,2) NOT NULL,
    open_request_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    open_request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    closed_at DATETIME(6) NULL,
    closed_by BIGINT UNSIGNED NULL,
    incoming_amount DECIMAL(17,2) NULL,
    outgoing_amount DECIMAL(17,2) NULL,
    counted_amount DECIMAL(17,2) NULL,
    close_note VARCHAR(255) NULL,
    active_register_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(closed_at IS NULL, cash_register_id, NULL)) STORED,
    active_device_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(closed_at IS NULL, device_id, NULL)) STORED,
    UNIQUE KEY uq_pos_shift_tenant (supplier_id, id),
    UNIQUE KEY uq_pos_shift_register (supplier_id, active_register_id),
    UNIQUE KEY uq_pos_shift_device (supplier_id, active_device_id),
    UNIQUE KEY uq_pos_shift_open_request (supplier_id, open_request_key),
    KEY ix_pos_shift_register_opened (supplier_id, cash_register_id, opened_at, id),
    KEY ix_pos_shift_register_closed (supplier_id, cash_register_id, closed_at, id),
    CONSTRAINT chk_pos_shift_opening CHECK (opening_amount >= 0),
    CONSTRAINT chk_pos_shift_close CHECK (
        (closed_at IS NULL AND counted_amount IS NULL AND incoming_amount IS NULL AND outgoing_amount IS NULL)
        OR (closed_at IS NOT NULL AND closed_at >= opened_at AND counted_amount IS NOT NULL AND counted_amount >= 0
            AND incoming_amount IS NOT NULL AND outgoing_amount IS NOT NULL)
    ),
    CONSTRAINT fk_pos_shift_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_pos_shift_drawer FOREIGN KEY (cash_register_id) REFERENCES cash_registers(id),
    CONSTRAINT fk_pos_shift_opened_by FOREIGN KEY (opened_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_pos_shift_closed_by FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_shift_cash_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    shift_id BIGINT UNSIGNED NOT NULL,
    cash_document_id BIGINT UNSIGNED NOT NULL,
    operation ENUM('post', 'reverse') NOT NULL,
    doc_type ENUM('in', 'out') NOT NULL,
    purpose VARCHAR(30) NOT NULL,
    direction ENUM('in', 'out') NOT NULL,
    amount DECIMAL(17,2) NOT NULL,
    occurred_at DATETIME(6) NOT NULL,
    recorded_at DATETIME(6) NOT NULL,
    recorded_by BIGINT UNSIGNED NULL,
    is_late TINYINT(1) NOT NULL DEFAULT 0,
    transfer_request_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
    transfer_request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    UNIQUE KEY uq_pos_shift_movement_doc (supplier_id, cash_document_id, operation),
    UNIQUE KEY uq_pos_shift_transfer_request (supplier_id, transfer_request_key),
    KEY ix_pos_shift_movement_totals (supplier_id, shift_id, is_late, id),
    KEY ix_pos_shift_movement_history (supplier_id, shift_id, id),
    CONSTRAINT chk_pos_shift_movement_amount CHECK (amount > 0),
    CONSTRAINT fk_pos_shift_movement_shift FOREIGN KEY (supplier_id, shift_id)
        REFERENCES pos_shifts(supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_pos_shift_movement_user FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
