SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS payment_gateway_name VARCHAR(80) NULL
  AFTER default_rounding_mode;

ALTER TABLE recurring_invoice_templates
  MODIFY COLUMN payment_method
    ENUM('bank_transfer','card','cash','other','card_online')
    NOT NULL DEFAULT 'bank_transfer';
