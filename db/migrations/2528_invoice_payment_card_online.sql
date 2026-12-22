-- Platba kartou online (platební brána) jako samostatná forma úhrady vydaného dokladu.
-- Platba na terminálu se objeví na karetním výpisu banky, platba z e-shopu na výpisu brány,
-- a účetní je musí rozlišit už z dokladu. Přijaté faktury se nemění.
-- Nová hodnota je na konci výčtu, uložené doklady ani výchozí hodnota se nemění.
SET NAMES utf8mb4;

ALTER TABLE invoices
  MODIFY COLUMN payment_method
    ENUM('bank_transfer','direct_debit','card','cash','cash_on_delivery','offset','other','card_online')
    NOT NULL DEFAULT 'bank_transfer';

-- Název formy úhrady z číselníku Pohody (typ:ids, nejvýš 32 znaků). NULL = `creditcard` jako dosud.
ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS pohoda_card_online_code VARCHAR(32) NULL
      COMMENT 'Forma úhrady v Pohodě pro kartu online → <inv:paymentType><typ:ids>'
      AFTER pohoda_accounting_code;
