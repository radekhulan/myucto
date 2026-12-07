-- Rozhodnutí účetní o nedoloženém zůstatku cizoměnového dokladu v kroku Kurzové rozdíly.
--
-- PROČ: přecenění zastaví doklad, u kterého evidence úhrad neurčí zůstatek v cizí měně
-- (fx_settlement_unproven). Typicky jde o převod z jiného systému: hlavička dokladu je v Kč,
-- ale účetní zápis dokladu i bankovní úhrada nesou měnu a částku v měně. Opravit hlavičku
-- v podaném období DPH nejde, uzávěrka tak neměla průchozí cestu. Účetní proto výslovně a
-- s odůvodněním rozhodne, odkud se zůstatek bere:
--   decision = ledger  zůstatek v měně i v Kč se doloží z účetního deníku: zápis dokladu a
--                      zápisy úhrad, které patří jen tomuto dokladu (aplikace je při každém
--                      výpočtu znovu ověří, rozhodnutí samo nic nepřepisuje)
--   decision = exclude doklad se z přecenění vyřadí: je korunový (měna na řádku deníku je
--                      chybná stopa), nebo je k rozvahovému dni uhrazený a zůstatek v měně
--                      nemá; neuhrazený doklad v cizí měně vyřadit nejde
--   effective_from     začátek období, ve kterém účetní rozhodla; dřívější (uzavřená) období
--                      počítají bez rozhodnutí, aby se nezměnil jejich doložený rozpis
--   proof              čísla, která účetní při rozhodnutí viděla (auditní stopa)
--
-- Rozhodnutí lze vzít zpět jen v otevřeném nebo uzavíraném období před zaúčtováním kroku
-- Kurzové rozdíly. Vznik i zrušení se zapisují do auditní stopy.

CREATE TABLE IF NOT EXISTS fx_settlement_decisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    supplier_id INT UNSIGNED NOT NULL,
    period_id BIGINT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    doc_type ENUM('invoice','purchase_invoice') NOT NULL,
    doc_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    currency_code CHAR(3) NOT NULL,
    decision ENUM('ledger','exclude') NOT NULL,
    reason VARCHAR(500) NOT NULL,
    proof JSON NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_fxsd_document (supplier_id, doc_type, doc_id, account_id, currency_code),
    KEY ix_fxsd_period (supplier_id, period_id),
    CONSTRAINT fk_fxsd_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_fxsd_period FOREIGN KEY (supplier_id, period_id) REFERENCES accounting_periods(supplier_id, id) ON DELETE RESTRICT,
    CONSTRAINT chk_fxsd_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT chk_fxsd_proof CHECK (JSON_VALID(proof))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
