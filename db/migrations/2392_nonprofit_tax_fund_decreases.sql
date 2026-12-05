-- Úbytky fondu s odkazem na přijetí daru (vrácení daru, dar poskytnutý z fondu, jiné použití) z potvrzených posouzení J6.
--
-- PROČ: úbytek fondu, který v posouzení J6 odkazuje na řádek přijetí na fond (`facts.receipt.line_id`), snižuje, kolik
-- lze z přijetí ještě čerpat. Strážce volby daru i modul fondů (limit čerpání zdroje) potřebují tyto úbytky číst
-- bez procházení výsledků všech potvrzených revizí, proto se při potvrzení posouzení uloží sem.
--   assessment_id    = potvrzená revize, která úbytek posoudila; platí jen poslední revize období (odvolaná nečerpá)
--   decrease_line_id = řádek deníku s úbytkem fondu; jeho pozdější storno (celý zápis nebo dvojice) úbytek ruší
--   receipt_line_id  = řádek přijetí na fond, na který úbytek odkazuje
--   amount_cents     = částka úbytku v haléřích (součet řádků posouzení téhož úbytku a přijetí)
--   kind             = decrease: úbytek s odkazem na přijetí (strážce volby daru ho čte odsud);
--                      manual_release: ruční zúčtování fondu (např. 911/648) navázané na přijetí, decrease_line_id je
--                      řádek fondu. Strážce ho má z řádků revize, odsud ho čte jen modul fondů (limit čerpání zdroje).
--                      Ruční protizápis (záporné zúčtování) se neukládá; stornované zúčtování ani stornovací řádek
--                      se nepočítají (stejně jako ve strážci).
--
-- Plní se ve stejné transakci jako potvrzení posouzení. Starší potvrzení se nedoplňují: úbytky s odkazem na přijetí
-- vznikají až s posouzením přijetí na fond.

CREATE TABLE IF NOT EXISTS nonprofit_tax_fund_decreases (
    supplier_id INT UNSIGNED NOT NULL,
    assessment_id BIGINT UNSIGNED NOT NULL,
    period_id BIGINT UNSIGNED NOT NULL,
    decrease_line_id BIGINT UNSIGNED NOT NULL,
    receipt_line_id BIGINT UNSIGNED NOT NULL,
    amount_cents BIGINT NOT NULL,
    kind ENUM('decrease','manual_release') NOT NULL DEFAULT 'decrease',
    PRIMARY KEY (supplier_id, assessment_id, decrease_line_id, receipt_line_id, kind),
    KEY ix_ntfd_receipt (supplier_id, receipt_line_id),
    CONSTRAINT fk_ntfd_supplier FOREIGN KEY (supplier_id) REFERENCES supplier(id) ON DELETE CASCADE,
    CONSTRAINT fk_ntfd_assessment FOREIGN KEY (supplier_id, period_id, assessment_id)
        REFERENCES nonprofit_tax_assessments(supplier_id, period_id, id) ON DELETE CASCADE,
    CONSTRAINT chk_ntfd_amount CHECK (amount_cents > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
