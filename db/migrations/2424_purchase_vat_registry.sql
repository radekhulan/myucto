ALTER TABLE purchase_invoices
    ADD COLUMN IF NOT EXISTS payment_registry_check JSON NULL;

ALTER TABLE payment_order_items
    ADD COLUMN IF NOT EXISTS vat_security_payment TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS vat_risk_confirmed TINYINT(1) NOT NULL DEFAULT 0;
