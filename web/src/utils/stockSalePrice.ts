import { hasSubCentPrice, roundUnitPrice } from '@/utils/unitPrice'

/**
 * Prodejní cena skladové karty s DPH a bez DPH (zrcadlí StockSalePrice na serveru).
 *
 * Karta může mít zadanou cenu s DPH (`sale_price_with_vat`), cena bez DPH je pak
 * jen dopočet na šest míst. Zpětný přepočet ze šesti míst cenu s DPH nezaručí
 * (149,90 / 1,21 = 123,884298, zpět 149,900001), proto doklad s cenami včetně
 * DPH bere zadanou cenu s DPH přímo, kdykoli řádek nese standardní cenu karty.
 */
export interface CardSalePrice {
  vat_rate_id: number | null
  sale_price_without_vat: string | number | null
  sale_price_with_vat?: string | number | null
}

const round2 = (n: number) => Math.sign(n) * Math.round(Math.abs(n) * 100 + 1e-6) / 100

/** Cena bez DPH z ceny s DPH na šest míst (jako server). Bez sazby je stejná. */
export function netFromGross(gross: number, ratePercent: number | null | undefined): number {
  const rate = Number(ratePercent) || 0
  return roundUnitPrice(rate === 0 ? gross : gross * 100 / (100 + rate))
}

/**
 * Cena s DPH k zobrazení z ceny bez DPH: jako řádek faktury (DPH na haléře), cena
 * pod haléř na šest míst, aby se nevynulovala.
 */
export function grossFromNet(net: number, ratePercent: number | null | undefined): number {
  const rate = Number(ratePercent) || 0
  if (hasSubCentPrice(net)) return roundUnitPrice(net * (100 + rate) / 100)
  const base = round2(net)
  return round2(base + round2(base * rate / 100))
}

/**
 * Zadaná cena s DPH karty pro řádek s cenou bez DPH `net` a sazbou `vatRateId`.
 * Jen když karta cenu s DPH má, řádek nese přesně standardní cenu karty (ne akci,
 * slevu hladiny, balení ani cizí měnu) a sazba řádku je sazba karty. Jinak null
 * a volající počítá cenu s DPH z ceny bez DPH jako dřív.
 */
export function enteredGrossPrice(
  card: CardSalePrice | null | undefined,
  net: number | null | undefined,
  vatRateId: number | null | undefined,
): number | null {
  if (!card || net == null || card.sale_price_with_vat == null || card.sale_price_with_vat === '') return null
  if (card.sale_price_without_vat == null || card.sale_price_without_vat === '') return null
  if ((card.vat_rate_id ?? null) !== (vatRateId ?? null)) return null
  if (roundUnitPrice(Number(net)) !== roundUnitPrice(Number(card.sale_price_without_vat))) return null
  const gross = Number(card.sale_price_with_vat)
  return Number.isFinite(gross) ? gross : null
}

/** Cena s DPH karty k zobrazení pro cenu bez DPH `net`: zadaná cena s DPH, jinak dopočet sazbou karty. */
export function cardGrossPrice(card: CardSalePrice, net: number, ratePercent: number | null | undefined): number {
  return enteredGrossPrice(card, net, card.vat_rate_id) ?? grossFromNet(net, ratePercent)
}
