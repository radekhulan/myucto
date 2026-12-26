ALTER TABLE api_tokens
  ADD COLUMN IF NOT EXISTS created_in_profile TINYINT(1) NOT NULL DEFAULT 0 AFTER audience,
  ADD INDEX IF NOT EXISTS idx_apitok_profile_scope (created_in_profile, scope, revoked_at, expires_at);

UPDATE api_tokens t
   SET t.created_in_profile = 1
 WHERE t.audience = 'api' AND t.issued_external_identity_id IS NULL
   AND t.created_in_profile = 0
   AND (t.expires_at IS NULL OR t.role_id IS NOT NULL
        OR t.allow_system_write = 1 OR t.allow_payroll_submission_docs = 1 OR t.allow_issued_invoice_edit = 1
        OR EXISTS (
            SELECT 1 FROM activity_log a
             WHERE a.entity_type = 'api_token' AND a.entity_id = t.id
               AND a.user_id = t.user_id AND a.action = 'api_token.created'
               AND JSON_VALUE(a.payload, '$.channel') IS NULL
               AND JSON_VALUE(a.payload, '$.prefix') = t.prefix
        ));
