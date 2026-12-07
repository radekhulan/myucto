-- Starší rychlé účtenky bez EET mohly zaúčtovat hotovost bez platební události.
-- Doplňujeme pouze doložené vazby na již zaúčtovaný PPD a existující úhradu.
-- Nezakládáme účetní zápisy, úhrady ani záznamy EET.

DROP TEMPORARY TABLE IF EXISTS tmp_quick_receipt_cash_backfill;
CREATE TEMPORARY TABLE tmp_quick_receipt_cash_backfill (
    receipt_id BIGINT UNSIGNED PRIMARY KEY,
    supplier_id INT UNSIGNED NOT NULL,
    invoice_id BIGINT UNSIGNED NOT NULL,
    cash_document_id BIGINT UNSIGNED NOT NULL,
    invoice_payment_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NULL,
    recorded_at DATETIME(6) NOT NULL,
    paid_on DATE NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    public_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
) ENGINE=InnoDB;

START TRANSACTION;

INSERT INTO tmp_quick_receipt_cash_backfill
    (receipt_id, supplier_id, invoice_id, cash_document_id, invoice_payment_id, device_id, created_by,
     recorded_at, paid_on, amount, public_id)
SELECT c.receipt_id, c.supplier_id, c.invoice_id, c.cash_document_id, c.invoice_payment_id, c.device_id, c.created_by,
       c.recorded_at, c.paid_on, c.amount, UUID_v4()
FROM (
    SELECT q.id AS receipt_id, q.supplier_id, i.id AS invoice_id,
           d.id AS cash_document_id, p.id AS invoice_payment_id, device.id AS device_id, q.created_by,
           q.created_at AS recorded_at, p.paid_on, d.total_amount AS amount, q.payment_event_id, q.document_issue_code,
           COUNT(*) OVER (PARTITION BY d.id) AS document_uses,
           COUNT(*) OVER (PARTITION BY p.id) AS payment_uses
    FROM quick_receipts q
    LEFT JOIN quick_receipts original ON original.id = q.parent_receipt_id
         AND original.supplier_id = q.supplier_id AND original.parent_receipt_id IS NULL
    JOIN cash_documents d ON d.id = q.cash_document_id AND d.supplier_id = q.supplier_id
         AND d.doc_type = 'in' AND d.purpose = 'invoice_payment' AND d.status = 'posted'
         AND d.reversal_entry_id IS NULL AND d.currency_code = 'CZK' AND d.total_amount > 0
    JOIN invoices i ON i.id = COALESCE(q.invoice_id, original.invoice_id)
         AND i.id = d.invoice_id AND i.supplier_id = q.supplier_id
    JOIN currencies currency ON currency.id = i.currency_id AND currency.supplier_id = q.supplier_id AND currency.code = 'CZK'
    JOIN invoice_payments p ON p.id = d.invoice_payment_id AND p.invoice_id = i.id AND p.supplier_id = q.supplier_id
         AND p.source = 'cash' AND p.currency = 'CZK' AND p.amount = d.total_amount
    LEFT JOIN eet_devices device ON device.id = q.device_id AND device.supplier_id = q.supplier_id
    WHERE q.channel = 'cash'
) c
WHERE c.payment_event_id IS NULL AND c.document_issue_code IS NULL
  AND c.document_uses = 1 AND c.payment_uses = 1
  AND NOT EXISTS (SELECT 1 FROM payment_event_allocations a WHERE a.cash_document_id = c.cash_document_id)
  AND NOT EXISTS (SELECT 1 FROM payment_event_allocations a WHERE a.invoice_payment_id = c.invoice_payment_id)
  AND NOT EXISTS (
      SELECT 1 FROM payment_events e
      WHERE e.supplier_id = c.supplier_id AND e.idempotency_key = CONCAT('sys:cash-document:', c.cash_document_id)
  );

INSERT INTO payment_events
    (public_id, supplier_id, idempotency_key, request_hash, kind, origin, payment_method, channel,
     contact_context, amount, currency, recorded_at, paid_on, payment_order_status, bank_verification_status,
     accounting_settlement_status, invoice_id, device_id, eet_decision, created_by)
SELECT c.public_id, c.supplier_id, CONCAT('sys:cash-document:', c.cash_document_id),
       SHA2(CONCAT('cash-documents.post', CHAR(10), '{"cash_document_id":', c.cash_document_id, '}'), 256),
       'payment', 'cash_document', 'cash', 'cash', 'in_person', c.amount, 'CZK', c.recorded_at, c.paid_on,
       'settled', 'not_applicable', 'settled', c.invoice_id, c.device_id, 'inactive', c.created_by
FROM tmp_quick_receipt_cash_backfill c;

INSERT INTO payment_event_allocations (supplier_id, payment_event_id, invoice_id, invoice_payment_id, cash_document_id, amount)
SELECT c.supplier_id, e.id, c.invoice_id, c.invoice_payment_id, c.cash_document_id, c.amount
FROM tmp_quick_receipt_cash_backfill c
JOIN payment_events e ON e.public_id = c.public_id AND e.supplier_id = c.supplier_id;

UPDATE quick_receipts q
JOIN tmp_quick_receipt_cash_backfill c ON c.receipt_id = q.id AND c.supplier_id = q.supplier_id
JOIN payment_events e ON e.public_id = c.public_id AND e.supplier_id = c.supplier_id
SET q.payment_event_id = e.id
WHERE q.payment_event_id IS NULL;

COMMIT;

DROP TEMPORARY TABLE tmp_quick_receipt_cash_backfill;
