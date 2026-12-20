ALTER TABLE stock_document_lines
  ADD INDEX IF NOT EXISTS idx_sdl_return_issue (supplier_id, fifo_return_issue_line_id);
