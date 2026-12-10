SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Návrhy přenosu rozpracovaných dat konceptu J6 po obnově (#451). Obnova konceptu převezme jen
-- rozhodnutí, činnosti a financování, které platí pro aktuální podklady a postavení; ostatní se
-- neztratí, ale čekají tady na výslovné použití nebo zahození uživatelem. Výpočet tabulku nečte;
-- náhled i potvrzení posouzení koncept s nevyřízeným návrhem odmítnou (J6DraftAvailability).
CREATE TABLE IF NOT EXISTS nonprofit_tax_draft_carry_proposals (
    supplier_id INT UNSIGNED NOT NULL,
    draft_id BIGINT UNSIGNED NOT NULL,
    record_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    -- Klíč záznamu konceptu: rozhodnutí source_id, činnost activity_kind_id, fond pool_kind|anchor, vazba source_id|cost_id.
    record_key VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    -- Kam lze záznam použít; NULL = řádek už v podkladech není, návrh jde jen zahodit.
    candidate_key VARCHAR(330) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reason VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_json LONGTEXT NOT NULL CHECK (JSON_VALID(payload_json)),
    detail_json LONGTEXT NOT NULL CHECK (JSON_VALID(detail_json)),
    created_revision INT UNSIGNED NOT NULL,
    PRIMARY KEY (supplier_id, draft_id, record_kind, record_key),
    CONSTRAINT chk_ntdcp_kind CHECK (record_kind IN ('decision', 'activity', 'pool', 'link')),
    CONSTRAINT fk_ntdcp_draft FOREIGN KEY (supplier_id, draft_id) REFERENCES nonprofit_tax_drafts (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
