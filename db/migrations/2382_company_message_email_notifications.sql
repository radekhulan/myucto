ALTER TABLE company_message_topics
    ADD COLUMN IF NOT EXISTS notify_by_email TINYINT(1) NOT NULL DEFAULT 1;
