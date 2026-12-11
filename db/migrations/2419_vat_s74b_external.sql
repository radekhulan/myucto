-- MyÚčto - oprava odpočtu podle § 74b provedená mimo MyÚčto.
--
-- U převzatých firem bývá snížení odpočtu za dřívější období už vykázané v původním
-- systému (typicky POHODA), ale v evidenci § 74b MyÚčta chybí. Náhled ho pak nabízí
-- znovu. Pohyb s is_external = 1 eviduje, že oprava proběhla jinde: započítá se do čisté
-- korekce dokladu (doklad se už nenabízí a pozdější úhrada dá běžnou obnovu), ale do
-- přiznání (ř. 34, 40, 41), kontrolního hlášení (B.2) ani Knihy DPH nevstupuje.

ALTER TABLE vat_s74b_corrections
  ADD COLUMN IF NOT EXISTS is_external TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = oprava vykázaná mimo MyÚčto, do přiznání a KH nevstupuje'
    AFTER state;
