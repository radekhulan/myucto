-- MyÚčto.cz - Ostatní pohledávky a závazky: daňově uznatelná část úroku splátky.
--
-- Rozdělená splátka (migrace 2241) může nést `deductible_interest_amount`, tedy část
-- úroku v Kč, která je v daňové evidenci daňovým výdajem (např. úvěr na automobil
-- používaný i soukromě). Peněžní deník podle ní rozdělí skutečně uhrazený úrok na
-- daňový a nedaňový výdaj, jistina zůstává nedaňová. Při částečné úhradě se uznatelná
-- část bere poměrně k uhrazenému úroku splátky.
--
-- NULL = údaj nevyplněný, platí dosavadní chování (pohyb s úrokem zůstává k ručnímu
-- zařazení). Explicitní 0 je vyplněná hodnota: celý úrok je nedaňový. Hodnota jde jen
-- u rozdělené splátky a leží v rozsahu 0 až `interest_amount`. Podvojné účetnictví
-- údaj nečte.
--
-- Re-run safe: ADD COLUMN IF NOT EXISTS, ADD CONSTRAINT IF NOT EXISTS.

SET NAMES utf8mb4;

ALTER TABLE other_item_installments
  ADD COLUMN IF NOT EXISTS deductible_interest_amount DECIMAL(14,2) NULL AFTER fee_amount;

ALTER TABLE other_item_installments
  ADD CONSTRAINT IF NOT EXISTS chk_other_installment_deductible_interest CHECK (
    deductible_interest_amount IS NULL
    OR (interest_amount IS NOT NULL AND deductible_interest_amount >= 0
        AND deductible_interest_amount <= interest_amount)
  );
