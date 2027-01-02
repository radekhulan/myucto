-- Náklady zdroje z dimenzí a uznatelná dotace v pracovní evidenci čerpání (#403).
-- Zdroj s podmínkou „náklady akce“ bere náklady z hodnot dimenzí na řádcích deníku, ne z vazeb na řádek; zdroj
-- bez podmínek se chová beze změny.
--   sources.action_account_prefixes  účty akce, NULL nebo [] = celá třída 5 mimo 59x
--   sources.action_budget_cents      rozpočet akce, ze kterého plyne podíl dotace
--   sources.max_share_percent        podíl dotace zadaný přímo v procentech (jen jedno z obojího)
--   conditions                       hodnoty dimenzí pro náklady akce (action) a zúžení na hrazené ze zdroje (funded).
--                                    Hodnota může patřit skupině firem, viditelnost pro firmu proto hlídá služba;
--                                    cizí klíč hlídá, že patří danému typu, a nedovolí ji smazat.
--   exceptions                       částka zadaná ručně pro doklad a účet místo dílu z dimenzí: amount_cents = hrazeno ze zdroje,
--                                    action_cents = náklady akce (NULL = vypočtené), unresolved_cents = kolik měl zdroj na celém
--                                    dokladu k dořešení při uložení; dokud se to nezmění, je to vyřízené. Klíč je doklad, ne
--                                    řádek deníku, takže částka přežije přeúčtování; bez dokladu (`entry`) je klíčem původní zápis.
SET NAMES utf8mb4;

ALTER TABLE nonprofit_funding_work_sources
    ADD COLUMN IF NOT EXISTS action_account_prefixes LONGTEXT NULL CHECK (action_account_prefixes IS NULL OR JSON_VALID(action_account_prefixes)) AFTER account_prefixes,
    ADD COLUMN IF NOT EXISTS action_budget_cents BIGINT UNSIGNED NULL AFTER action_account_prefixes,
    ADD COLUMN IF NOT EXISTS max_share_percent DECIMAL(7,4) NULL AFTER action_budget_cents;
ALTER TABLE nonprofit_funding_work_sources
    ADD CONSTRAINT IF NOT EXISTS chk_nfws_share CHECK ((action_budget_cents IS NULL OR max_share_percent IS NULL)
        AND (max_share_percent IS NULL OR (max_share_percent > 0 AND max_share_percent <= 100))
        AND (action_budget_cents IS NULL OR action_budget_cents >= budget_cents));

CREATE TABLE IF NOT EXISTS nonprofit_funding_work_conditions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    role ENUM('action','funded') NOT NULL,
    dimension_type_id BIGINT UNSIGNED NOT NULL,
    dimension_value_id BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY uq_nfwc_value (supplier_id, source_id, role, dimension_value_id),
    KEY idx_nfwc_type_value (dimension_type_id, dimension_value_id),
    CONSTRAINT fk_nfwc_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_nfwc_source FOREIGN KEY (supplier_id, source_id) REFERENCES nonprofit_funding_work_sources(supplier_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_nfwc_value FOREIGN KEY (dimension_type_id, dimension_value_id) REFERENCES dimension_values(type_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nonprofit_funding_work_exceptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    doc_type VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    doc_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT UNSIGNED NOT NULL,
    action_cents BIGINT UNSIGNED NULL,
    unresolved_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reason VARCHAR(500) NULL,
    status ENUM('active','removed') NOT NULL DEFAULT 'active',
    active_flag TINYINT AS (IF(status = 'active', 1, NULL)) STORED,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NULL,
    UNIQUE KEY uq_nfwe_tenant (supplier_id, id),
    UNIQUE KEY uq_nfwe_active (supplier_id, source_id, doc_type, doc_id, account_id, active_flag),
    KEY idx_nfwe_source (supplier_id, source_id, status),
    KEY idx_nfwe_account (supplier_id, account_id),
    KEY idx_nfwe_document (supplier_id, doc_type, doc_id, status),
    CONSTRAINT chk_nfwe_reason CHECK (reason IS NOT NULL OR amount_cents > 0),
    CONSTRAINT chk_nfwe_action CHECK (action_cents IS NULL OR action_cents >= amount_cents),
    CONSTRAINT fk_nfwe_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_nfwe_source FOREIGN KEY (supplier_id, source_id) REFERENCES nonprofit_funding_work_sources(supplier_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_nfwe_account FOREIGN KEY (supplier_id, account_id) REFERENCES chart_of_accounts(supplier_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_nfwe_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_nfwe_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE nonprofit_funding_work_history
    ADD COLUMN IF NOT EXISTS exception_id BIGINT UNSIGNED NULL AFTER allocation_id;
ALTER TABLE nonprofit_funding_work_history
    ADD CONSTRAINT fk_nfwh_exception FOREIGN KEY IF NOT EXISTS (supplier_id, exception_id) REFERENCES nonprofit_funding_work_exceptions(supplier_id, id) ON DELETE RESTRICT;
