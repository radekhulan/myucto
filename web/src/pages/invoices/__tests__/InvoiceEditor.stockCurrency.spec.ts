import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { InvoiceItem } from '@/api/invoices'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/client', async importOriginal => ({
  ...await importOriginal<typeof import('@/api/client')>(),
  api: emptyApi(),
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: emptyApi({ currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', is_default: true }, { id: 2, code: 'EUR' }]) }),
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: emptyApi({ previewVarsymbol: vi.fn().mockResolvedValue({}) }) }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: emptyApi() }))
vi.mock('@/api/priceList', () => ({ priceListApi: emptyApi({ list: vi.fn().mockResolvedValue({ data: [] }) }) }))
vi.mock('@/api/cash', () => ({ cashApi: emptyApi() }))
const quoteItems = vi.hoisted(() => vi.fn())
vi.mock('@/api/stock', () => ({ stockApi: emptyApi({ quoteItems }) }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))

import InvoiceEditor from '../InvoiceEditor.vue'

interface StockCurrencyVm {
  form: { items: InvoiceItem[]; currency_id: number; currency: string; exchange_rate: number; prices_include_vat: boolean }
  stockItemsCache: Map<number, unknown>
  vatRates: Array<{ id: number; rate_percent: number }>
  onStockSelect(index: number, id: number): void
  addItem(): void
  stockPriceFxKey(item: InvoiceItem): string | null
}

async function mountEurEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/new', component: InvoiceEditor }],
  })
  await router.push('/invoices/new')
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  useSupplierStore().setAvailable(
    [{ id: 1, company_name: 'Syntetická firma', stock_enabled: true, is_vat_payer: true } as unknown as SupplierBrief],
    1,
    true,
  )
  await flushPromises()
  const vm = wrapper.vm as unknown as StockCurrencyVm
  Object.assign(vm.form, { currency_id: 2, currency: 'EUR', prices_include_vat: true })
  await flushPromises()
  vm.form.exchange_rate = 25
  vm.vatRates.push({ id: 7, rate_percent: 21 })
  vm.stockItemsCache.set(1, { id: 1, unit: 'ks', sku: 'A', name: 'Sada', vat_rate_id: 7, sale_price_without_vat: '1000' })
  await flushPromises()
  return { wrapper, vm }
}

describe('Nacenění běžné skladové karty v cizí měně', () => {
  it('nikdy nevloží korunovou cenu, doplní DPH a po změně kurzu nechá ruční cenu', async () => {
    quoteItems.mockReset()
    const { wrapper, vm } = await mountEurEditor()
    quoteItems.mockImplementation(async ({ lines }) => ({
      lines: [{ key: lines[0].key, unit: 'ks', unit_price: '40.00', list_unit_price: '50.00' }],
    }))
    vm.onStockSelect(0, 1)
    const row = vm.form.items[0]!
    expect(row.unit_price_without_vat).toBe(0)
    await flushPromises()
    expect(quoteItems).toHaveBeenCalledWith(expect.objectContaining({ currency: 'EUR', exchange_rate: 25, convert_from_czk: true }))
    expect(row.unit_price_without_vat).toBe(48.4)
    expect(row.list_unit_price).toBe(60.5)
    row.unit_price_without_vat = 17
    vm.form.exchange_rate = 24
    await flushPromises()
    expect(row.unit_price_without_vat).toBe(17)
    quoteItems.mockRejectedValueOnce(new Error('offline'))
    vm.onStockSelect(0, 1)
    await flushPromises()
    expect(row.unit_price_without_vat).toBe(0)
    expect(wrapper.find('[data-test="stock-price-fx"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('výpadek nacenění nebo chybějící řádek odpovědi nechá platnou cenu v měně dokladu s varováním', async () => {
    quoteItems.mockReset()
    const { wrapper, vm } = await mountEurEditor()
    quoteItems.mockImplementation(async ({ lines }) => ({
      lines: [{ key: lines[0].key, unit: 'ks', unit_price: '40.00', list_unit_price: '50.00' }],
    }))
    vm.onStockSelect(0, 1)
    await flushPromises()
    const row = vm.form.items[0]!
    expect(row.unit_price_without_vat).toBe(48.4)
    expect(wrapper.find('[data-test="stock-price-fx"]').exists()).toBe(false)

    quoteItems.mockRejectedValueOnce(new Error('offline'))
    vm.form.exchange_rate = 24
    await flushPromises()
    expect(quoteItems).toHaveBeenLastCalledWith(expect.objectContaining({ exchange_rate: 24 }))
    expect(row.unit_price_without_vat).toBe(48.4)
    expect(row.list_unit_price).toBe(60.5)
    expect(wrapper.get('[data-test="stock-price-fx"]').text()).toBe('invoice.stock_price_stale')

    quoteItems.mockResolvedValueOnce({ lines: [] })
    vm.form.exchange_rate = 23
    await flushPromises()
    expect(quoteItems).toHaveBeenLastCalledWith(expect.objectContaining({ exchange_rate: 23 }))
    expect(row.unit_price_without_vat).toBe(48.4)
    expect(vm.stockPriceFxKey(row)).toBe('invoice.stock_price_stale')

    vm.addItem()
    quoteItems.mockRejectedValueOnce(new Error('offline'))
    vm.onStockSelect(1, 1)
    await flushPromises()
    const fresh = vm.form.items[1]!
    expect(fresh.unit_price_without_vat).toBe(0)
    expect(vm.stockPriceFxKey(fresh)).toBe('invoice.stock_price_missing')
    wrapper.unmount()
  })

  it('po změně z EUR do Kč nedovolí při výpadku uložit původní eurovou cenu jako koruny', async () => {
    quoteItems.mockReset()
    const { wrapper, vm } = await mountEurEditor()
    vm.stockItemsCache.set(1, { id: 1, unit: 'ks', sku: 'A', name: 'Sada', has_customer_prices: true })
    quoteItems.mockImplementationOnce(async ({ lines }) => ({
      lines: [{ key: lines[0].key, unit: 'ks', unit_price: '40.00', list_unit_price: '50.00' }],
    }))
    vm.onStockSelect(0, 1)
    await flushPromises()
    const row = vm.form.items[0]!
    expect(row.unit_price_without_vat).toBe(40)
    quoteItems.mockRejectedValueOnce(new Error('offline'))
    Object.assign(vm.form, { currency_id: 1, currency: 'CZK' })
    await flushPromises()
    expect(quoteItems).toHaveBeenLastCalledWith(expect.objectContaining({ currency: 'CZK' }))
    expect(row.unit_price_without_vat).toBe(0)
    expect(row.list_unit_price).toBeNull()
    expect(vm.stockPriceFxKey(row)).toBe('invoice.stock_price_missing')
    wrapper.unmount()
  })

  it('ručně zadaná nula u skladové položky je záměr a uložení neblokuje', async () => {
    quoteItems.mockReset()
    const { wrapper, vm } = await mountEurEditor()
    quoteItems.mockRejectedValueOnce(new Error('offline'))
    vm.onStockSelect(0, 1)
    await flushPromises()
    const row = vm.form.items[0]!
    expect(vm.stockPriceFxKey(row)).toBe('invoice.stock_price_missing')
    const input = wrapper.findAll<HTMLInputElement>('[data-test="item-unit-price"]')[0]!
    await input.setValue('0')
    expect(Number(row.unit_price_without_vat)).toBe(0)
    expect(vm.stockPriceFxKey(row)).toBeNull()
    expect(wrapper.find('[data-test="stock-price-fx"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
