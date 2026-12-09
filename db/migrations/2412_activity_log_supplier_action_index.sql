-- MyÚčto — index auditního logu podle firmy a akce.
--
-- Seznam bankovních pohybů hledá zápisy zaúčtované automatickým párováním
-- (`bank_match.auto_posted`) jen v záznamech dané firmy. Bez složeného indexu šel
-- dotaz přes `idx_al_action` a četl tyto záznamy všech firem instance.
ALTER TABLE activity_log
    ADD INDEX IF NOT EXISTS idx_al_supplier_action (supplier_id, action);
