SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_approval_workflow_runs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    purchase_invoice_id BIGINT UNSIGNED NOT NULL,
    round INT UNSIGNED NOT NULL,
    settings_revision INT UNSIGNED NOT NULL,
    document_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('pending','approved','rejected','returned','superseded','cancelled','blocked') NOT NULL,
    issues JSON NOT NULL,
    requested_by BIGINT UNSIGNED NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_approval_run_invoice_round (supplier_id, purchase_invoice_id, round),
    UNIQUE KEY uq_purchase_approval_run_supplier (supplier_id, id),
    CONSTRAINT fk_purchase_approval_run_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_purchase_approval_run_invoice FOREIGN KEY (purchase_invoice_id) REFERENCES purchase_invoices(id) ON DELETE CASCADE,
    CONSTRAINT fk_purchase_approval_run_requester FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_approval_workflow_groups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    workflow_run_id BIGINT UNSIGNED NOT NULL,
    group_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    stage SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    quorum_mode ENUM('any','all') NOT NULL,
    dimension_value_id BIGINT UNSIGNED NULL,
    amount_czk DECIMAL(15,2) NULL,
    fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    participants JSON NOT NULL,
    decisions JSON NOT NULL DEFAULT '[]',
    rule_id BIGINT UNSIGNED NULL,
    rule_name VARCHAR(160) NOT NULL,
    status ENUM('queued','active','approved','rejected','returned','cancelled') NOT NULL,
    reused_from_group_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_purchase_approval_group_key (supplier_id, workflow_run_id, group_key),
    UNIQUE KEY uq_purchase_approval_group_supplier (supplier_id, id),
    KEY idx_purchase_approval_group_stage (supplier_id, workflow_run_id, status, stage),
    CONSTRAINT fk_purchase_approval_group_run FOREIGN KEY (supplier_id, workflow_run_id)
        REFERENCES purchase_approval_workflow_runs (supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_purchase_approval_group_reuse FOREIGN KEY (reused_from_group_id)
        REFERENCES purchase_approval_workflow_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE purchase_invoice_approvals
    MODIFY COLUMN dimension_value_id BIGINT UNSIGNED NULL,
    MODIFY COLUMN status ENUM('pending','approved','rejected','cancelled','returned') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS workflow_group_id BIGINT UNSIGNED NULL,
    ADD UNIQUE KEY IF NOT EXISTS uq_pia_workflow_group_approver (workflow_group_id, approver_user_id),
    ADD CONSTRAINT fk_pia_workflow_group FOREIGN KEY IF NOT EXISTS (supplier_id, workflow_group_id)
        REFERENCES purchase_approval_workflow_groups (supplier_id, id) ON DELETE CASCADE;
