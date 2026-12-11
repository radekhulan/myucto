SET NAMES utf8mb4;

ALTER TABLE property_revision_groups
  DROP CONSTRAINT IF EXISTS chk_property_group_kind;

ALTER TABLE property_revision_groups
  ADD CONSTRAINT chk_property_group_kind CHECK (kind IN ('single','coownership_share','marital_community','marital_foreign'));
