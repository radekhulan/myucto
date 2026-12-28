-- 2546: Změna účetního roku a vstup do likvidace rozdělí otevřené účetní období. Zápisy po novém konci
-- přejdou do navazujícího období, mzdové zápisy přitom mění jen period_id. Obsah zápisu zůstává neměnný.

SET NAMES utf8mb4;

DELIMITER //

DROP TRIGGER IF EXISTS trg_journal_payroll_immutable_update//

CREATE TRIGGER trg_journal_payroll_immutable_update
BEFORE UPDATE ON journal_entries
FOR EACH ROW
BEGIN
  IF OLD.source_type = 'payroll' AND (
    NEW.period_id = OLD.period_id
    OR NOT (NEW.id <=> OLD.id)
    OR NOT (NEW.supplier_id <=> OLD.supplier_id)
    OR NOT (NEW.entry_date <=> OLD.entry_date)
    OR NOT (NEW.document_date <=> OLD.document_date)
    OR NOT (NEW.document_no <=> OLD.document_no)
    OR NOT (NEW.description <=> OLD.description)
    OR NOT (NEW.source_type <=> OLD.source_type)
    OR NOT (NEW.source_id <=> OLD.source_id)
    OR NOT (NEW.posted_at <=> OLD.posted_at)
    OR NOT (NEW.posted_by <=> OLD.posted_by)
    OR NOT (NEW.reversed_by <=> OLD.reversed_by)
    OR NOT (NEW.row_version <=> OLD.row_version)
    OR NOT (NEW.created_at <=> OLD.created_at)
    OR NOT EXISTS (
      SELECT 1 FROM accounting_periods period
       WHERE period.id = NEW.period_id AND period.supplier_id = OLD.supplier_id
         AND period.status = 'open' AND OLD.entry_date BETWEEN period.starts_on AND period.ends_on
    )
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Payroll journal entries are immutable';
  END IF;
END//

DELIMITER ;
