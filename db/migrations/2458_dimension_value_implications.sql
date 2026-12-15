SET NAMES utf8mb4;

-- Implikace hodnot dimenzí: hodnota vlastní dimenze (typicky Středisko) určuje hodnotu
-- systémové dimenze Činnost rámce vyhlášky 504 (hlavní / hospodářská).
--
-- PROČ: rámec 504 vyžaduje činnost na každém řádku výnosů a nákladů ze všech zdrojů,
-- i u mezd a automatických zápisů, které výchozí hodnoty pravidel podle účtu nedostávají.
-- Spolek přitom činnost obvykle rozlišuje středisky. Implikace zaúčtování doplní činnost
-- řádku, který ji nemá, z hodnoty jiné dimenze řádku ve stejném poměru rozpadu; přiřazení
-- nese původ `derived` a odkaz na zdrojovou hodnotu.
--   supplier_id      firma, pro kterou implikace platí (zdrojová hodnota může být hodnota skupiny)
--   source_value_id  hodnota vlastní dimenze, ze které se odvozuje
--   target_type_id   systémový typ, který se odvozuje (dnes jen Činnost)
--   target_value_id  odvozená hodnota systémového typu
--
-- Implikace nemá platnost v čase: mění jen budoucí zaúčtování a přerazítkování, zaúčtované
-- řádky zůstávají, dokud je nedoplní hromadné doplnění členění.

CREATE TABLE IF NOT EXISTS dimension_value_implications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    source_value_id BIGINT UNSIGNED NOT NULL,
    target_type_id BIGINT UNSIGNED NOT NULL,
    target_value_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dvi_source_target (supplier_id, source_value_id, target_type_id),
    KEY ix_dvi_target (supplier_id, target_type_id, target_value_id),
    KEY ix_dvi_source_value (source_value_id),
    KEY ix_dvi_target_value (target_value_id),
    KEY ix_dvi_target_type (target_type_id),
    CONSTRAINT fk_dvi_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_dvi_source_value FOREIGN KEY (source_value_id) REFERENCES dimension_values(id) ON DELETE CASCADE,
    CONSTRAINT fk_dvi_target_type FOREIGN KEY (target_type_id) REFERENCES dimension_types(id) ON DELETE CASCADE,
    CONSTRAINT fk_dvi_target_value FOREIGN KEY (target_value_id) REFERENCES dimension_values(id) ON DELETE CASCADE,
    CONSTRAINT chk_dvi_distinct CHECK (source_value_id <> target_value_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
