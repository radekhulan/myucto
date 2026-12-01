-- QR doklad má vlastní řadu revizí vedle běžného PDF a bankovního souboru.
ALTER TABLE payroll_payment_exports
    MODIFY COLUMN export_format ENUM('abo','sepa','csv','pdf','manual','pdf_qr') NOT NULL;

DELIMITER //

CREATE OR REPLACE TRIGGER trg_payroll_payment_export_validate_insert
BEFORE INSERT ON payroll_payment_exports
FOR EACH ROW
BEGIN
  DECLARE batch_snapshot_hash CHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
  DECLARE batch_export_format VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
  DECLARE batch_currency CHAR(3) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
  DECLARE previous_batch_id BIGINT UNSIGNED DEFAULT NULL;
  DECLARE previous_export_format VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL;
  DECLARE previous_revision_no INT UNSIGNED DEFAULT NULL;

  SELECT batch.snapshot_hash, batch.export_format, batch.currency_code
    INTO batch_snapshot_hash, batch_export_format, batch_currency
    FROM payroll_payment_batches batch
   WHERE batch.supplier_id = NEW.supplier_id
     AND batch.id = NEW.batch_id;

  IF batch_snapshot_hash IS NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Payroll payment export batch does not belong to supplier';
  END IF;
  IF NEW.source_snapshot_hash <> batch_snapshot_hash THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Payroll payment export source snapshot differs from batch';
  END IF;
  IF NEW.export_format <> batch_export_format AND NEW.export_format <> 'pdf'
     AND NOT (NEW.export_format = 'pdf_qr' AND batch_export_format = 'abo' AND batch_currency = 'CZK') THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Payroll payment export format differs from batch';
  END IF;
  IF NEW.storage_key <> NEW.file_sha256 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Payroll payment export content address is invalid';
  END IF;

  IF NEW.export_revision_no = 1 THEN
    IF NEW.supersedes_export_id IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payroll payment export first revision cannot supersede another export';
    END IF;
  ELSE
    IF NEW.supersedes_export_id IS NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payroll payment export revision requires its predecessor';
    END IF;

    SELECT previous.batch_id,
           previous.export_format,
           previous.export_revision_no
      INTO previous_batch_id,
           previous_export_format,
           previous_revision_no
      FROM payroll_payment_exports previous
     WHERE previous.supplier_id = NEW.supplier_id
       AND previous.id = NEW.supersedes_export_id;

    IF previous_batch_id IS NULL
      OR previous_batch_id <> NEW.batch_id
      OR previous_export_format <> NEW.export_format
      OR previous_revision_no + 1 <> NEW.export_revision_no
    THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payroll payment export revision chain is inconsistent';
    END IF;
  END IF;
END//

DELIMITER ;
