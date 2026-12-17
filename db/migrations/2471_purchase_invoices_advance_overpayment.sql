-- Vyúčtování s přeplatkem na přijaté konečné faktuře. Vyúčtování energií odečítá
-- části víc poskytnutých záloh (po odběrných místech) a výsledek bývá záporný:
-- dodavatel přeplatek vrací. Částečný odpočet zálohy nad částku faktury se jinak
-- odmítá (ochrana před překlepem), proto ho uživatel povolí výslovně tímto příznakem.
-- Čte ho editor, uložení odpočtových řádků i zaúčtování
-- (PurchaseAdvanceDeduction::assertPartialWithinInvoice).
-- 0 = dosavadní chování všech existujících faktur.

ALTER TABLE purchase_invoices
  ADD COLUMN IF NOT EXISTS advance_overpayment TINYINT(1) NOT NULL DEFAULT 0
    COMMENT 'vyúčtování s přeplatkem: odpočty záloh smí převýšit částku faktury'
    AFTER advance_paid_amount;
