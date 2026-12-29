-- Uvolnění už uzavřeného pokusu o odeslání po zamítnutí podání úřadem.
--
-- PROČ: ledger pokusů je důkaz, takže dokončený (`completed`) ani propadlý
-- (`expired`) pokus strážce nedovolí přepsat. Zahození zamítnutého podání ale
-- potřebuje, aby pokus přestal blokovat další odeslání. U pokusu s dotaženým
-- protokolem skončilo chybou databáze, u pokusu, který vzdala automatika,
-- sice prošlo, jenže podání dál nešlo poslat žádným kanálem.
--
-- Stav, kód ani text pokusu se nemění. Uvolnění je zvláštní, jednorázově
-- zapsaný údaj: kdy a proč účetní pokus uvolnila.
--
-- Opakované spuštění nic nemění.

SET NAMES utf8mb4;

ALTER TABLE payroll_submission_transport_attempts
  ADD COLUMN IF NOT EXISTS released_at DATETIME NULL
      COMMENT 'Kdy účetní uzavřený pokus uvolnila k novému odeslání (UTC); NULL = neuvolněn'
      AFTER close_error,
  ADD COLUMN IF NOT EXISTS released_reason VARCHAR(500) NULL
      COMMENT 'Proč byl uzavřený pokus uvolněn k novému odeslání'
      AFTER released_at;

ALTER TABLE payroll_submission_transport_attempts
  DROP CONSTRAINT IF EXISTS chk_payroll_transport_attempts_released;

ALTER TABLE payroll_submission_transport_attempts
  ADD CONSTRAINT chk_payroll_transport_attempts_released
    CHECK (
      (released_at IS NULL AND released_reason IS NULL)
      OR (
        released_at IS NOT NULL
        AND released_reason IS NOT NULL
        AND status IN ('completed','failed','expired')
      )
    );

DELIMITER //

DROP TRIGGER IF EXISTS trg_payroll_transport_attempts_update_guard//
CREATE TRIGGER trg_payroll_transport_attempts_update_guard
BEFORE UPDATE ON payroll_submission_transport_attempts
FOR EACH ROW
BEGIN
  IF NOT (NEW.supplier_id <=> OLD.supplier_id)
     OR NOT (NEW.environment <=> OLD.environment)
     OR NOT (NEW.submission_id <=> OLD.submission_id)
     OR NOT (NEW.channel <=> OLD.channel)
     OR NOT (NEW.attempt_no <=> OLD.attempt_no)
     OR NOT (NEW.idempotency_key_hash <=> OLD.idempotency_key_hash)
     OR NOT (NEW.request_sha256 <=> OLD.request_sha256)
     OR NOT (NEW.created_by <=> OLD.created_by)
     OR NOT (NEW.created_at <=> OLD.created_at)
  THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt identity is immutable';
  END IF;

  IF NEW.row_version <> OLD.row_version + 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt row_version must advance by one';
  END IF;

  -- Correlation reference je jednorázové přiřazení: přepsat ji znamená
  -- přehodit důkaz o odeslání na jiné podání.
  IF OLD.correlation_reference IS NOT NULL
     AND NOT (NEW.correlation_reference <=> OLD.correlation_reference)
  THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt correlation reference is single-assignment';
  END IF;

  -- Počitadla jsou důkaz o tom, kolikrát jsme protistranu obtěžovali. Kdyby
  -- směla klesat, dal by se jimi obejít strop pokusů a automatika by se ptala
  -- donekonečna.
  IF NEW.poll_count < OLD.poll_count OR NEW.close_attempts < OLD.close_attempts THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt counters must not decrease';
  END IF;

  IF OLD.closed_at IS NOT NULL AND NOT (NEW.closed_at <=> OLD.closed_at) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt closed_at is single-assignment';
  END IF;

  IF OLD.released_at IS NOT NULL
     AND (NOT (NEW.released_at <=> OLD.released_at)
          OR NOT (NEW.released_reason <=> OLD.released_reason))
  THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt release is single-assignment';
  END IF;

  -- Propadlý pokus smí přijmout jen záznam o uvolnění k novému odeslání.
  IF OLD.status = 'expired'
     AND (
       OLD.released_at IS NOT NULL
       OR NEW.released_at IS NULL
       OR NOT (NEW.status <=> OLD.status)
       OR NOT (NEW.correlation_reference <=> OLD.correlation_reference)
       OR NOT (NEW.response_http_status <=> OLD.response_http_status)
       OR NOT (NEW.error_code <=> OLD.error_code)
       OR NOT (NEW.error_message <=> OLD.error_message)
       OR NOT (NEW.next_retry_at <=> OLD.next_retry_at)
       OR NOT (NEW.poll_count <=> OLD.poll_count)
       OR NOT (NEW.last_polled_at <=> OLD.last_polled_at)
       OR NOT (NEW.last_poll_error <=> OLD.last_poll_error)
       OR NOT (NEW.sent_at <=> OLD.sent_at)
       OR NOT (NEW.completed_at <=> OLD.completed_at)
       OR NOT (NEW.closed_at <=> OLD.closed_at)
       OR NOT (NEW.close_attempts <=> OLD.close_attempts)
       OR NOT (NEW.close_error <=> OLD.close_error)
     )
  THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'terminal transport attempt cannot be reopened';
  END IF;

  -- Dokončený pokus smí přijmout jen doklad o uzavření transakce u VREP (a jeho
  -- neúspěšné pokusy) a záznam o uvolnění k novému odeslání. Uzavírá se až po
  -- dotažení protokolu, takže dřív než tady se ten doklad nemá kam zapsat.
  IF OLD.status = 'completed' THEN
    IF NOT (NEW.status <=> OLD.status)
       OR NOT (NEW.correlation_reference <=> OLD.correlation_reference)
       OR NOT (NEW.response_http_status <=> OLD.response_http_status)
       OR NOT (NEW.error_code <=> OLD.error_code)
       OR NOT (NEW.error_message <=> OLD.error_message)
       OR NOT (NEW.sent_at <=> OLD.sent_at)
       OR NOT (NEW.completed_at <=> OLD.completed_at)
       OR NOT (NEW.poll_count <=> OLD.poll_count)
       OR NOT (NEW.last_polled_at <=> OLD.last_polled_at)
       OR NOT (NEW.last_poll_error <=> OLD.last_poll_error)
    THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'completed transport attempt accepts only the closing record';
    END IF;
  END IF;

  -- Jednou odeslaný pokus zůstává odeslaný. Bez tohohle šlo pokus vrátit
  -- z 'sent' na 'prepared' a vynulovat sent_at, čímž zmizel důkaz o tom,
  -- že zpráva u ČSSZ byla. Ledger, který smí zapomenout odeslání, není
  -- ledger, ale stavová proměnná.
  IF OLD.sent_at IS NOT NULL AND NOT (NEW.sent_at <=> OLD.sent_at) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt sent_at is single-assignment';
  END IF;

  IF OLD.status <> 'prepared' AND NEW.status = 'prepared' THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'transport attempt cannot return to prepared';
  END IF;
END//

DELIMITER ;
