-- Položky rozpočtu zdroje v pracovní evidenci čerpání (#403): kolik z dotace smí nejvýš jít na vybrané účty.
-- Zdroj bez položek se chová beze změny.
--   account_prefixes  začátky čísel účtů položky; účet patří položce s nejdelším shodným začátkem
--   limit_cents       nejvyšší částka položky
--   limit_percent     nejvyšší podíl položky na přiznané dotaci v procentech; jsou-li oba limity, platí nižší
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS nonprofit_funding_work_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    item_order SMALLINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL,
    account_prefixes LONGTEXT NOT NULL CHECK (JSON_VALID(account_prefixes)),
    limit_cents BIGINT UNSIGNED NULL,
    limit_percent DECIMAL(7,4) NULL,
    UNIQUE KEY uq_nfwb_order (supplier_id, source_id, item_order),
    CONSTRAINT chk_nfwb_limit CHECK (limit_cents IS NOT NULL OR limit_percent IS NOT NULL),
    CONSTRAINT chk_nfwb_cents CHECK (limit_cents IS NULL OR limit_cents > 0),
    CONSTRAINT chk_nfwb_percent CHECK (limit_percent IS NULL OR (limit_percent > 0 AND limit_percent <= 100)),
    CONSTRAINT fk_nfwb_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_nfwb_source FOREIGN KEY (supplier_id, source_id) REFERENCES nonprofit_funding_work_sources(supplier_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
