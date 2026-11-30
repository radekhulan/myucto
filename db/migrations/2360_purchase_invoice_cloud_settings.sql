CREATE TABLE IF NOT EXISTS purchase_invoice_cloud_settings (
  supplier_id INT UNSIGNED NOT NULL,
  revision CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  config_json JSON NOT NULL,
  resolved_json JSON NULL,
  credential_enc MEDIUMTEXT NULL,
  verified_at DATETIME NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (supplier_id),
  KEY idx_pi_cloud_settings_enabled (enabled, supplier_id),
  CONSTRAINT fk_pi_cloud_settings_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
