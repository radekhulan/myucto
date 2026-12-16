import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const m = vi.hoisted(() => ({
  createItem: vi.fn(),
  getProduct: vi.fn(),
  saveProductEditor: vi.fn(),
  supplier: { accounting_mode: 'tax_evidence', is_vat_payer: true, default_prices_include_vat: false },
}))

vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: async () => undefined,
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => undefined,
  }
})

vi.mock('@/api/eshop', () => ({
  eshopApi: {
    getProduct: m.getProduct,
    getPrices: vi.fn(async () => []),
    getPromoPrices: vi.fn(async () => []),
    getVendors: vi.fn(async () => []),
    saveProductEditor: m.saveProductEditor,
    listCurrencies: vi.fn(async () => []),
    listLocales: vi.fn(async () => []),
    listManufacturers: vi.fn(async () => []),
    listCategories: vi.fn(async () => []),
    listTags: vi.fn(async () => []),
    listAttributes: vi.fn(async () => []),
    listAttributeOptions: vi.fn(async () => []),
    listPackagingUnits: vi.fn(async () => []),
    listFeeTypes: vi.fn(async () => []),
  },
}))

vi.mock('@/api/stock', () => ({
  stockApi: {
    createItem: m.createItem,
    getItemPackaging: vi.fn(async () => ({ base_unit: 'ks', default_sale_unit: null, units: [] })),
    getCustomerPrices: vi.fn(async () => []),
    getItemPriceLevels: vi.fn(async () => []),
  },
}))

vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn(async () => ({ data: [] })) } }))

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    countries: vi.fn(async () => []),
    vatRates: vi.fn(async () => [
      { id: 1, code: 'CZ-21', rate_percent: 21, is_reverse_charge: false },
      { id: 2, code: 'CZ-12', rate_percent: 12, is_reverse_charge: false },
    ]),
    units: vi.fn(async () => []),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: () => true }),
}))

vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: m.supplier }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

import ItemEditor from '../ItemEditor.vue'

const card = {
  id: 77, row_version: 1, supplier_id: 1, sku: 'KARTA', name: 'Karta', item_type: 'goods', unit: 'ks',
  ean: null, vat_rate_id: 1, sale_price_without_vat: null, sale_price_with_vat: null, min_qty: null,
  is_active: true, note: null, manufacturer_id: null, warranty_months: null, delivery_days: null,
  export_eshop: false, is_stocked: true, weight_g: null, pricing_base: 'weighted_avg',
  i18n: [], categories: [], tag_ids: [], attributes: [], media: [],
}

async function mountEditor(path = '/stock/items/new'): Promise<VueWrapper> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/stock/items/new', component: ItemEditor },
      { path: '/stock/items/:id(\\d+)/edit', component: ItemEditor },
      { path: '/:rest(.*)*', component: { template: '<div />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount({ template: '<RouterView />' }, {
    global: {
      plugins: [router],
      stubs: {
        MarkdownEditor: true, ProductRelationsPanel: true, ProductVariantInheritance: true, ProductPostingDefaults: true,
        SearchableSelect: true, ClientSearchSelect: true, DateInput: true,
      },
    },
  })
  await flushPromises()
  return wrapper
}

const net = (w: VueWrapper) => w.get<HTMLInputElement>('[data-test="sale-price-net"]')
const gross = (w: VueWrapper) => w.get<HTMLInputElement>('[data-test="sale-price-gross"]')
const vatSelect = (w: VueWrapper) => w.findAll('select').find(s => s.attributes('id')?.endsWith('-stock-vat'))!
const fieldOrder = (w: VueWrapper) => w.findAll('[data-test^="sale-price-"][data-test$="-field"]').map(f => f.attributes('data-test'))

describe('ItemEditor: prodejní cena s DPH a bez DPH', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.supplier = { accounting_mode: 'tax_evidence', is_vat_payer: true, default_prices_include_vat: false }
    m.createItem.mockResolvedValue({ ...card })
    m.getProduct.mockResolvedValue({ ...card })
    m.saveProductEditor.mockResolvedValue({ ...card, row_version: 2 })
  })

  it('cena bez DPH dopočte cenu s DPH a uloží se jako dosud (bez ceny s DPH)', async () => {
    const w = await mountEditor()
    await vatSelect(w).setValue('1')
    await net(w).setValue('100')
    expect(gross(w).element.value).toBe('121.00')

    await w.get('input[required]').setValue('Karta')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(m.createItem).toHaveBeenCalledWith(expect.objectContaining({ sale_price_without_vat: 100, sale_price_with_vat: null }))
    w.unmount()
  })

  it('cena s DPH dopočte cenu bez DPH na šest míst a pošle se přesně, jak byla zadaná', async () => {
    const w = await mountEditor()
    await vatSelect(w).setValue('1')
    await gross(w).setValue('149.90')
    expect(net(w).element.value).toBe('123.884298')

    await w.get('input[required]').setValue('Karta')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(m.createItem).toHaveBeenCalledWith(expect.objectContaining({ sale_price_with_vat: '149.90', sale_price_without_vat: '123.884298' }))
    w.unmount()
  })

  it('změna sazby přepočte druhé pole z naposledy zadaného', async () => {
    const w = await mountEditor()
    await vatSelect(w).setValue('1')
    await gross(w).setValue('99')
    expect(net(w).element.value).toBe('81.818182')
    await vatSelect(w).setValue('2')
    expect(net(w).element.value).toBe('88.392857')
    expect(gross(w).element.value).toBe('99')

    await net(w).setValue('100')
    expect(gross(w).element.value).toBe('112.00')
    await vatSelect(w).setValue('1')
    expect(net(w).element.value).toBe('100')
    expect(gross(w).element.value).toBe('121.00')
    w.unmount()
  })

  it('pořadí polí: u firmy s fakturami v cenách včetně DPH je cena s DPH první', async () => {
    const plain = await mountEditor()
    expect(fieldOrder(plain)).toEqual(['sale-price-net-field', 'sale-price-gross-field'])
    plain.unmount()

    m.supplier = { ...m.supplier, default_prices_include_vat: true }
    const grossFirst = await mountEditor()
    expect(fieldOrder(grossFirst)).toEqual(['sale-price-gross-field', 'sale-price-net-field'])
    grossFirst.unmount()

    m.supplier = { ...m.supplier, is_vat_payer: false }
    const nonPayer = await mountEditor()
    expect(fieldOrder(nonPayer)).toEqual(['sale-price-net-field'])
    nonPayer.unmount()
  })

  it('karta se zadanou cenou s DPH se načte beze změn a uloží cenu s DPH znovu', async () => {
    m.getProduct.mockResolvedValue({ ...card, sale_price_without_vat: '123.884298', sale_price_with_vat: '149.900000' })
    const w = await mountEditor('/stock/items/77/edit')
    expect(gross(w).element.value).toBe('149.90')
    expect(net(w).element.value).toBe('123.884298')

    await w.get('form').trigger('submit')
    await flushPromises()
    expect(m.saveProductEditor).toHaveBeenCalledWith(77, expect.objectContaining({
      item: expect.objectContaining({ sale_price_with_vat: '149.90', sale_price_without_vat: '123.884298' }),
    }))
    w.unmount()
  })
})
