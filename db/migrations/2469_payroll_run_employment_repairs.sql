CREATE TABLE IF NOT EXISTS payroll_run_employment_repairs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    run_id BIGINT UNSIGNED NOT NULL,
    revision_id BIGINT UNSIGNED NOT NULL,
    employment_id BIGINT UNSIGNED NOT NULL,
    opened_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    active_key TINYINT GENERATED ALWAYS AS (IF(closed_at IS NULL, 1, NULL)) STORED,
    UNIQUE KEY uq_payroll_run_employment_repair_active (supplier_id, run_id, active_key),
    KEY idx_payroll_run_employment_repair_revision (supplier_id, revision_id),
    KEY idx_payroll_run_employment_repair_employment (supplier_id, employment_id),
    CONSTRAINT fk_payroll_run_employment_repair_run
      FOREIGN KEY (supplier_id, run_id) REFERENCES payroll_runs (supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_payroll_run_employment_repair_revision
      FOREIGN KEY (supplier_id, revision_id) REFERENCES payroll_run_revisions (supplier_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_payroll_run_employment_repair_employment
      FOREIGN KEY (supplier_id, employment_id) REFERENCES payroll_employments (supplier_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
