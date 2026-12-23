CREATE TABLE IF NOT EXISTS procurement_approval_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL,
    status ENUM('pending','approved','rejected','returned','blocked','superseded') NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    snapshot JSON NOT NULL,
    plan JSON NOT NULL,
    issues JSON NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_procurement_run_supplier (supplier_id, id),
    UNIQUE KEY uq_procurement_run_round (supplier_id, document_id, round),
    CONSTRAINT fk_procurement_run_document FOREIGN KEY (supplier_id, document_id) REFERENCES procurement_documents (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS procurement_approval_groups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    group_key VARCHAR(120) NOT NULL,
    stage SMALLINT UNSIGNED NOT NULL,
    status ENUM('queued','active','approved','rejected','returned','cancelled') NOT NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reused_from_group_id BIGINT UNSIGNED NULL,
    details JSON NOT NULL,
    decisions JSON NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_procurement_group_supplier (supplier_id, id),
    UNIQUE KEY uq_procurement_approval_group (supplier_id, run_id, group_key),
    KEY idx_procurement_group_stage (supplier_id, run_id, stage, id),
    CONSTRAINT fk_procurement_group_run FOREIGN KEY (supplier_id, run_id) REFERENCES procurement_approval_runs (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS procurement_approval_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    approver_id BIGINT UNSIGNED NOT NULL,
    valid_until DATE NULL,
    status ENUM('pending','approved','rejected','returned','cancelled') NOT NULL DEFAULT 'pending',
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at DATETIME NULL,
    comment VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_procurement_approval_task (supplier_id, group_id, approver_id),
    KEY idx_procurement_task_inbox (supplier_id, approver_id, status, id),
    KEY idx_procurement_task_run (supplier_id, run_id, status),
    CONSTRAINT fk_procurement_task_group FOREIGN KEY (supplier_id, group_id) REFERENCES procurement_approval_groups (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE procurement_approval_runs
    ADD INDEX IF NOT EXISTS idx_procurement_run_revision (supplier_id, document_id, revision, status);

ALTER TABLE purchase_approval_workflow_runs ADD COLUMN IF NOT EXISTS procurement_match JSON NULL;
