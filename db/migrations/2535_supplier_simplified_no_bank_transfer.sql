-- Zjednodušený daňový doklad bez bankovního převodu (volba firmy).
--
-- Zákon převod u zjednodušeného dokladu nezakazuje. Firma, která jím účtuje jen prodej
-- placený na místě, ale chce, aby ho obsluha s převodem omylem nevystavila: takový doklad
-- by zůstal neuhrazený. 0 = dosavadní chování.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS simplified_no_bank_transfer TINYINT(1) NOT NULL DEFAULT 0
      COMMENT 'zjednodušený doklad nejde vystavit s bankovním převodem'
      AFTER simplified_hide_customer_default;
