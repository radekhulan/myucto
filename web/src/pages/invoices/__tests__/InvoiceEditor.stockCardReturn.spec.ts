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
const stock = vi.hoisted(() => ({ getItem: vi.fn(), getItemPackaging: vi.fn(), availability: vi.fn() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi(stock) }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))

import InvoiceEditor from '../InvoiceEditor.vue'

interface Vm {
  form: { items: InvoiceItem[]; currency_id: number; currency: string }
  stockItemsCache: Map<number, unknown>
  onStockSelect(index: number, id: number): void
  addItem(): void
}
const card = (over: Record<string, unknown> = {}) => ({
  id: 1, sku: 'A-1', name: 'Práce', unit: 'h', item_type: 'goods', is_stocked: true, vat_rate_id: null, sale_price_without_vat: '1000', ...over,
})

async function mountEditor() {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/invoices/new', component: InvoiceEditor }] })
  await router.push('/invoices/new')
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: { stock: { availability: { in_stock: 'skladem {qty} {unit}', not_stocked: 'neskladová karta' } } } }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
    },
  })
  useSupplierStore().setAvailable(
    [{ id: 1, company_name: 'Syntetická firma', stock_enabled: true, is_vat_payer: true } as unknown as SupplierBrief], 1, true,
  )
  await flushPromises()
  const vm = wrapper.vm as unknown as Vm
  Object.assign(vm.form, { currency_id: 1, currency: 'CZK' })
  await flushPromises()
  vm.stockItemsCache.set(1, card())
  vm.onStockSelect(0, 1)
  await flushPromises()
  return { wrapper, vm, row: () => wrapper.findAllComponents({ name: 'StockDescriptionField' })[0]! }
}
const comeBack = async () => {
  document.dispatchEvent(new Event('visibilitychange'))
  await flushPromises()
}

describe('Návrat ze skladové karty do rozepsané faktury', () => {
  it('převezme upravenou kartu, ručně zapsanou cenu a popis nechá', async () => {
    stock.availability.mockResolvedValue({ 1: '3' })
    const { wrapper, vm, row } = await mountEditor()
    vm.addItem()
    vm.onStockSelect(1, 1)
    await flushPromises()
    vm.form.items[1]!.unit_price_without_vat = 17
    vm.form.items[0]!.description = 'Práce na motoru'
    expect(row().props('availabilityText')).toBe('skladem 3 h')

    await comeBack()
    expect(stock.getItem).not.toHaveBeenCalled()

    stock.getItem.mockResolvedValue(card({ item_type: 'service', is_stocked: false, sale_price_without_vat: '1200' }))
    stock.getItemPackaging.mockResolvedValue({ base_unit: 'h', units: [] })
    row().vm.$emit('open-item')
    await comeBack()
    expect(stock.getItem).toHaveBeenCalledTimes(1)
    expect(vm.form.items.map(item => Number(item.unit_price_without_vat))).toEqual([1200, 17])
    expect(vm.form.items[0]!.description).toBe('Práce na motoru')
    expect(row().props('availabilityText')).toBeNull()
    wrapper.unmount()
  })

  it('při nedostupném balení nezamění cenu kartonu za kusovou cenu', async () => {
    const { wrapper, vm, row } = await mountEditor()
    vm.form.items[0]!.unit = 'KT'
    stock.getItem.mockResolvedValueOnce(card({ unit: 'ks', sale_price_without_vat: '100',
      units: [{ unit_code: 'KT', numerator: 10, denominator: 1, factor: '10' }] }))
    stock.getItemPackaging.mockRejectedValueOnce(new Error('offline'))
    row().vm.$emit('open-item')
    await comeBack()
    expect(Number(vm.form.items[0]!.unit_price_without_vat)).toBe(1000)
    wrapper.unmount()
  })

  it('při dvou návratech nepřevezme starší odpověď', async () => {
    const { wrapper, vm, row } = await mountEditor()
    let finish!: (item: ReturnType<typeof card>) => void
    stock.getItem.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
      .mockResolvedValueOnce(card({ sale_price_without_vat: '1300', units: [] }))
    row().vm.$emit('open-item')
    await comeBack()
    row().vm.$emit('open-item')
    await comeBack()
    finish(card({ sale_price_without_vat: '1100', units: [] }))
    await flushPromises()
    expect(Number(vm.form.items[0]!.unit_price_without_vat)).toBe(1300)
    wrapper.unmount()
  })

  it('u neskladové karty neukazuje prázdný stav skladu', async () => {
    const { wrapper, vm, row } = await mountEditor()
    vm.stockItemsCache.set(2, card({ id: 2, sku: 'SADA', is_stocked: false }))
    vm.onStockSelect(0, 2)
    await flushPromises()
    expect(row().props('availabilityText')).toBe('neskladová karta')
    expect(row().props('availabilityInsufficient')).toBe(false)
    wrapper.unmount()
  })
})
