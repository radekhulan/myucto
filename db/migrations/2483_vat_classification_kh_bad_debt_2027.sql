-- 2483: Příznak opravy KH (zdph_44) na klasifikaci DPH rozšířen o kódy z XSD DPHKH1
-- pro KH za období od 1. 1. 2027: L (§ 42a / § 74a), F (§ 46fa, jen A.4) a S (drobná
-- pohledávka § 46 odst. 1 písm. i) / závazek po splatnosti § 74b odst. 3 a 4).
-- Za starší období je KontrolniHlaseniBuilder::khBadDebtCode() převede na N/P.
-- Výčet drží VatClassificationRepository::KH_BAD_DEBT_CODES.

ALTER TABLE vat_classifications
    DROP CONSTRAINT IF EXISTS chk_vatcls_kh_bad_debt;

ALTER TABLE vat_classifications
    ADD CONSTRAINT IF NOT EXISTS chk_vatcls_kh_bad_debt
        CHECK (kh_bad_debt IS NULL OR kh_bad_debt IN ('N', 'P', 'L', 'F', 'S'));
