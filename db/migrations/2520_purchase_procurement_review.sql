ALTER TABLE purchase_orders
    ADD COLUMN IF NOT EXISTS approval_status ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none',
    ADD COLUMN IF NOT EXISTS approval_requested_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS approval_decided_by BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS approval_reason VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS approval_version INT UNSIGNED NOT NULL DEFAULT 0,
    ADD INDEX IF NOT EXISTS idx_po_supplier_budget_date (supplier_id, order_date),
    ADD INDEX IF NOT EXISTS idx_po_supplier_approval_date (supplier_id, approval_status, order_date);

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT id, 'stock.orders.approve', 2 FROM roles
 WHERE system_key IN ('admin', 'admin_plus');

ALTER TABLE purchase_invoice_items
    ADD COLUMN IF NOT EXISTS procurement_service_confirmed TINYINT(1) NOT NULL DEFAULT 0;
