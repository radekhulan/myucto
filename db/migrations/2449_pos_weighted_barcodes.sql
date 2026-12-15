CREATE TABLE IF NOT EXISTS pos_weighted_barcodes (
    supplier_id INT UNSIGNED NOT NULL,
    prefix CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    plu CHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    stock_item_id BIGINT UNSIGNED NOT NULL,
    verify_weight_digit TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (supplier_id, prefix, plu),
    KEY ix_pos_weighted_stock_item (supplier_id, stock_item_id),
    CONSTRAINT fk_pos_weighted_stock_item FOREIGN KEY (supplier_id, stock_item_id)
        REFERENCES stock_items (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
