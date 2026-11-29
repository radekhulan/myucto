CREATE TABLE IF NOT EXISTS oss_threshold_item_decisions (
    supplier_id INT UNSIGNED NOT NULL,
    invoice_item_id BIGINT UNSIGNED NOT NULL,
    classification ENUM('distance_goods', 'tbe_service', 'excluded') NOT NULL,
    destination_country CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    item_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (supplier_id, invoice_item_id),
    KEY ix_oss_threshold_item (invoice_item_id),
    KEY ix_oss_threshold_actor (updated_by),
    CONSTRAINT fk_oss_threshold_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
    CONSTRAINT fk_oss_threshold_item FOREIGN KEY (invoice_item_id) REFERENCES invoice_items (id) ON DELETE CASCADE,
    CONSTRAINT fk_oss_threshold_actor FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_oss_threshold_destination CHECK (
        (classification = 'excluded' AND destination_country IS NULL)
        OR (classification IN ('distance_goods', 'tbe_service') AND destination_country IS NOT NULL AND destination_country <> 'CZ')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
