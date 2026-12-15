ALTER TABLE price_list_items
  ADD COLUMN IF NOT EXISTS pos_category VARCHAR(80) NULL,
  ADD KEY IF NOT EXISTS idx_price_list_items_pos_category (supplier_id, archived, pos_category, name);
