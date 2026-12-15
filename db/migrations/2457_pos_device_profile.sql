ALTER TABLE eet_devices
  ADD COLUMN IF NOT EXISTS pos_profile ENUM('standard', 'quick', 'retail', 'gastro', 'kitchen') NOT NULL DEFAULT 'standard',
  ADD COLUMN IF NOT EXISTS pos_profile_changed_at DATETIME(6) NULL;
