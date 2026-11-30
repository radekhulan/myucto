-- MyÚčto — sdílený disk rozděluje příchozí doklady do firem podle odběratele.
--
-- Doklad z cloudu jde do firmy, které patří IČO nebo DIČ odběratele, pokud do ní smí
-- zapisovat příchozí doklady uživatel, který rozdělování zapnul (`distribute_user_id`,
-- NULL = vypnuto). Oprávnění se neukládají, ověřují se při každém stažení.

SET NAMES utf8mb4;

ALTER TABLE purchase_invoice_cloud_settings
  ADD COLUMN IF NOT EXISTS distribute_user_id BIGINT UNSIGNED NULL AFTER paused;

ALTER TABLE purchase_invoice_cloud_settings
  ADD CONSTRAINT fk_pi_cloud_settings_distribute_user FOREIGN KEY IF NOT EXISTS (distribute_user_id)
    REFERENCES users(id) ON DELETE SET NULL;

-- Firma, ve které podání z cloudu skutečně je (rozdělení nebo ruční přesun).
-- NULL = firma sdíleného disku. Archivace souboru v cloudu podle ní najde originál.
ALTER TABLE purchase_invoice_cloud_items
  ADD COLUMN IF NOT EXISTS target_supplier_id INT UNSIGNED NULL AFTER submission_id,
  ADD INDEX IF NOT EXISTS idx_pi_cloud_target_supplier (target_supplier_id);

ALTER TABLE purchase_invoice_cloud_items
  ADD CONSTRAINT fk_pi_cloud_target_supplier FOREIGN KEY IF NOT EXISTS (target_supplier_id)
    REFERENCES supplier(id) ON DELETE SET NULL;
