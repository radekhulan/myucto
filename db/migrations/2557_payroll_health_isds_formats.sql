-- Volba formátu přílohy datové zprávy pro zdravotní pojišťovnu.
--
-- PROČ: u části pojišťoven není od 1. 1. 2027 jednoznačné, zda datovou
-- schránkou čekají PDF, XML, nebo obojí. Výchozí formát i povolené možnosti
-- určuje katalog v aplikaci, tady je jen odchylka zvolená firmou. Chybějící
-- řádek = výchozí formát pojišťovny.
--
-- Opakované spuštění nic nemění.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS payroll_health_isds_formats (
  supplier_id        INT UNSIGNED NOT NULL,
  insurer_code       CHAR(3) NOT NULL,
  attachment_format  VARCHAR(20) NOT NULL,
  updated_by         INT UNSIGNED NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (supplier_id, insurer_code),
  CONSTRAINT fk_payroll_health_isds_formats_supplier
    FOREIGN KEY (supplier_id) REFERENCES supplier (id) ON DELETE CASCADE,
  CONSTRAINT chk_payroll_health_isds_formats_format
    CHECK (attachment_format IN ('xml', 'text_pdf', 'text_pdf_and_xml'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
