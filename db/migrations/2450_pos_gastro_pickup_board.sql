ALTER TABLE pos_gastro_kitchen_tickets
    ADD INDEX IF NOT EXISTS ix_gastro_pickup_ready (supplier_id, status, ready_at, id);
