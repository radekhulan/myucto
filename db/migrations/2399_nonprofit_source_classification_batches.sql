-- Hromadné doplnění členění podkladů daňového posouzení (J6) neziskové organizace.
--
-- PROČ: posouzení potřebuje u každého řádku výnosů a nákladů činnost, druh činnosti
-- a předběžné daňové zařazení s doloženým původem. Převzaté nebo starší účetnictví mívá
-- stovky řádků bez členění a oprava zápis po zápisu nebyla průchozí cesta. Účetní proto
-- výslovně rozhodne o členění všech řádků, které odpovídají filtru (účty, druh dokladu,
-- partner, období), a toto rozhodnutí se uloží jako doklad původu: přiřazení na řádku
-- deníku nese assignment_origin = explicit (nebo rule_default u hodnoty z pravidla
-- dimenze) a assignment_origin_ref = 'j6_bulk:<id>' odkazuje sem.
--   filter          filtr, kterým účetní řádky vybrala
--   assignments     zvolené hodnoty os (activity, activity_kind, tax_regime) a použití pravidel
--   reason          odůvodnění rozhodnutí (auditní stopa)
--   result          počty změněných, doložených a přeskočených řádků s důvody
--
-- Rozhodnutí se nemaže ani nemění; změna členění se dělá dalším rozhodnutím nebo v zápisu.

CREATE TABLE IF NOT EXISTS nonprofit_source_classification_batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    period_id BIGINT UNSIGNED NOT NULL,
    filter JSON NOT NULL,
    assignments JSON NOT NULL,
    reason VARCHAR(500) NOT NULL,
    result JSON NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_nscb_period (supplier_id, period_id, id),
    CONSTRAINT fk_nscb_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_nscb_period FOREIGN KEY (supplier_id, period_id) REFERENCES accounting_periods(supplier_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_nscb_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT chk_nscb_filter CHECK (JSON_VALID(filter)),
    CONSTRAINT chk_nscb_assignments CHECK (JSON_VALID(assignments)),
    CONSTRAINT chk_nscb_result CHECK (result IS NULL OR JSON_VALID(result))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
