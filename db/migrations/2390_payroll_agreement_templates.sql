CREATE TABLE IF NOT EXISTS payroll_agreement_templates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    name VARCHAR(120) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    relation_type ENUM('dpp', 'dpc') NOT NULL,
    remuneration_type ENUM('hourly', 'monthly') NOT NULL,
    hourly_rate_minor INT UNSIGNED NULL,
    monthly_gross_minor INT UNSIGNED NULL,
    weekly_hours DECIMAL(5,2) NULL,
    work_place VARCHAR(255) NULL,
    regular_workplace VARCHAR(255) NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payroll_agreement_template_name (supplier_id, relation_type, name),
    CONSTRAINT fk_payroll_agreement_template_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
    CONSTRAINT chk_payroll_agreement_template_hours CHECK (weekly_hours IS NULL OR weekly_hours BETWEEN 0.01 AND 168.00),
    CONSTRAINT chk_payroll_agreement_template_pay CHECK (
        (remuneration_type = 'hourly' AND hourly_rate_minor IS NOT NULL AND hourly_rate_minor BETWEEN 1 AND 1000000000 AND monthly_gross_minor IS NULL)
        OR (remuneration_type = 'monthly' AND hourly_rate_minor IS NULL AND monthly_gross_minor IS NOT NULL AND monthly_gross_minor <= 1000000000)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
