-- MyÚčto - stav a pořadí doporučení automatizace.
--
-- Doporučení se řadí podle dopadu (pohyby za 6 měsíců x částka), ne podle data,
-- a „dobrá" doporučení (shoda s historií, dost výskytů, aktivní vzor) jdou první.
-- Rozhodnutí „Nenabízet" a „Odložit" se drží podle stabilního ID doporučení,
-- takže je denní přepočet cache nevrátí zpět do seznamu.
ALTER TABLE automation_recommendation_items
    ADD COLUMN IF NOT EXISTS impact_score DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER document_date,
    ADD COLUMN IF NOT EXISTS is_good TINYINT(1) NOT NULL DEFAULT 0 AFTER impact_score,
    ADD INDEX IF NOT EXISTS idx_automation_recommendations_rank (supplier_id, is_good, impact_score);

CREATE TABLE IF NOT EXISTS automation_recommendation_dismissals (
    supplier_id INT UNSIGNED NOT NULL,
    recommendation_id VARCHAR(120) NOT NULL,
    status ENUM('dismissed','snoozed') NOT NULL,
    snoozed_until DATE NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (supplier_id, recommendation_id),
    KEY idx_automation_recommendation_dismissal_status (supplier_id, status, snoozed_until),
    CONSTRAINT fk_automation_recommendation_dismissal_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_automation_recommendation_dismissal_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
