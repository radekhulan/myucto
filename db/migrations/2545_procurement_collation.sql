-- Tabulky nákupu z migrace 2530 nesly collation databáze. Kde je výchozí jiná než utf8mb4_unicode_ci,
-- končilo porovnání s texty ostatních tabulek chybou 1267. Sloupce JSON si drží utf8mb4_bin.
ALTER TABLE procurement_settings CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE procurement_documents CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE procurement_lines CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE procurement_lines MODIFY dimension_ids JSON NOT NULL;
ALTER TABLE procurement_changes CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
ALTER TABLE procurement_changes MODIFY snapshot JSON NOT NULL;
ALTER TABLE procurement_budgets CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
