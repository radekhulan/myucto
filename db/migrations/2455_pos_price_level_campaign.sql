ALTER TABLE stock_price_levels
    ADD COLUMN IF NOT EXISTS pos_campaign_name VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS pos_campaign_from DATE NULL,
    ADD COLUMN IF NOT EXISTS pos_campaign_to DATE NULL;
