-- Balíček podkladů k vyúčtování z filtru Deníku (#356): ZIP se soupiskou, originály
-- dokladů a kontrolním seznamem se skládá na pozadí jako úloha import_jobs.
--   journal_document_package … params nesou filtr Deníku, rozsah účtů soupisky
--                              a přístupy uživatele zjištěné při spuštění.
-- Index (created_by, source, status): kontrola „už se připravuje“ hledá rozpracovaný balíček
-- uživatele napříč firmami (jeden souběžný na uživatele), tedy bez supplier_id.
-- Nový index slouží i cizímu klíči fk_ij_user. Jeho automatický index (created_by) MariaDB zahodí
-- sama, výslovně vytvořený (instalace obnovená z dumpu) ale ne, proto DROP INDEX IF EXISTS.
-- MODIFY, ADD INDEX IF NOT EXISTS i DROP INDEX IF EXISTS jsou idempotentní.

SET NAMES utf8mb4;

ALTER TABLE import_jobs
    MODIFY COLUMN source ENUM(
        'idoklad', 'fakturoid', 'pdf_isdoc_inbox', 'pdf_ai', 'monthly_export',
        'document_zip_import', 'document_zip_export', 'document_folder_import',
        'closing_package', 'file_import', 'document_backfill',
        'accounting_setup_analysis', 'accounting_history_reclassification',
        'automation_recommendations', 'scan_attach', 'money_s3_import', 'pohoda_import',
        'premier_import', 'stereo_nx_import', 'money_s3_batch', 'abra_flexi_import', 'myucto_import',
        'journal_rebook', 'bank_bulk', 'bulk_action', 'journal_document_package'
    ) NOT NULL;

ALTER TABLE import_jobs
    ADD INDEX IF NOT EXISTS idx_import_jobs_creator_source (created_by, source, status);

ALTER TABLE import_jobs
    DROP INDEX IF EXISTS fk_ij_user;
