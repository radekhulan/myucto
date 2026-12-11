CREATE TABLE IF NOT EXISTS mobile_oidc_unlinked_identities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    secret_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('identity','retry') CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    code_challenge CHAR(43) CHARACTER SET ascii COLLATE ascii_bin NULL,
    app_id VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    issuer VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    email VARCHAR(190) NULL,
    display_name VARCHAR(190) NULL,
    expires_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_mobile_oidc_unlinked_secret (secret_hash),
    KEY ix_mobile_oidc_unlinked_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
