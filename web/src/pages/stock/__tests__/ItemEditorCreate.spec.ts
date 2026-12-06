import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const m = vi.hoisted(() => ({
  createItem: vi.fn(),
  getProduct: vi.fn(),
  saveProductEditor: vi.fn(),
  getItemPackaging: vi.fn(),
  getCustomerPrices: vi.fn(),
}))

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
  },
}))

vi.mock('@/api/stock', () => ({
  stockApi: {
    createItem: m.createItem,
    getItemPackaging: m.getItemPackaging,
    getCustomerPrices: m.getCustomerPrices,
  },
}))

vi.mock('@/api/clients', () => ({
  clientsApi: { list: vi.fn(async () => ({ data: [] })) },
}))

vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    countries: vi.fn(async () => []),
    vatRates: vi.fn(async () => []),
    units: vi.fn(async () => []),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canWrite: (permission: string) => ['eshop.write', 'stock.items.write'].includes(permission) }),
}))

vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_evidence' } }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

import ItemEditor from '../ItemEditor.vue'

const created = {
  id: 77,
  row_version: 1,
  supplier_id: 1,
  sku: 'NOVA-KARTA',
  name: 'Nová karta',
  item_type: 'goods',
  unit: 'ks',
  ean: null,
  vat_rate_id: null,
  sale_price_without_vat: null,
  min_qty: null,
  is_active: true,
  note: null,
  manufacturer_id: null,
  warranty_months: null,
  delivery_days: null,
  export_eshop: false,
  is_stocked: false,
  weight_g: null,
  pricing_base: 'weighted_avg',
  i18n: [],
  categories: [],
  tag_ids: [],
  attributes: [],
  media: [],
}

/** Obě trasy vedou na stejnou komponentu jako v aplikaci a RouterView nemá klíč podle trasy. */
async function mountNewItem() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/stock/items/new', component: ItemEditor },
      { path: '/stock/items/:id(\\d+)/edit', component: ItemEditor },
      { path: '/:rest(.*)*', component: { template: '<div />' } },
    ],
  })
  await router.push('/stock/items/new')
  const wrapper = mount({ template: '<RouterView />' }, {
    global: {
      plugins: [router],
      stubs: {
        MarkdownEditor: true,
        ProductRelationsPanel: true,
        ProductVariantInheritance: true,
        ProductPostingDefaults: true,
        SearchableSelect: true,
        ClientSearchSelect: true,
        DateInput: true,
      },
    },
  })
  await flushPromises()
  return { router, wrapper }
}

describe('ItemEditor založení karty', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.createItem.mockResolvedValue({ ...created })
    m.getProduct.mockResolvedValue({ ...created })
    m.saveProductEditor.mockResolvedValue({ ...created, row_version: 2 })
    m.getItemPackaging.mockResolvedValue({ base_unit: 'ks', default_sale_unit: null, units: [] })
    m.getCustomerPrices.mockResolvedValue([])
  })

  it('pošle volbu Skladová položka a po založení načte kartu stejně jako při otevření', async () => {
    const { router, wrapper } = await mountNewItem()
    await wrapper.find('input[required]').setValue('Nová karta')
    const stocked = wrapper.findAll('label').find(label => label.text() === 'eshop.item.field_is_stocked')!
    await stocked.find('input[type="checkbox"]').setValue(false)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(m.createItem).toHaveBeenCalledWith(expect.objectContaining({ name: 'Nová karta', is_stocked: false }))
    expect(router.currentRoute.value.fullPath).toBe('/stock/items/77/edit')
    expect(m.getProduct).toHaveBeenCalledWith(77)
    expect(m.getItemPackaging).toHaveBeenCalledWith(77)
    expect(wrapper.find('[data-test="packaging-section"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('stock.packaging.load_failed')
    expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined()

    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(m.createItem).toHaveBeenCalledTimes(1)
    expect(m.saveProductEditor).toHaveBeenCalledWith(77, expect.objectContaining({
      row_version: 1,
      product: expect.objectContaining({ is_stocked: false }),
    }))
  })
})
