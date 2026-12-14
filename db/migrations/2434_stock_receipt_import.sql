-- Příjem dodávky ze souboru: profily mapování sloupců a náhledy importu.
-- Profil se ukládá per firma; profil s is_vendor_default = 1 se předvybere u další dodávky
-- téhož dodavatele (jediný výchozí na dodavatele hlídá aplikace).
CREATE TABLE IF NOT EXISTS stock_receipt_import_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    vendor_id BIGINT UNSIGNED NULL,
    is_vendor_default TINYINT(1) NOT NULL DEFAULT 0,
    version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    config_json LONGTEXT NOT NULL CHECK (JSON_VALID(config_json)),
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_sri_profile_name (supplier_id, name),
    KEY ix_sri_profile_vendor (supplier_id, vendor_id, is_vendor_default),
    CONSTRAINT fk_sri_profile_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
    CONSTRAINT fk_sri_profile_vendor FOREIGN KEY (vendor_id) REFERENCES clients (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Náhled importu: normalizované řádky a hlavička, ze kterých potvrzení vytvoří koncept příjemky.
-- Token náhledu zajišťuje, že opakované potvrzení nevytvoří druhý doklad (status = applied).
CREATE TABLE IF NOT EXISTS stock_receipt_imports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    token CHAR(64) NOT NULL,
    status ENUM('preview','applied') NOT NULL DEFAULT 'preview',
    source_name VARCHAR(255) NULL,
    input_json LONGTEXT NOT NULL CHECK (JSON_VALID(input_json)),
    plan_hash CHAR(64) NOT NULL,
    document_id BIGINT UNSIGNED NULL,
    result_json LONGTEXT NULL CHECK (result_json IS NULL OR JSON_VALID(result_json)),
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    applied_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sri_token (supplier_id, token),
    KEY ix_sri_status_created (supplier_id, status, created_at),
    KEY ix_sri_document (document_id),
    CONSTRAINT fk_sri_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
    CONSTRAINT fk_sri_document FOREIGN KEY (document_id) REFERENCES stock_documents (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
