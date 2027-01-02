-- Opakované odeslání formuláře nového zdroje v pracovní evidenci čerpání (#403) nesmí založit druhý zdroj.
--   idempotency_key  identifikátor formuláře z prohlížeče, NULL u dříve založených zdrojů
--   request_hash     otisk údajů, se kterými byl zdroj založený; týž klíč s jinými údaji se odmítne
SET NAMES utf8mb4;

ALTER TABLE nonprofit_funding_work_sources
    ADD COLUMN IF NOT EXISTS idempotency_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN IF NOT EXISTS request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_nfws_idempotency (supplier_id, idempotency_key);
