import { shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import type { InvoiceItem, InvoicePayload, RecyclingFeeTemplatesResponse } from '@/api/invoices'
import { useSupplierStore } from '@/stores/supplier'

const pending = () => new Promise(() => {})
const template = {
  fee_type_id: 5, fee_type_code: 'EEE', fee_type_name: 'Malá elektrozařízení', collective_category: 'Skupina 5',
  fee_vat_rate_id: 1, fee_rate_basis: 'piece' as const, fee_weight_kg: null, fee_rate: 4.5, fee_rate_currency: 'CZK',
  fee_exchange_rate: null, amount_includes_vat: false, unit_amount: 4.5, unit: 'ks',
  description: 'Recyklační příspěvek: Malá elektrozařízení',
}
const recyclingFeeTemplates = vi.fn((body: { stock_item_ids: number[] }): Promise<RecyclingFeeTemplatesResponse> => Promise.resolve({
  enabled: true,
  templates: Object.fromEntries(body.stock_item_ids.filter(id => id === 7).map(id => [String(id), [template]])),
  exchange_rate: null,
  warnings: [],
}))

vi.mock('@/api/invoices', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/api/invoices')>()),
  invoicesApi: new Proxy({}, { get: (_t, key) => (key === 'recyclingFeeTemplates' ? recyclingFeeTemplates : pending) }),
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: { vatRates: () => new Promise(() => {}), currencies: vi.fn(), units: vi.fn() },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn() } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn() } }))
vi.mock('@/api/stock', () => ({ stockApi: new Proxy({}, { get: () => pending }) }))
vi.mock('@/api/eshop', () => ({ eshopApi: new Proxy({}, { get: () => pending }) }))

import InvoiceEditor from './InvoiceEditor.vue'

type Vm = {
  form: { currency: string; currency_id: number | null; prices_include_vat: boolean; reverse_charge: boolean; items: InvoiceItem[] }
  vatRates: { id: number; rate_percent: number }[]
  stockItemsCache: Map<number, unknown>
  onStockSelect: (rowIndex: number, itemId: number | null) => void
  removeItem: (index: number) => void
  buildPayload: (items: InvoiceItem[]) => InvoicePayload
  $nextTick: () => Promise<void>
}

const flush = () => new Promise(resolve => setTimeout(resolve, 0))

async function mountEditor() {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSupplierStore().setAvailable([{ id: 1, is_vat_payer: true, stock_enabled: true } as SupplierBrief], 1, true)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices/new', component: InvoiceEditor }] })
  await router.push('/invoices/new')
  await router.isReady()
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  const vm = wrapper.vm as unknown as Vm
  vm.form.currency = 'CZK'
  vm.form.currency_id = 1
  vm.vatRates = [{ id: 1, rate_percent: 21 }, { id: 2, rate_percent: 12 }]
  vm.form.items = [
    { stock_item_id: null, unit: 'ks', quantity: 1, unit_price_without_vat: 0, vat_rate_id: 1, description: '', order_index: 0 },
    { stock_item_id: null, unit: 'ks', quantity: 1, unit_price_without_vat: 150, vat_rate_id: 1, description: 'Doprava', order_index: 1 },
  ]
  for (const [id, name] of [[7, 'Konvice'], [8, 'Hrnek']] as const) {
    vm.stockItemsCache.set(id, {
      id, sku: `K-${id}`, name, unit: 'ks', vat_rate_id: 1,
      sale_price_without_vat: '890.00', effective_price: '890.00', promo_price: null, units: [], has_customer_prices: false,
    })
  }
  await vm.$nextTick()
  return { wrapper, vm }
}

describe('InvoiceEditor: řádek recyklačního příspěvku', () => {
  it('výběr karty vloží příspěvek pod zboží a payload ho pošle s vazbou indexem', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.onStockSelect(0, 7)
    await flush()
    expect(vm.form.items.map(i => i.description)).toEqual(['Konvice', 'Recyklační příspěvek: Malá elektrozařízení', 'Doprava'])
    const fee = vm.form.items[1]
    expect([fee.fee_type_id, fee.quantity, fee.unit_price_without_vat, fee.vat_rate_id]).toEqual([5, 1, 4.5, 1])

    const payload = vm.buildPayload(vm.form.items)
    expect(payload.recycling_fees_auto).toBe(false)
    expect(payload.items[1]).toMatchObject({ fee_type_id: 5, parent_index: 0, fee_rate: 4.5, fee_rate_currency: 'CZK', fee_rate_basis: 'piece' })
    expect(payload.items[0]).not.toHaveProperty('fee_type_id')
    expect(recyclingFeeTemplates).toHaveBeenCalledWith(expect.objectContaining({ stock_item_ids: [7], currency_id: 1 }))
    wrapper.unmount()
  })

  it('změna množství zboží se propíše, dokud řádek příspěvku uživatel nezmění', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.onStockSelect(0, 7)
    await flush()
    vm.form.items[0].quantity = 3
    await vm.$nextTick()
    expect(vm.form.items[1].quantity).toBe(3)

    vm.form.items[0].vat_rate_id = 2
    await vm.$nextTick()
    expect(vm.form.items[1].vat_rate_id).toBe(2)

    vm.form.items[1].quantity = 1
    await vm.$nextTick()
    vm.form.items[0].quantity = 5
    await vm.$nextTick()
    expect(vm.form.items[1].quantity).toBe(1)
    wrapper.unmount()
  })

  it('smazání zboží smaže jeho příspěvek, smazání příspěvku zboží nechá', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.onStockSelect(0, 7)
    await flush()
    vm.removeItem(1)
    expect(vm.form.items.map(i => i.description)).toEqual(['Konvice', 'Doprava'])

    vm.form.items.splice(1, 0, { stock_item_id: null, unit: 'ks', quantity: 1, unit_price_without_vat: 0, vat_rate_id: 1, description: '', order_index: 1 })
    vm.onStockSelect(1, 7)
    await flush()
    expect(vm.form.items).toHaveLength(4)
    vm.removeItem(1)
    expect(vm.form.items.map(i => i.description)).toEqual(['Konvice', 'Doprava'])
    expect(vm.form.items.map(i => i.order_index)).toEqual([0, 1])
    wrapper.unmount()
  })

  it('jiná karta nahradí příspěvky, karta bez příspěvku je odebere', async () => {
    const { wrapper, vm } = await mountEditor()
    vm.onStockSelect(0, 7)
    await flush()
    expect(vm.form.items).toHaveLength(3)
    vm.onStockSelect(0, 8)
    await flush()
    expect(vm.form.items.map(i => i.description)).toEqual(['Hrnek', 'Doprava'])
    wrapper.unmount()
  })

  it('firma bez recyklačního příspěvku: žádný řádek a žádný další dotaz', async () => {
    recyclingFeeTemplates.mockImplementationOnce(() => Promise.resolve({ enabled: false, templates: {}, exchange_rate: null, warnings: [] }))
    const { wrapper, vm } = await mountEditor()
    vm.onStockSelect(0, 7)
    await flush()
    expect(vm.form.items).toHaveLength(2)
    const calls = recyclingFeeTemplates.mock.calls.length
    vm.onStockSelect(0, 8)
    await flush()
    expect(recyclingFeeTemplates.mock.calls.length).toBe(calls)
    wrapper.unmount()
  })
})
