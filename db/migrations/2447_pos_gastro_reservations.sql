CREATE TABLE IF NOT EXISTS pos_gastro_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    table_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    guests TINYINT UNSIGNED NOT NULL,
    guest_name VARCHAR(120) NOT NULL,
    guest_phone VARCHAR(32) NULL,
    status ENUM('booked', 'arrived', 'completed', 'cancelled') NOT NULL DEFAULT 'booked',
    created_by BIGINT UNSIGNED NOT NULL,
    changed_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gastro_reservation_request (supplier_id, table_id, request_key),
    KEY ix_gastro_reservation_daily (supplier_id, starts_at, id),
    KEY ix_gastro_reservation_overlap (supplier_id, table_id, status, starts_at, ends_at),
    CONSTRAINT fk_gastro_reservation_table FOREIGN KEY (supplier_id, table_id)
        REFERENCES pos_gastro_tables (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
