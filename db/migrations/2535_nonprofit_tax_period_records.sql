SET NAMES utf8mb4;

-- Rozhodnutí a činnosti daňového posouzení neziskovky uložené k účetnímu období (#402 bod 8). Řádky se jen přidávají:
-- změna i zrušení je další verze téhož klíče, platí nejvyšší. Klíč, obsah a otisk mají tvar záznamu konceptu.
-- U rozhodnutí je activity_kind_id druh činnosti, na jehož doložení stojí (NULL = na žádném, např. úbytek fondu).
CREATE TABLE IF NOT EXISTS nonprofit_tax_period_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 supplier_id INT UNSIGNED NOT NULL,
 period_id BIGINT UNSIGNED NOT NULL,
 posture_key VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 record_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 record_key VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 version_no INT UNSIGNED NOT NULL,
 state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 payload_json LONGTEXT NOT NULL CHECK(JSON_VALID(payload_json)),
 record_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 fact_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 activity_kind_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
 row_json LONGTEXT NULL CHECK(row_json IS NULL OR JSON_VALID(row_json)),
 note VARCHAR(500) NULL,
 created_by BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
 UNIQUE KEY uq_ntpr_tenant(supplier_id,id),
 UNIQUE KEY uq_ntpr_version(supplier_id,period_id,posture_key,record_kind,record_key,version_no),
 KEY ix_ntpr_head(supplier_id,period_id,id),
 KEY ix_ntpr_state(supplier_id,period_id,state,id),
 KEY ix_ntpr_activity(supplier_id,period_id,activity_kind_id,id),
 CONSTRAINT fk_ntpr_supplier FOREIGN KEY(supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
 CONSTRAINT fk_ntpr_period FOREIGN KEY(supplier_id,period_id) REFERENCES accounting_periods(supplier_id,id) ON DELETE RESTRICT,
 CONSTRAINT fk_ntpr_author FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL,
 CHECK(version_no>0),
 CHECK(record_kind IN ('decision','activity')),
 CHECK(state IN ('active','cancelled')),
 CHECK(record_kind<>'decision' OR (fact_hash IS NOT NULL AND row_json IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Původ záznamu konceptu (NULL = rozhodnuto ručně). Do obsahu ani otisku záznamu nevstupuje.
ALTER TABLE nonprofit_tax_draft_decisions
 ADD COLUMN IF NOT EXISTS period_record_id BIGINT UNSIGNED NULL AFTER record_hash,
 ADD KEY IF NOT EXISTS ix_ntdd_period_record(supplier_id,period_record_id),
 ADD CONSTRAINT fk_ntdd_period_record FOREIGN KEY IF NOT EXISTS (supplier_id,period_record_id)
  REFERENCES nonprofit_tax_period_records(supplier_id,id) ON DELETE RESTRICT;
ALTER TABLE nonprofit_tax_draft_activities
 ADD COLUMN IF NOT EXISTS period_record_id BIGINT UNSIGNED NULL AFTER record_hash,
 ADD KEY IF NOT EXISTS ix_ntda_period_record(supplier_id,period_record_id),
 ADD CONSTRAINT fk_ntda_period_record FOREIGN KEY IF NOT EXISTS (supplier_id,period_record_id)
  REFERENCES nonprofit_tax_period_records(supplier_id,id) ON DELETE RESTRICT;
