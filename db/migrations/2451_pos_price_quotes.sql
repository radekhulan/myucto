CREATE TABLE IF NOT EXISTS pos_price_quotes (
    supplier_id INT UNSIGNED NOT NULL,
    quote_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cashier_id BIGINT UNSIGNED NOT NULL,
    receipt_key CHAR(42) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quote_json JSON NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    approval_json JSON NULL,
    approved_at DATETIME(6) NULL,
    PRIMARY KEY (supplier_id, quote_token),
    UNIQUE KEY uq_pos_price_receipt_key (supplier_id, receipt_key),
    KEY ix_pos_price_expiry (supplier_id, expires_at),
    CONSTRAINT fk_pos_price_company FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT r.id, 'pos.price_levels', 2
  FROM roles r
 WHERE r.role_type = 'staff' AND r.system_key IN ('admin', 'admin_plus')
   AND NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'rbac_pos_price_levels_initialized');

INSERT IGNORE INTO app_meta (k, v) VALUES ('rbac_pos_price_levels_initialized', '1');
