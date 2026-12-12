CREATE TABLE IF NOT EXISTS portfolio_agenda_rules (
    supplier_id INT UNSIGNED NOT NULL,
    agenda_code VARCHAR(32) NOT NULL,
    effective_from DATE NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    cadence ENUM('monthly','quarterly','yearly') NOT NULL,
    reminder_days TINYINT UNSIGNED NOT NULL DEFAULT 7,
    default_deadline_days SMALLINT UNSIGNED NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (supplier_id, agenda_code, effective_from),
    CONSTRAINT fk_portfolio_agenda_rule_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
    CONSTRAINT chk_portfolio_agenda_reminder CHECK (reminder_days <= 60),
    CONSTRAINT chk_portfolio_agenda_default_deadline CHECK (default_deadline_days IS NULL OR default_deadline_days BETWEEN 1 AND 365)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_permissions (role_id, permission_key, access_level)
SELECT id, 'dashboard.portfolio.agendas', 2
  FROM roles WHERE system_key IN ('admin', 'admin_plus', 'accountant');

CREATE TABLE IF NOT EXISTS portfolio_agenda_periods (
    supplier_id INT UNSIGNED NOT NULL,
    agenda_code VARCHAR(32) NOT NULL,
    period_start DATE NOT NULL,
    cadence ENUM('monthly','quarterly','yearly') NOT NULL,
    manual_status ENUM('waiting','in_progress','ready','submitted','done') NULL,
    deadline_override DATE NULL,
    deadline_reason VARCHAR(255) NULL,
    note VARCHAR(1000) NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (supplier_id, agenda_code, period_start, cadence),
    KEY idx_portfolio_agenda_period_range (supplier_id, period_start),
    CONSTRAINT fk_portfolio_agenda_period_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
