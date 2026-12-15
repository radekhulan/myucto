-- MyÚčto.cz — datum zápisu přijatého dokladu (Firma → Nastavení → Daně a účetnictví).
--
-- Návrh zaúčtování a automatické zaúčtování přijatého dokladu bralo datum zápisu
-- vždy z DUZP, jinak z data vystavení. Část účetních chce zapisovat ke dni přijetí
-- dokladu (`received_at`). Rozhoduje o tom jediné místo,
-- MyInvoice\Service\Accounting\DocumentEntryDate.
--
-- Výchozí 'tax_date' je dosavadní chování. Období DPH se nemění: odpočet
-- i samovyměření zahraničního RC zařazuje dál VatLedgerService::purchaseClaimDateExpr().
--
-- Aditivní, idempotentní (ADD COLUMN IF NOT EXISTS).

SET NAMES utf8mb4;

ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS purchase_entry_date_basis
    ENUM('tax_date','received') NOT NULL DEFAULT 'tax_date'
    COMMENT 'Datum zápisu přijatého dokladu: tax_date = DUZP, jinak vystavení (výchozí); received = datum přijetí';
