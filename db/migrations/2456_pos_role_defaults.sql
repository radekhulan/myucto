INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT r.id, p.permission_key, 2
FROM roles r
CROSS JOIN (
    SELECT 'pos.gastro' AS permission_key
    UNION ALL SELECT 'pos.gastro.manage'
    UNION ALL SELECT 'pos.kitchen'
    UNION ALL SELECT 'pos.price_levels'
) p
WHERE r.role_type = 'staff'
  AND (r.system_key IN ('admin', 'admin_plus')
    OR (r.system_key = 'accountant' AND p.permission_key = 'pos.gastro'))
  AND NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'rbac_pos_defaults_initialized');

INSERT IGNORE INTO app_meta (k, v)
VALUES ('rbac_pos_defaults_initialized', '1');
