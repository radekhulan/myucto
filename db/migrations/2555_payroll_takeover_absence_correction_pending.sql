-- Zrušení schválené nepřítomnosti v měsíci převzatém z předchozího programu
-- nastavilo příznak čekající opravy mzdy. Převzatý měsíc výpočet ani opravnou
-- revizi nemá, takže příznak neměl co zhasnout a držel roční uzávěrku.
-- Zhasíná se jen tam, kde nepřítomnost leží celá v převzatých měsících.
UPDATE payroll_absences absence
   SET absence.correction_pending = 0,
       absence.row_version = absence.row_version + 1
 WHERE absence.status = 'cancelled'
   AND absence.correction_pending = 1
   AND NOT EXISTS (
       SELECT 1 FROM payroll_runs run
        WHERE run.supplier_id = absence.supplier_id
          AND run.run_kind = 'calculated'
          AND run.status <> 'cancelled'
          AND run.period_start BETWEEN DATE_FORMAT(absence.date_from, '%Y-%m-01') AND absence.date_to
   )
   AND (
       SELECT COUNT(DISTINCT run.period_start) FROM payroll_runs run
        WHERE run.supplier_id = absence.supplier_id
          AND run.run_kind = 'takeover'
          AND run.status <> 'cancelled'
          AND run.period_start BETWEEN DATE_FORMAT(absence.date_from, '%Y-%m-01') AND absence.date_to
   ) = PERIOD_DIFF(DATE_FORMAT(absence.date_to, '%Y%m'), DATE_FORMAT(absence.date_from, '%Y%m')) + 1;
