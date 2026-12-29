ALTER TABLE invoices
    ADD COLUMN IF NOT EXISTS is_consumer_sale TINYINT(1) NOT NULL DEFAULT 0 AFTER is_simplified;
