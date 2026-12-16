import { describe, expect, it } from 'vitest'
import { cardGrossPrice, enteredGrossPrice, grossFromNet, netFromGross } from '@/utils/stockSalePrice'
import { stockProduct } from '@/pages/pos/posCatalogProducts'
import type { StockItemSearchResult } from '@/api/stock'
import type { VatRate } from '@/api/codebooks'

const card = { vat_rate_id: 1, sale_price_without_vat: '123.884298', sale_price_with_vat: '149.90' }

describe('stockSalePrice', () => {
  it('dopočte cenu bez DPH na šest míst a cenu s DPH jako řádek faktury', () => {
    expect(netFromGross(149.9, 21)).toBe(123.884298)
    expect(netFromGross(50.5, null)).toBe(50.5)
    expect(grossFromNet(100, 21)).toBe(121)
    expect(grossFromNet(123.884298, 21)).toBe(149.900001)
  })

  it('zadaná cena s DPH platí jen pro standardní cenu karty se sazbou karty', () => {
    expect(enteredGrossPrice(card, 123.884298, 1)).toBe(149.9)
    expect(enteredGrossPrice(card, 100, 1)).toBeNull()
    expect(enteredGrossPrice(card, 123.884298, 2)).toBeNull()
    expect(enteredGrossPrice({ ...card, sale_price_with_vat: null }, 123.884298, 1)).toBeNull()
    expect(cardGrossPrice(card, 123.884298, 21)).toBe(149.9)
    expect(cardGrossPrice(card, 100, 21)).toBe(121)
  })

  it('pokladna nabídne zadanou cenu s DPH přesně i u vážené položky', () => {
    const rates = [{ id: 1, rate_percent: 21 }] as VatRate[]
    const item = { id: 7, sku: 'S', name: 'Sýr', unit: 'kg', is_stocked: true, effective_price: '123.884298', ...card } as StockItemSearchResult
    expect(stockProduct(item, true, rates)).toMatchObject({ unitCents: 14990 })
    expect(stockProduct({ ...item, scan_quantity: '0.250' }, true, rates)?.preciseUnitPrice).toBeUndefined()
    expect(stockProduct({ ...item, sale_price_with_vat: null, scan_quantity: '0.250' }, true, rates)?.preciseUnitPrice).toBe('149.900001')
  })
})
