ALTER TABLE pos_gastro_order_settlements
    ADD COLUMN IF NOT EXISTS items_json JSON NULL,
    ADD COLUMN IF NOT EXISTS active_order_id BIGINT UNSIGNED
        AS (CASE WHEN released_at IS NULL AND completed_at IS NULL THEN order_id ELSE NULL END) PERSISTENT,
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (supplier_id, order_id, claim_key),
    ADD UNIQUE KEY IF NOT EXISTS uq_gastro_active_settlement (supplier_id, active_order_id);

ALTER TABLE pos_gastro_order_events
    MODIFY COLUMN event_type ENUM('opened', 'appended', 'edited', 'sent', 'ready', 'reopened', 'moved', 'merged', 'split', 'cancelled', 'paid', 'part_paid') NOT NULL;
