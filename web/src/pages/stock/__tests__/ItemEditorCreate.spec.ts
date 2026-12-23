import { beforeEach, describe, expect, it, vi } from 'vitest'
import { DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'
import type { TablePrefs } from '@/api/preferences'

const m = vi.hoisted(() => ({
  createItem: vi.fn(),
  getProduct: vi.fn(),
  saveProductEditor: vi.fn(),
  getItemPackaging: vi.fn(),
  getCustomerPrices: vi.fn(),
  permissions: ['eshop.write', 'stock.items.write'],
}))

const preferences = ref<Record<string, TablePrefs>>({})
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: async () => undefined,
    getPagePrefs: (page: string) => computed(() => preferences.value[page] ?? {}),
    patchPagePrefs: (page: string, patch: TablePrefs) => {
      preferences.value = { ...preferences.value, [page]: { ...preferences.value[page], ...patch } }
    },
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
  useAuthStore: () => ({ canWrite: (permission: string) => m.permissions.includes(permission) }),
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

/** Pole sekce E-shop parametry podle popisku: zaškrtávátko je uvnitř popisku, ostatní pole vedle něj. */
function eshopField(wrapper: VueWrapper, text: string) {
  const label = wrapper.findAll('label').find(item => item.text() === text)!.element
  return new DOMWrapper(label.querySelector('input') ?? label.parentElement!.querySelector('input, select')!)
}

describe('ItemEditor založení karty', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    preferences.value = {}
    m.permissions = ['eshop.write', 'stock.items.write']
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
    expect(wrapper.find('[data-test="not-stocked-hint"]').exists()).toBe(false)
    await stocked.find('input[type="checkbox"]').setValue(false)
    expect(wrapper.find('[data-test="not-stocked-hint"]').exists()).toBe(true)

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

  it('přepnutí vzhledu zachová rozepsané jednotky a šarže při přechodu do editace', async () => {
    const { router, wrapper } = await mountNewItem()
    const editor = wrapper.get('[data-document-density]')
    const toggle = wrapper.get('[data-test="document-density-toggle"] button')
    const unit = eshopField(wrapper, 'stock.items.field_unit')
    const tracking = eshopField(wrapper, 'stock.tracking.mode')
    const originalUnit = unit.element
    await wrapper.get('input[required]').setValue('Nová karta')
    await unit.setValue('bal')
    await tracking.setValue('lot')
    expect(editor.attributes('data-document-density')).toBe('comfortable')

    await toggle.trigger('click')
    expect(editor.attributes('data-document-density')).toBe('compact')
    expect(preferences.value['document-density.stock-item']).toEqual({ density: 'compact' })
    expect(eshopField(wrapper, 'stock.items.field_unit').element).toBe(originalUnit)
    expect((unit.element as HTMLInputElement).value).toBe('bal')
    expect((tracking.element as HTMLSelectElement).value).toBe('lot')

    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(m.createItem).toHaveBeenCalledWith(expect.objectContaining({ unit: 'bal', tracking_mode: 'lot' }))
    expect(router.currentRoute.value.fullPath).toBe('/stock/items/77/edit')
    expect(wrapper.get('[data-document-density]').attributes('data-document-density')).toBe('compact')

    await wrapper.get('[data-test="document-density-toggle"] button').trigger('click')
    expect(wrapper.get('[data-document-density]').attributes('data-document-density')).toBe('comfortable')
    wrapper.unmount()
  })

  it('pošle při založení i e-shop parametry z formuláře', async () => {
    const { wrapper } = await mountNewItem()
    await wrapper.find('input[required]').setValue('Nová karta')
    await eshopField(wrapper, 'eshop.item.field_pricing_base').setValue('manual')
    await eshopField(wrapper, 'eshop.item.field_weight_g').setValue('250')
    await eshopField(wrapper, 'eshop.item.field_warranty_months').setValue('24')
    await eshopField(wrapper, 'eshop.item.field_delivery_days').setValue('3')
    await eshopField(wrapper, 'eshop.item.field_export').setValue(true)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(m.createItem).toHaveBeenCalledWith(expect.objectContaining({
      name: 'Nová karta',
      is_stocked: true,
      manufacturer_id: null,
      pricing_base: 'manual',
      weight_g: 250,
      warranty_months: 24,
      delivery_days: 3,
      export_eshop: true,
    }))
  })

  it('bez práva e-shopu nepovolí e-shop parametry, ale zachová volbu Skladová položka', async () => {
    m.permissions = ['stock.items.write']
    const { wrapper } = await mountNewItem()
    await wrapper.find('input[required]').setValue('Nová karta')
    for (const field of ['manufacturer', 'pricing_base', 'weight_g', 'warranty_months', 'delivery_days', 'export']) {
      expect(eshopField(wrapper, `eshop.item.field_${field}`).attributes('disabled')).toBeDefined()
    }
    const stocked = eshopField(wrapper, 'eshop.item.field_is_stocked')
    expect(stocked.attributes('disabled')).toBeUndefined()
    await stocked.setValue(false)

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const payload = m.createItem.mock.calls[0][0]
    expect(payload).toMatchObject({ name: 'Nová karta', is_stocked: false })
    for (const field of ['manufacturer_id', 'warranty_months', 'delivery_days', 'export_eshop', 'weight_g', 'pricing_base']) {
      expect(payload).not.toHaveProperty(field)
    }
  })
})
