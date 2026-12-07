ALTER TABLE payment_events
    ADD COLUMN IF NOT EXISTS sale_payment_at DATETIME(6)
        AS (COALESCE(received_at, ordered_at, recorded_at)) VIRTUAL,
    ADD INDEX IF NOT EXISTS ix_payment_events_sale_payment (supplier_id, sale_payment_at, id),
    ADD INDEX IF NOT EXISTS ix_payment_events_device_sale_payment (supplier_id, device_id, sale_payment_at, id);
