-- MyÚčto.cz - párovací symbol záloh a externí identifikátor převzaté vydané faktury.
--
-- Vyúčtování dodavatele energií nese jako variabilní symbol své číslo (podle něj se páruje
-- úhrada nedoplatku), kdežto měsíční zálohy odběratel platí pod číslem zákazníka. Návrh
-- čerpání záloh podle VS proto potřebuje vlastní klíč, který platební VS faktury nemění:
-- `advance_pairing_symbol` (číslo zákazníka z importu, nebo ručně). Index slouží dohledání
-- odběratele podle tohoto klíče při dalším importu.
--
-- `import_ext_ref` / `import_ext_system` = odkaz na doklad v systému, ze kterého faktura
-- přišla (Pohoda XML `inv:extId`). Podle něj import pozná znovu poslaný doklad i opravu
-- pod stejným číslem. Aditivní a idempotentní.

SET NAMES utf8mb4;

ALTER TABLE invoices
  ADD COLUMN IF NOT EXISTS advance_pairing_symbol VARCHAR(20) NULL DEFAULT NULL
    COMMENT 'Párovací symbol záloh (např. číslo zákazníka): návrh čerpání záloh ho upřednostní před VS'
    AFTER payment_variable_symbol,
  ADD COLUMN IF NOT EXISTS import_ext_ref VARCHAR(64) NULL DEFAULT NULL
    COMMENT 'ID dokladu ve zdrojovém systému importu (Pohoda XML inv:extId/typ:ids)',
  ADD COLUMN IF NOT EXISTS import_ext_system VARCHAR(64) NULL DEFAULT NULL
    COMMENT 'Název zdrojového systému importu (Pohoda XML inv:extId/typ:exSystemName)';

ALTER TABLE invoices
  ADD INDEX IF NOT EXISTS idx_inv_supplier_pairing_symbol (supplier_id, advance_pairing_symbol),
  ADD INDEX IF NOT EXISTS idx_inv_supplier_import_ext (supplier_id, import_ext_ref);
