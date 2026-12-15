-- Historie upomínek členských příspěvků (ruční odeslání ze seznamu a detailu člena i automatické z cronu
-- cron-send-reminders; automatická má is_automatic=1 a sent_by NULL) a firemní nastavení automatických upomínek.
-- Bez osobních údajů: adresy příjemců ani text e-mailu se neukládají, jen kdy, kdo, kolik
-- předpisů, jaký zbývající dluh a kolika příjemcům. Seznam členů čte datum poslední upomínky
-- přes ix_nmrem_member. Smazání člena (oprava evidence) jeho historii upomínek smaže.

CREATE TABLE IF NOT EXISTS nonprofit_membership_reminders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 supplier_id INT UNSIGNED NOT NULL,
 member_id BIGINT UNSIGNED NOT NULL,
 sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 sent_by BIGINT UNSIGNED NULL,
 claim_count INT UNSIGNED NOT NULL,
 open_cents BIGINT UNSIGNED NOT NULL,
 recipient_count SMALLINT UNSIGNED NOT NULL,
 is_automatic TINYINT(1) NOT NULL DEFAULT 0,
 UNIQUE KEY uq_nmrem_tenant(supplier_id,id),
 KEY ix_nmrem_member(supplier_id,member_id,sent_at),
 CONSTRAINT fk_nmrem_supplier FOREIGN KEY(supplier_id) REFERENCES supplier(id) ON DELETE RESTRICT,
 CONSTRAINT fk_nmrem_member FOREIGN KEY(supplier_id,member_id) REFERENCES nonprofit_members(supplier_id,id) ON DELETE CASCADE,
 CONSTRAINT fk_nmrem_user FOREIGN KEY(sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Vývojové databáze mohly tabulku založit dřív bez příznaku automatické upomínky.
ALTER TABLE nonprofit_membership_reminders ADD COLUMN IF NOT EXISTS is_automatic TINYINT(1) NOT NULL DEFAULT 0 AFTER recipient_count;

-- Automatické upomínky neuhrazených předpisů (výchozí vypnuto). První upomínka days_after_due dní po splatnosti
-- nejstaršího otevřeného předpisu, další nejdřív po interval_days dnech od poslední (i ruční) upomínky,
-- nejvýše max_count upomínek na jeden dluh (počítají se upomínky od splatnosti nejstaršího otevřeného předpisu).
CREATE TABLE IF NOT EXISTS nonprofit_membership_reminder_settings (
 supplier_id INT UNSIGNED NOT NULL PRIMARY KEY,
 auto_enabled TINYINT(1) NOT NULL DEFAULT 0,
 days_after_due SMALLINT UNSIGNED NOT NULL DEFAULT 14,
 interval_days SMALLINT UNSIGNED NOT NULL DEFAULT 14,
 max_count TINYINT UNSIGNED NOT NULL DEFAULT 3,
 updated_by BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY ix_nmremset_enabled(auto_enabled),
 CONSTRAINT fk_nmremset_supplier FOREIGN KEY(supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
 CONSTRAINT fk_nmremset_user FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT chk_nmremset_range CHECK (days_after_due BETWEEN 1 AND 365 AND interval_days BETWEEN 1 AND 365 AND max_count BETWEEN 1 AND 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
