CREATE TABLE IF NOT EXISTS pos_gastro_tables (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    zone VARCHAR(60) NOT NULL,
    label VARCHAR(60) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gastro_table_supplier_id (supplier_id, id),
    UNIQUE KEY uq_gastro_table_label (supplier_id, zone, label),
    CONSTRAINT fk_gastro_table_company FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_gastro_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    table_id BIGINT UNSIGNED NOT NULL,
    status ENUM('open', 'ready', 'paid', 'cancelled', 'merged') NOT NULL DEFAULT 'open',
    active_table_id BIGINT UNSIGNED AS (CASE WHEN status IN ('open', 'ready') THEN table_id ELSE NULL END) PERSISTENT,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    items_json JSON NOT NULL,
    order_mode ENUM('here', 'takeaway') NOT NULL DEFAULT 'here',
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gastro_order_supplier_id (supplier_id, id),
    UNIQUE KEY uq_gastro_active_table (supplier_id, active_table_id),
    KEY ix_gastro_order_table (supplier_id, table_id, id),
    CONSTRAINT fk_gastro_order_table FOREIGN KEY (supplier_id, table_id) REFERENCES pos_gastro_tables(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_gastro_kitchen_tickets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    order_version INT UNSIGNED NOT NULL,
    order_mode ENUM('here', 'takeaway') NOT NULL,
    status ENUM('queued', 'ready') NOT NULL DEFAULT 'queued',
    items_json JSON NOT NULL,
    sent_by BIGINT UNSIGNED NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ready_by BIGINT UNSIGNED NULL,
    ready_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gastro_ticket_order_version (supplier_id, order_id, order_version),
    KEY ix_gastro_kitchen_queue (supplier_id, status, id),
    CONSTRAINT fk_gastro_kitchen_order FOREIGN KEY (supplier_id, order_id) REFERENCES pos_gastro_orders(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_gastro_order_events (
    supplier_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    order_version INT UNSIGNED NOT NULL,
    event_type ENUM('opened', 'appended', 'edited', 'sent', 'ready', 'reopened', 'moved', 'merged', 'split', 'cancelled') NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    context_json JSON NOT NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id, order_id, order_version),
    CONSTRAINT fk_gastro_event_order FOREIGN KEY (supplier_id, order_id) REFERENCES pos_gastro_orders(supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT r.id, p.permission_key, 2
  FROM roles r
 CROSS JOIN (
    SELECT 'pos.gastro' AS permission_key
    UNION ALL SELECT 'pos.gastro.manage'
    UNION ALL SELECT 'pos.kitchen'
 ) p
 WHERE r.role_type = 'staff'
   AND (r.system_key IN ('admin', 'admin_plus')
        OR (r.system_key = 'accountant' AND p.permission_key = 'pos.gastro'))
   AND NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'rbac_pos_gastro_initialized');

INSERT IGNORE INTO app_meta (k, v) VALUES ('rbac_pos_gastro_initialized', '1');
