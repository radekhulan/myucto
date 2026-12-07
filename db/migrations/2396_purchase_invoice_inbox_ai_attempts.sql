SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS purchase_invoice_inbox_ai_attempts (
    supplier_id INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    last_attempt_at DATETIME NOT NULL,
    retry_after DATETIME NULL,
    PRIMARY KEY (supplier_id, sha256),
    CONSTRAINT fk_piia_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
