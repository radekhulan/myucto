-- MyÚčto — raw jistota AI návrhů a úklid zbytečné práce AI fronty.
--
-- 1) Raw jistota (jistota modelu 0–1, resp. podíl hlasů sousedů u KNN). Sloupec
--    `confidence` dál drží škálovanou hodnotu se stropem 0,40, která AI návrhy drží pod
--    prahy automatiky i filtrem hromadného schválení. Existující řádky se dopočtou:
--    LLM i KNN ukládaly 0,40 × raw, takže raw = confidence / 0,40.
-- 2) Čekající AI návrhy na pohybech, které se v MyÚčtu účtovat nebudou (firma účetnictví
--    nevede, pohyb je před jeho začátkem), se uzavřou jako nahrazené a jejich joby
--    přeskočí. Podmínka zrcadlí AiAccountingScope: firma vede účetnictví, když má
--    dokončenou/běžící aktivaci nebo aspoň jeden zápis v deníku; začátek je
--    accounting_starts_on, jinak začátek období založeného nastavením.
-- 3) Joby firem s vypnutou AI (worker je nezpracuje, jen visí a budí cron) → skipped.
-- 4) Čekající návrhy a joby klasifikace u přijatých faktur, které už nejsou koncept
--    (návrh přišel po rozhodnutí a UI ho neukáže) → nahrazené / skipped.
-- Vše je idempotentní: každý krok mění jen řádky, které ještě nejsou v cílovém stavu.

ALTER TABLE bank_posting_suggestions
    ADD COLUMN IF NOT EXISTS ai_raw_confidence DECIMAL(3,2) NULL AFTER ai_prompt_version;

ALTER TABLE ai_suggestions
    ADD COLUMN IF NOT EXISTS raw_confidence DECIMAL(3,2) NULL AFTER confidence;

UPDATE bank_posting_suggestions
   SET ai_raw_confidence = LEAST(1.00, ROUND(confidence / 0.40, 2))
 WHERE source IN ('knn', 'llm') AND ai_raw_confidence IS NULL AND confidence IS NOT NULL;

UPDATE ai_suggestions
   SET raw_confidence = LEAST(1.00, ROUND(confidence / 0.40, 2))
 WHERE raw_confidence IS NULL;

UPDATE bank_posting_suggestions bps
  JOIN bank_transactions bt ON bt.id = bps.bank_transaction_id
  JOIN supplier s ON s.id = bps.supplier_id
   SET bps.status = 'superseded'
 WHERE bps.status = 'pending' AND bps.source IN ('knn', 'llm')
   AND (
        (s.accounting_activation_status NOT IN ('completed', 'running')
         AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.supplier_id = s.id))
     OR bt.posted_at < COALESCE(s.accounting_starts_on, (
            SELECT MIN(ap.starts_on) FROM accounting_periods ap
             WHERE ap.supplier_id = s.id AND ap.created_reason = 'setup'
        ), '0001-01-01')
   );

UPDATE ai_jobs j
  JOIN bank_transactions bt ON bt.id = j.entity_id
  JOIN supplier s ON s.id = j.supplier_id
   SET j.status = 'skipped', j.finished_at = NOW(),
       j.last_error = IF(s.accounting_activation_status NOT IN ('completed', 'running')
                         AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.supplier_id = s.id),
                         'accounting_not_active', 'before_accounting_start')
 WHERE j.status = 'queued' AND j.job_type = 'classify_bank_tx' AND j.entity_type = 'bank_transaction'
   AND (
        (s.accounting_activation_status NOT IN ('completed', 'running')
         AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.supplier_id = s.id))
     OR bt.posted_at < COALESCE(s.accounting_starts_on, (
            SELECT MIN(ap.starts_on) FROM accounting_periods ap
             WHERE ap.supplier_id = s.id AND ap.created_reason = 'setup'
        ), '0001-01-01')
   );

UPDATE ai_jobs j
  JOIN supplier s ON s.id = j.supplier_id
   SET j.status = 'skipped', j.finished_at = NOW(), j.last_error = 'ai_disabled'
 WHERE j.status = 'queued' AND s.ai_assist_enabled = 0;

UPDATE ai_suggestions ais
  JOIN purchase_invoices pi ON pi.id = ais.entity_id AND pi.supplier_id = ais.supplier_id
   SET ais.status = 'superseded'
 WHERE ais.status = 'pending' AND ais.entity_type = 'purchase_invoice' AND pi.status <> 'draft';

UPDATE ai_jobs j
  JOIN purchase_invoices pi ON pi.id = j.entity_id AND pi.supplier_id = j.supplier_id
   SET j.status = 'skipped', j.finished_at = NOW(), j.last_error = 'not_draft'
 WHERE j.status = 'queued' AND j.job_type = 'classify_purchase' AND j.entity_type = 'purchase_invoice'
   AND pi.status <> 'draft';

-- Nápověda u nezaúčtovaného pohybu („zúčtovací případ, spárujte s dokladem") čte
-- výsledek AI úlohy podle pohybu; bez indexu by procházela všechny úlohy firmy.
ALTER TABLE ai_jobs ADD INDEX IF NOT EXISTS idx_aij_entity (supplier_id, entity_type, entity_id);
