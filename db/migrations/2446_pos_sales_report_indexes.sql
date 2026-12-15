ALTER TABLE quick_receipts
    ADD INDEX IF NOT EXISTS ix_quick_receipts_payment_event (supplier_id, payment_event_id, id);

ALTER TABLE invoices
    ADD INDEX IF NOT EXISTS ix_invoices_type_paid_date (supplier_id, invoice_type, status, paid_at, id);
