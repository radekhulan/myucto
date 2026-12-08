-- Zúčtování DPH zaúčtované při zápisu přiznání podaného mimo MyÚčto
-- (ExternalVatFilingService). Běh se odliší od podání z MyÚčta, aby bylo v agendě DPH
-- i v auditu vidět, že částka vychází z obratu deníku, ne z podaného XML.
ALTER TABLE vat_clearing_runs
    MODIFY COLUMN trigger_source ENUM('return_filed','return_draft','manual','cron','external_filed') NOT NULL;
