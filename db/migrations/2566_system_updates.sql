-- Historie aktualizací aplikace, upozornění na ně a automatická aktualizace (Systém → Aktualizace).
--
-- PROČ: stav poslední aktualizace držel jediný soubor ve storage/, takže nešlo dohledat, z které
-- verze se kdy přecházelo, kdo aktualizaci spustil a jak dopadla. Doručení upozornění se eviduje
-- po příjemcích, aby se opakovala jen nepovedená a nikdo nedostal tutéž zprávu dvakrát.
--
-- Tabulky jsou za celou instalaci, ne za firmu.
-- Idempotence: CREATE TABLE IF NOT EXISTS, INSERT IGNORE.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS system_update_runs (
  id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  from_version       VARCHAR(20)  NOT NULL,
  target_version     VARCHAR(20)  NOT NULL,
  result_version     VARCHAR(20)  NULL COMMENT 'verze skutečně běžící po dokončení',
  method             ENUM('manual','automatic','external') NOT NULL COMMENT 'external = nasazeno mimo aplikaci',
  environment        ENUM('docker','native') NOT NULL,
  status             ENUM('running','success','failed','unknown','cancelled') NOT NULL DEFAULT 'running',
  requested_by       BIGINT UNSIGNED NULL,
  requested_by_email VARCHAR(190) NULL,
  message            TEXT NULL,
  started_at         DATETIME NOT NULL,
  finished_at        DATETIME NULL,
  KEY idx_sur_started (started_at),
  KEY idx_sur_status (status),
  CONSTRAINT fk_sur_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_update_settings (
  id                    TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  notify_available      TINYINT(1) NOT NULL DEFAULT 0,
  notify_manual_success TINYINT(1) NOT NULL DEFAULT 0,
  notify_auto_success   TINYINT(1) NOT NULL DEFAULT 0,
  notify_failed         TINYINT(1) NOT NULL DEFAULT 0,
  recipients            TEXT NOT NULL COMMENT 'JSON pole e-mailových adres',
  locale                ENUM('cs','en') NOT NULL DEFAULT 'cs',
  auto_enabled          TINYINT(1) NOT NULL DEFAULT 0,
  auto_time             CHAR(5) NOT NULL DEFAULT '02:30' COMMENT 'místní čas aplikace HH:MM',
  auto_last_date        DATE NULL COMMENT 'den posledního pokusu, nejvýš jeden denně',
  auto_last_at          DATETIME NULL,
  auto_last_result      VARCHAR(40) NULL,
  auto_last_message     TEXT NULL,
  updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_update_settings (id, recipients) VALUES (1, '[]');

CREATE TABLE IF NOT EXISTS system_update_notifications (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_key       VARCHAR(80)  NOT NULL COMMENT 'available:<verze> | run:<id> | resend:<id>:<náhodný klíč>',
  event           ENUM('available','manual_success','auto_success','failed') NOT NULL,
  run_id          BIGINT UNSIGNED NULL,
  target_version  VARCHAR(20)  NOT NULL,
  recipient       VARCHAR(190) NOT NULL,
  locale          ENUM('cs','en') NOT NULL DEFAULT 'cs',
  status          ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NOT NULL,
  claimed_at      DATETIME NULL,
  sent_at         DATETIME NULL,
  last_error      TEXT NULL,
  created_at      DATETIME NOT NULL,
  UNIQUE KEY uq_sun_event_recipient (event_key, recipient),
  KEY idx_sun_due (status, next_attempt_at),
  KEY idx_sun_run (run_id),
  CONSTRAINT fk_sun_run FOREIGN KEY (run_id) REFERENCES system_update_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stávající uživatelé uvidí „Co je nového“ od poslední verze bez této funkce.
-- Nový uživatel začíná bez upozornění, klíč mu založí aplikace při prvním dotazu.
INSERT IGNORE INTO user_preferences (user_id, pref_key, payload)
SELECT id, 'whats_new.seen', '{"version":"7.18.3"}' FROM users;
