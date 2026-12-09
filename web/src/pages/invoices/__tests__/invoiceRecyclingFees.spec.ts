import { nextTick, reactive } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { InvoiceItem, RecyclingFeeTemplate, RecyclingFeeTemplatesResponse } from '@/api/invoices'
import { feeUnitPrice, useRecyclingFeeRows, type RecyclingFeeDocContext } from '../invoiceRecyclingFees'

const tpl = (over: Partial<RecyclingFeeTemplate> = {}): RecyclingFeeTemplate => ({
  fee_type_id: 5, fee_type_code: 'EEE', fee_type_name: 'Malá elektrozařízení', collective_category: null,
  fee_vat_rate_id: 1, fee_rate_basis: 'piece', fee_weight_kg: null, fee_rate: 5, fee_rate_currency: 'CZK',
  fee_exchange_rate: null, amount_includes_vat: false, unit_amount: 5, unit: 'ks',
  description: 'Recyklační příspěvek: Malá elektrozařízení', ...over,
})

function setup(items: InvoiceItem[], fetch: (body: { stock_item_ids: number[]; currency_id?: number | null }) => Promise<RecyclingFeeTemplatesResponse>) {
  const state = reactive({
    items,
    ctx: { currency_id: 1, exchange_rate: null, issue_date: '2026-12-09', tax_date: '2026-12-09', language: 'cs', prices_include_vat: false, reverse_charge: false, vat_payer: true } as RecyclingFeeDocContext,
  })
  const fees = useRecyclingFeeRows({
    items: () => state.items,
    context: () => state.ctx,
    vatPercent: id => (id === 1 ? 21 : 12),
    baseQuantity: item => Number(item.quantity),
    fetchTemplates: vi.fn(fetch),
  })
  return { state, fees }
}

const goods = (over: Partial<InvoiceItem> = {}): InvoiceItem => ({
  description: 'Konvice', quantity: 2, unit: 'ks', unit_price_without_vat: 890, vat_rate_id: 1, order_index: 0, stock_item_id: 7, ...over,
})

describe('feeUnitPrice', () => {
  const ctx = { prices_include_vat: false, reverse_charge: false, vat_payer: true }
  it('ceny bez DPH nechají sazbu, ceny s DPH přičtou daň řádku, RC zůstává bez DPH', () => {
    expect(feeUnitPrice(tpl(), 21, ctx)).toBe(5)
    expect(feeUnitPrice(tpl(), 21, { ...ctx, prices_include_vat: true })).toBe(6.05)
    expect(feeUnitPrice(tpl(), 21, { ...ctx, prices_include_vat: true, reverse_charge: true })).toBe(5)
    expect(feeUnitPrice(tpl({ amount_includes_vat: true, unit_amount: 6.05 }), 21, ctx)).toBe(5)
  })
})

describe('useRecyclingFeeRows', () => {
  it('načtený koncept: vazba podle parent_item_id, chybějící příspěvek jde doplnit', async () => {
    const items: InvoiceItem[] = [
      goods({ id: 10 }),
      { ...goods({ id: 11, stock_item_id: null, description: 'Recyklační příspěvek', unit_price_without_vat: 5 }), fee_type_id: 5, parent_item_id: 10 },
      goods({ id: 12, stock_item_id: 8, description: 'Lampa', quantity: 1 }),
    ]
    const { state, fees } = setup(items, body => Promise.resolve({
      enabled: true,
      templates: Object.fromEntries(body.stock_item_ids.map(id => [String(id), [tpl()]])),
      exchange_rate: null,
      warnings: [],
    }))
    await fees.hydrate()
    expect(fees.parentOf(state.items[1])?.id).toBe(10)
    expect(fees.missing.value.map(m => m.parent.id)).toEqual([12])
    fees.addMissing()
    expect(state.items.map(i => i.description)).toEqual(['Konvice', 'Recyklační příspěvek', 'Lampa', 'Recyklační příspěvek: Malá elektrozařízení'])
    expect(fees.payloadFields(state.items[3], state.items)).toMatchObject({ fee_type_id: 5, parent_index: 2 })
    expect(fees.missing.value).toEqual([])

    // Ručně smazaný příspěvek se už nenabízí.
    fees.removeItemAt(3)
    expect(fees.missing.value).toEqual([])
  })

  it('nový kurz dokladu přecení nezměněné řádky a obnoví snímek sazby', async () => {
    let rate = 25
    const { state, fees } = setup([goods()], () => Promise.resolve({
      enabled: true,
      templates: { 7: [tpl({ unit_amount: 5 / rate, fee_exchange_rate: rate })] },
      exchange_rate: rate,
      warnings: [],
    }))
    await fees.onGoodsSelected(state.items[0])
    expect(state.items[1].unit_price_without_vat).toBe(0.2)
    expect(state.items[1].fee_exchange_rate).toBe(25)
    rate = 20
    state.ctx.exchange_rate = 20
    await fees.refresh()
    expect(state.items[1].unit_price_without_vat).toBe(0.25)
    expect(state.items[1].fee_exchange_rate).toBe(20)

    state.items[1].unit_price_without_vat = 1
    rate = 10
    state.ctx.exchange_rate = 10
    await fees.refresh()
    expect(state.items[1].unit_price_without_vat).toBe(1)
    await nextTick()
  })

  it('upozornění ze serveru (karta bez hmotnosti) předá dál a řádek nevloží', async () => {
    const warnings = [{ code: 'recycling_fee_weight_missing', stock_item_id: 7, fee_type_id: 6 }]
    const onWarnings = vi.fn()
    const state = reactive({ items: [goods()] })
    const fees = useRecyclingFeeRows({
      items: () => state.items,
      context: () => ({ currency_id: 1, exchange_rate: null, issue_date: null, tax_date: null, language: 'cs', prices_include_vat: false, reverse_charge: false, vat_payer: true }),
      vatPercent: () => 21,
      baseQuantity: item => Number(item.quantity),
      fetchTemplates: () => Promise.resolve({ enabled: true, templates: { 7: [] }, exchange_rate: null, warnings }),
      onWarnings,
    })
    await fees.onGoodsSelected(state.items[0])
    expect(state.items).toHaveLength(1)
    expect(onWarnings).toHaveBeenCalledWith(warnings)
  })
})
