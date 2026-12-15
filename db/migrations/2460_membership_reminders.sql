-- Historie upomínek členských příspěvků (ruční odeslání ze seznamu a detailu člena).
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
 UNIQUE KEY uq_nmrem_tenant(supplier_id,id),
 KEY ix_nmrem_member(supplier_id,member_id,sent_at),
 CONSTRAINT fk_nmrem_supplier FOREIGN KEY(supplier_id) REFERENCES supplier(id) ON DELETE RESTRICT,
 CONSTRAINT fk_nmrem_member FOREIGN KEY(supplier_id,member_id) REFERENCES nonprofit_members(supplier_id,id) ON DELETE CASCADE,
 CONSTRAINT fk_nmrem_user FOREIGN KEY(sent_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
