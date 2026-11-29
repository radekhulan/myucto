ALTER TABLE purchase_invoice_cloud_settings
    ADD COLUMN IF NOT EXISTS provider ENUM('google','sharepoint','onedrive') NULL AFTER supplier_id;

UPDATE purchase_invoice_cloud_settings
   SET provider = JSON_UNQUOTE(JSON_EXTRACT(config_json, '$.provider'))
 WHERE provider IS NULL;

ALTER TABLE purchase_invoice_cloud_settings
    MODIFY COLUMN provider ENUM('google','sharepoint','onedrive') NOT NULL,
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (supplier_id, provider),
    ADD UNIQUE KEY IF NOT EXISTS uq_pi_cloud_settings_revision (supplier_id, revision);
