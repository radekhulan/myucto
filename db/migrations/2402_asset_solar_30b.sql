-- Hmotný majetek k výrobě elektřiny ze slunečního záření odpisovaný podle § 30b ZDP.
-- Přiznání k DPPO uvádí jeho daňové odpisy v tabulce B přílohy č. 1 II. oddílu na ř. 9
-- (kc_dpp_b_ohm_30_6), ne na řádku odpisové skupiny.
ALTER TABLE assets
    ADD COLUMN IF NOT EXISTS is_solar_30b TINYINT(1) NOT NULL DEFAULT 0
        COMMENT 'fotovoltaika odpisovaná podle § 30b ZDP (tabulka B DPPO, ř. 9)'
        AFTER is_zero_emission;
