CREATE TABLE IF NOT EXISTS payroll_daily_plan_import_rows (
  supplier_id INT UNSIGNED NOT NULL,
  employment_id BIGINT UNSIGNED NOT NULL,
  work_on DATE NOT NULL,
  row_kind ENUM('shift','vacation','employee_obstacle','dpn','ocr','unpaid_leave','holiday') NOT NULL,
  payload_hash BINARY(32) NOT NULL,
  record_id BIGINT UNSIGNED NULL,
  note VARCHAR(1000) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (supplier_id, employment_id, work_on, row_kind),
  CONSTRAINT fk_daily_plan_import_employment FOREIGN KEY (supplier_id, employment_id)
    REFERENCES payroll_employments (supplier_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
