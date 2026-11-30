-- MyÚčto — opravená verze přijaté faktury ve frontě příchozích dokladů.
--
-- Dodavatel někdy pošle opravenou fakturu se stejným číslem i datem. Vytěžení ji
-- pozná podle jiných částek a podání nechá ve frontě s odkazem na původní doklad,
-- místo aby ji tiše vyhodnotilo jako duplicitu.

SET NAMES utf8mb4;

ALTER TABLE purchase_invoice_submissions
  ADD COLUMN IF NOT EXISTS conflict_purchase_invoice_id BIGINT UNSIGNED NULL AFTER purchase_invoice_id,
  ADD INDEX IF NOT EXISTS idx_pi_submission_conflict (conflict_purchase_invoice_id);

ALTER TABLE purchase_invoice_submissions
  ADD CONSTRAINT fk_pi_submission_conflict_invoice FOREIGN KEY IF NOT EXISTS (conflict_purchase_invoice_id)
    REFERENCES purchase_invoices(id) ON DELETE SET NULL;
