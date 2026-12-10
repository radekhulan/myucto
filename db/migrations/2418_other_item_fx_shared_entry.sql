-- MyÚčto - jeden bankovní zápis eurové úhrady pro více ostatních položek.
--
-- Eurový pohyb (nebo korunový pohyb, kterým banka zaplatila eurovou položku) smí uhradit
-- víc položek najednou, například roční úrok za dvanáct měsíčních předpisů nebo jistinu
-- a úrok jako dvě položky. Bankovní zápis je i pak jeden (jeden aktivní zápis pohybu),
-- takže víc přiřazení sdílí stejné fx_entry_id. Doklad úhrady každé položky je její
-- vlastní řádek zápisu označený textem řádku (OtherItemForeignBalance::paymentLineText).
-- Cizí klíč na zápis potřebuje index, proto se nejdřív přidá běžný a pak zruší unikátní.

ALTER TABLE other_item_allocations
  ADD INDEX IF NOT EXISTS idx_other_item_fx_entry (fx_entry_id);

ALTER TABLE other_item_allocations
  DROP INDEX IF EXISTS uq_other_item_fx_entry;
