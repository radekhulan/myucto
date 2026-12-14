-- Volitelně zaokrouhlit i zálohové faktury. Dosavadní režimy si zachovávají význam
-- i při přepočtu uloženého dokladu. Nová hodnota je na konci obou výčtů.
SET NAMES utf8mb4;

ALTER TABLE invoices
  MODIFY COLUMN rounding_mode ENUM('auto', 'none', 'whole_czk', 'whole_czk_card', 'whole_czk_advance') NOT NULL DEFAULT 'none';

ALTER TABLE supplier
  MODIFY COLUMN default_rounding_mode ENUM('auto', 'none', 'whole_czk', 'whole_czk_card', 'whole_czk_advance') NOT NULL DEFAULT 'auto'
      COMMENT 'režim zaokrouhlení nové faktury (InvoiceRounding::MODES)';
