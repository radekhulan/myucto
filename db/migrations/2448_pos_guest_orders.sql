CREATE TABLE IF NOT EXISTS pos_guest_order_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    table_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    catalog_source ENUM('stock', 'price_list') NOT NULL,
    item_ids_json JSON NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    revoked_at DATETIME(6) NULL,
    active_table_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(revoked_at IS NULL, table_id, NULL)) STORED,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_guest_link_token (token_hash),
    UNIQUE KEY uq_pos_guest_link_tenant (supplier_id, id),
    UNIQUE KEY uq_pos_guest_enabled_table (supplier_id, active_table_id),
    KEY ix_pos_guest_link_table (supplier_id, table_id),
    CONSTRAINT fk_pos_guest_link_table FOREIGN KEY (supplier_id, table_id)
        REFERENCES pos_gastro_tables(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_guest_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    link_id BIGINT UNSIGNED NOT NULL,
    table_id BIGINT UNSIGNED NOT NULL,
    client_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    items_json JSON NOT NULL,
    total_amount DECIMAL(14,2) NOT NULL,
    status ENUM('pending', 'accepted', 'dismissed') NOT NULL DEFAULT 'pending',
    gastro_order_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pos_guest_order_request (supplier_id, link_id, client_key),
    KEY ix_pos_guest_order_inbox (supplier_id, table_id, status, id),
    CONSTRAINT fk_pos_guest_order_link FOREIGN KEY (supplier_id, link_id)
        REFERENCES pos_guest_order_links(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
