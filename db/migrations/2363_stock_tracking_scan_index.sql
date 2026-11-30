-- Čtečka ve skladovém dokladu dohledává sériové číslo a šarži přesnou shodou v rámci firmy.
ALTER TABLE stock_tracking_units
 ADD INDEX IF NOT EXISTS ix_stu_serial (supplier_id, serial_number),
 ADD INDEX IF NOT EXISTS ix_stu_lot (supplier_id, lot_code);
