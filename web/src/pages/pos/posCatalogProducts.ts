import type { PriceListItem } from '@/api/priceList'
import type { StockItemSearchResult } from '@/api/stock'
import type { VatRate } from '@/api/codebooks'
import { grossUnitCents, storeUnitPrice, type PosProduct } from './posModel'
import { enteredGrossPrice } from '@/utils/stockSalePrice'

export function stockProduct(item: StockItemSearchResult, isVatPayer: boolean, vatRates: readonly VatRate[]): PosProduct | null {
  const price = item.effective_price ?? item.sale_price_without_vat
  const vatRate = vatRates.find(rate => rate.id === item.vat_rate_id)?.rate_percent
  if (item.is_set || item.tracking_mode === 'serial' || item.tracking_mode === 'lot'
      || (item.matched_unit && item.matched_unit !== item.unit) || price === null
      || (isVatPayer && vatRate === undefined)) return null
  const rate = isVatPayer ? (vatRate ?? 0) : 0
  // Zadaná cena s DPH karty platí na pokladně přesně (i u vážené položky na šest míst).
  const entered = isVatPayer ? enteredGrossPrice(item, Number(price), item.vat_rate_id) : null
  const pricing = entered !== null
    ? storeUnitPrice(entered)
    : item.scan_quantity === undefined
      ? { unitCents: grossUnitCents(price, rate, false) }
      : storeUnitPrice(Number(price) * (1 + rate / 100))
  return { key: `stock:${item.id}`, code: item.sku, description: item.name, stockId: item.id,
    stockIsStocked: item.is_stocked, unit: item.unit, vatRate: rate, ...pricing }
}

export function priceProduct(item: PriceListItem, isVatPayer: boolean): PosProduct | null {
  const resolved = item.resolved_price
  const price = resolved?.unit_price_without_vat ?? (item.base_currency_code === 'CZK' ? item.base_unit_price
    : item.prices.find(entry => entry.currency_code === 'CZK' && !entry.archived)?.unit_price)
  if (price == null) return null
  const vatRate = isVatPayer ? item.vat_rate_percent : 0
  return { key: `price:${item.id}`, code: item.code, description: item.name, unit: item.unit,
    vatRate, unitCents: grossUnitCents(price, vatRate, resolved?.prices_include_vat ?? item.prices_include_vat) }
}
