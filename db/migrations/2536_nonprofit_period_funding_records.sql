SET NAMES utf8mb4;

-- Fondy a vazby financování daňového posouzení neziskovky uložené k účetnímu období (#402 bod 8). Klíč je pool_kind|anchor
-- nebo source_id|cost_id, tedy dva identifikátory. Fond nese v obsahu seznam členů, fact_hash je otisk opor, na kterých záznam stojí.
ALTER TABLE nonprofit_tax_period_records
 MODIFY record_key VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;

-- Kontrola druhu z migrace 2535 nese automatické jméno (druhá kontrola tabulky na MariaDB 11.8 i 12.3).
ALTER TABLE nonprofit_tax_period_records DROP CONSTRAINT IF EXISTS CONSTRAINT_2;
ALTER TABLE nonprofit_tax_period_records DROP CONSTRAINT IF EXISTS chk_ntpr_kind;
ALTER TABLE nonprofit_tax_period_records ADD CONSTRAINT chk_ntpr_kind
 CHECK(record_kind IN ('decision','activity','pool','link'));
ALTER TABLE nonprofit_tax_period_records DROP CONSTRAINT IF EXISTS chk_ntpr_funding;
ALTER TABLE nonprofit_tax_period_records ADD CONSTRAINT chk_ntpr_funding
 CHECK(record_kind NOT IN ('pool','link') OR (fact_hash IS NOT NULL AND row_json IS NOT NULL));

-- Původ záznamu konceptu (NULL = založeno ručně). Do obsahu ani otisku záznamu nevstupuje.
ALTER TABLE nonprofit_tax_draft_funding_pools
 ADD COLUMN IF NOT EXISTS period_record_id BIGINT UNSIGNED NULL AFTER record_hash,
 ADD KEY IF NOT EXISTS ix_ntdfp_period_record(supplier_id,period_record_id),
 ADD CONSTRAINT fk_ntdfp_period_record FOREIGN KEY IF NOT EXISTS (supplier_id,period_record_id)
  REFERENCES nonprofit_tax_period_records(supplier_id,id) ON DELETE RESTRICT;
ALTER TABLE nonprofit_tax_draft_funding_links
 ADD COLUMN IF NOT EXISTS period_record_id BIGINT UNSIGNED NULL AFTER record_hash,
 ADD KEY IF NOT EXISTS ix_ntdfl_period_record(supplier_id,period_record_id),
 ADD CONSTRAINT fk_ntdfl_period_record FOREIGN KEY IF NOT EXISTS (supplier_id,period_record_id)
  REFERENCES nonprofit_tax_period_records(supplier_id,id) ON DELETE RESTRICT;
