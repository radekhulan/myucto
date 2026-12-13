-- Upozornění k úspěšnému načtení z banky, které uživatel může napravit sám.
-- last_sync_notice_code: např. csob_format_unsupported (ČSOB vytváří soubory v jiném formátu
-- než GPC/BBF); detail nese seznam nalezených typů a formátů.
-- data_received_at: kdy banka napojení poprvé dodala data (podle něj UI hlásí dlouhé ticho
-- po připojení ČSOB).
ALTER TABLE bank_connections
  ADD COLUMN IF NOT EXISTS last_sync_notice_code VARCHAR(80) NULL AFTER last_sync_error_code,
  ADD COLUMN IF NOT EXISTS last_sync_notice_detail VARCHAR(255) NULL AFTER last_sync_notice_code,
  ADD COLUMN IF NOT EXISTS data_received_at DATETIME NULL AFTER last_sync_notice_detail;

-- Napojení ČSOB, která už výpis nebo avízo dodala, nemají hlásit ticho po připojení.
UPDATE bank_connections bc
   SET bc.data_received_at = COALESCE(bc.last_sync_at, bc.validated_at, bc.created_at)
 WHERE bc.data_received_at IS NULL
   AND bc.provider = 'csob'
   AND EXISTS (
       SELECT 1 FROM bank_statements bs
        WHERE bs.supplier_id = bc.supplier_id
          AND bs.file_name LIKE 'csob-%'
   );
