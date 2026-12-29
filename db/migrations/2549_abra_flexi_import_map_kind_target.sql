ALTER TABLE abra_flexi_import_map
    ADD INDEX IF NOT EXISTS ix_abra_map_kind_target (supplier_id, kind, target_id);
