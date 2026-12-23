-- Cenové nabídky převzaté z iDokladu (SalesOrders) si pamatují své ID ze zdroje, aby
-- opakovaný import už přenesenou nabídku přeskočil (stejně jako faktury, viz 0028).
SET NAMES utf8mb4;

ALTER TABLE sales_quotes
  ADD COLUMN IF NOT EXISTS idoklad_id BIGINT UNSIGNED NULL
      COMMENT 'SalesOrder.Id z iDoklad API v3 (dedup pro re-import)'
      AFTER quote_number,
  ADD UNIQUE KEY IF NOT EXISTS uq_sales_quote_idoklad (supplier_id, idoklad_id);
