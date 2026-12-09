-- Opakované interní doklady (Účetnictví → Interní doklady → Opakování).
--
-- Rozvrh drží šablonu dokladu (druh, popis, partner, řádky kontace) a termíny: četnost,
-- den v měsíci (31 = poslední den měsíce), od-do. Denní úloha
-- `cron-generate-internal-documents` z něj zakládá doklady s datem do dneška: koncept
-- (`mode = draft`), nebo rovnou zaúčtovaný doklad (`mode = post`). Když zaúčtování selže
-- (zamčené období, neaktivní účet), doklad zůstane konceptem a důvod nese `last_error`.
--
-- Výskyt je idempotenční klíč (rozvrh + pořadí termínu): opakovaný běh úlohy ani souběh
-- s ručním „Vytvořit teď“ stejný termín nezaloží dvakrát. Smazaný koncept smaže i výskyt,
-- `next_index` se ale nevrací, takže smazaný termín nevznikne znovu.
--
-- `internal_document_schedule_dismissals` = návrhy „Udělat z toho opakovaný doklad“,
-- které účetní odmítla. Klíč je otisk podpisu zápisů (účty MD/D a popis), takže stejný
-- vzor se už nenabídne, jiný ano.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS internal_document_schedules (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id        INT UNSIGNED NOT NULL,
  source_document_id BIGINT UNSIGNED NULL,
  name               VARCHAR(255) NOT NULL,
  frequency          ENUM('monthly','quarterly','yearly') NOT NULL,
  day_of_month       TINYINT UNSIGNED NOT NULL,
  starts_on          DATE NOT NULL,
  ends_on            DATE NULL,
  next_index         INT UNSIGNED NOT NULL DEFAULT 0,
  mode               ENUM('draft','post') NOT NULL DEFAULT 'draft',
  status             ENUM('active','paused') NOT NULL DEFAULT 'active',
  template_json      LONGTEXT NOT NULL,
  last_run_at        DATETIME NULL,
  last_error         VARCHAR(500) NULL,
  created_by         BIGINT UNSIGNED NULL,
  created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_internal_document_schedule_tenant (id, supplier_id),
  KEY idx_internal_document_schedule_status (supplier_id, status, id),
  KEY idx_internal_document_schedule_due (status, starts_on),
  KEY idx_internal_document_schedule_source (supplier_id, source_document_id),
  CONSTRAINT fk_internal_document_schedule_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_internal_document_schedule_source FOREIGN KEY (source_document_id)
    REFERENCES internal_documents(id) ON DELETE SET NULL,
  CONSTRAINT fk_internal_document_schedule_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_internal_document_schedule_day CHECK (day_of_month BETWEEN 1 AND 31),
  CONSTRAINT chk_internal_document_schedule_template CHECK (JSON_VALID(template_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS internal_document_schedule_occurrences (
  id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  supplier_id          INT UNSIGNED NOT NULL,
  schedule_id          BIGINT UNSIGNED NOT NULL,
  occurrence_index     INT UNSIGNED NOT NULL,
  occurs_on            DATE NOT NULL,
  internal_document_id BIGINT UNSIGNED NOT NULL,
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_internal_document_occurrence (schedule_id, occurrence_index),
  UNIQUE KEY uq_internal_document_occurrence_doc (internal_document_id),
  KEY idx_internal_document_occurrence_supplier (supplier_id, schedule_id, occurs_on),
  CONSTRAINT fk_internal_document_occurrence_schedule FOREIGN KEY (schedule_id, supplier_id)
    REFERENCES internal_document_schedules(id, supplier_id) ON DELETE CASCADE,
  CONSTRAINT fk_internal_document_occurrence_doc FOREIGN KEY (internal_document_id, supplier_id)
    REFERENCES internal_documents(id, supplier_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS internal_document_schedule_dismissals (
  supplier_id  INT UNSIGNED NOT NULL,
  signature    CHAR(40) NOT NULL,
  dismissed_by BIGINT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (supplier_id, signature),
  CONSTRAINT fk_internal_document_dismissal_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
  CONSTRAINT fk_internal_document_dismissal_user FOREIGN KEY (dismissed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
