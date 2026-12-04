ALTER TABLE company_message_contexts
    MODIFY COLUMN target_kind ENUM('document', 'purchase_invoice', 'incoming_document', 'document_request', 'bank_transaction', 'sales_invoice') NOT NULL;
