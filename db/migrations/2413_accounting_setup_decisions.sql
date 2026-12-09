-- Asistent nastavení účetnictví: postupné schvalování a bezpečné návrhy.
-- Jeden běh analýzy může mít víc schválených balíků (účetní schvaluje po skupinách),
-- proto unikátní klíč na run_id mizí. Cizí klíč na run_id dostane vlastní index dřív,
-- než se unikátní klíč zruší. Příznak is_safe označí návrh, který jde předvybrat
-- a připomenout na nástěnce (z historie, shoda aspoň 95 %, aspoň 5 dokladů, nedávný).

ALTER TABLE accounting_setup_rule_bundles
  ADD KEY IF NOT EXISTS idx_accounting_setup_bundle_run (run_id, id);
ALTER TABLE accounting_setup_rule_bundles
  DROP INDEX IF EXISTS uq_accounting_setup_bundle_run;

ALTER TABLE accounting_setup_proposals
  ADD COLUMN IF NOT EXISTS is_safe TINYINT(1) NOT NULL DEFAULT 0 AFTER affected_amount;
ALTER TABLE accounting_setup_proposals
  ADD KEY IF NOT EXISTS idx_accounting_setup_proposal_decision (supplier_id, decision, proposal_type);
