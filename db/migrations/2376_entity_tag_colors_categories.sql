-- Firemní štítky dostávají barvu a kategorie (Nastavení → Štítky) a nové druhy záznamů:
-- klienty, nabídky a zakázky. Kategorie říká, u kterých záznamů se štítek nabízí
-- a které štítky šablony pravidelné fakturace přejdou na vygenerovanou fakturu.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE entity_tags
  ADD COLUMN IF NOT EXISTS color CHAR(7) NOT NULL DEFAULT '#64748b' AFTER name;

CREATE TABLE IF NOT EXISTS entity_tag_categories (
  tag_id BIGINT UNSIGNED NOT NULL,
  category ENUM('invoices', 'recurring', 'clients', 'sales_quotes', 'projects') NOT NULL,
  PRIMARY KEY (tag_id, category),
  CONSTRAINT fk_entity_tag_category_tag FOREIGN KEY (tag_id) REFERENCES entity_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dosavadní štítky se nabízely u faktur i šablon a šablona je předávala faktuře celé.
-- Obě kategorie jim zachovají chování. Značka v app_meta brání opakovanému doplnění
-- kategorií, které uživatel mezitím odebral.
INSERT IGNORE INTO entity_tag_categories (tag_id, category)
SELECT t.id, c.category
FROM entity_tags t
CROSS JOIN (SELECT 'invoices' AS category UNION ALL SELECT 'recurring') c
WHERE NOT EXISTS (SELECT 1 FROM app_meta WHERE k = 'entity_tag_categories_initialized');

INSERT IGNORE INTO app_meta (k, v)
VALUES ('entity_tag_categories_initialized', '1');

CREATE TABLE IF NOT EXISTS client_tags (
  entity_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (entity_id, tag_id),
  KEY idx_client_tag_entity (tag_id, entity_id),
  CONSTRAINT fk_client_tag_client FOREIGN KEY (entity_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_client_tag_tag FOREIGN KEY (tag_id) REFERENCES entity_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_quote_tags (
  entity_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (entity_id, tag_id),
  KEY idx_sales_quote_tag_entity (tag_id, entity_id),
  CONSTRAINT fk_sales_quote_tag_quote FOREIGN KEY (entity_id) REFERENCES sales_quotes(id) ON DELETE CASCADE,
  CONSTRAINT fk_sales_quote_tag_tag FOREIGN KEY (tag_id) REFERENCES entity_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_tags (
  entity_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (entity_id, tag_id),
  KEY idx_project_tag_entity (tag_id, entity_id),
  CONSTRAINT fk_project_tag_project FOREIGN KEY (entity_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_project_tag_tag FOREIGN KEY (tag_id) REFERENCES entity_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
