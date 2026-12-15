-- MyÚčto — sloučení duplicitních karet partnerů.
--
-- Zdrojová karta po sloučení zůstává archivovaná a ukazuje na kartu, do které byla
-- sloučena. Odkaz je záměrně bez cizího klíče: obnova z exportu ho vynuluje
-- (MyuctoImportProfile::DETACHED_REFERENCES), aby nezáleželo na pořadí karet.

ALTER TABLE clients
  ADD COLUMN IF NOT EXISTS merged_into_client_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS merged_at TIMESTAMP NULL DEFAULT NULL,
  ADD INDEX IF NOT EXISTS idx_clients_merged_into (supplier_id, merged_into_client_id);
