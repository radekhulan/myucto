-- Formy úhrady, u kterých je vydaná faktura uhrazená už vystavením.
--
-- Firma, která inkasuje v okamžiku prodeje (karta, platební brána, dobírka), jinak musí
-- každý doklad po vystavení ručně označit za uhrazený. Seznam je oddělený čárkou a drží
-- hodnoty `invoices.payment_method`; NULL = dosavadní chování, doklad čeká na úhradu.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS paid_on_issue_methods VARCHAR(100) NULL
      COMMENT 'formy úhrady uhrazené vystavením, oddělené čárkou, NULL = žádná'
      AFTER payment_gateway_name;
