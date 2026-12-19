import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'
import { priceListApi } from '@/api/priceList'

const toastMock = vi.hoisted(() => ({ warning: vi.fn(), success: vi.fn(), error: vi.fn(), info: vi.fn() }))

vi.mock('@/api/clients', () => ({ clientsApi: { get: vi.fn().mockResolvedValue({ id: 8, company_name: 'Test' }) } }))
vi.mock('@/api/projects', () => ({ projectsApi: { listForClient: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/preferences', () => ({
  preferencesApi: { getPreferences: vi.fn().mockResolvedValue({}), listFilters: vi.fn().mockResolvedValue([]) },
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: vi.fn().mockResolvedValue([]),
    currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', is_default: true }]),
    units: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/priceList', () => ({
  priceListApi: {
    list: vi.fn().mockResolvedValue({ data: [] }),
    resolve: vi.fn().mockResolvedValue({ description: 'Servis kola', unit: 'ks', unit_price_without_vat: 500, vat_rate_id: null }),
  },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => toastMock }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/invoices', async importOriginal => {
  const actual = await importOriginal<typeof import('@/api/invoices')>()
  return {
    ...actual,
    invoicesApi: {
      ...actual.invoicesApi,
      get: vi.fn(),
      getWorkReport: vi.fn().mockResolvedValue(null),
      listAttachments: vi.fn().mockResolvedValue([]),
      previewVarsymbol: vi.fn().mockResolvedValue({ varsymbol: '123', has_template: true }),
    },
  }
})

import InvoiceEditor from '../InvoiceEditor.vue'

async function mountEditor(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/new', component: InvoiceEditor }],
  })
  await router.push(path)
  const pinia = createPinia()
  useSupplierStore(pinia).setAvailable([{ id: 1, is_vat_payer: true, is_identified: false } as SupplierBrief], 1)
  const i18n = createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false, messages: { cs: {} } })
  const wrapper = shallowMount(InvoiceEditor, { global: { plugins: [router, pinia, i18n], directives: { math: {} } } })
  await flushPromises()
  const vm = wrapper.vm as unknown as {
    form: { is_simplified: boolean; client_id: number | null; currency_id: number; items: Array<Record<string, unknown>> }
    selectedPriceListItemId: number | null
    addPriceListItem: () => Promise<void>
  }
  return { wrapper, vm }
}

describe('Vložení z ceníku do faktury (#574)', () => {
  beforeEach(() => {
    vi.mocked(priceListApi.resolve).mockClear()
    toastMock.warning.mockClear()
  })

  it('zjednodušený doklad bez odběratele vloží obecnou cenu ceníku', async () => {
    const { wrapper, vm } = await mountEditor('/invoices/new?simplified=1')
    expect(vm.form.is_simplified).toBe(true)
    expect(vm.form.client_id).toBeNull()
    expect(vm.form.currency_id).toBe(1)

    vm.selectedPriceListItemId = 5
    await vm.addPriceListItem()
    await flushPromises()

    expect(toastMock.warning).not.toHaveBeenCalled()
    expect(priceListApi.resolve).toHaveBeenCalledWith(5, expect.objectContaining({ client_id: 0, currency_id: 1 }))
    expect(vm.form.items.some(item => item.description === 'Servis kola' && item.unit_price_without_vat === 500)).toBe(true)
    wrapper.unmount()
  })

  it('běžná faktura bez odběratele dál chce nejdřív vybrat zákazníka', async () => {
    const { wrapper, vm } = await mountEditor('/invoices/new')
    expect(vm.form.is_simplified).toBe(false)
    vm.form.client_id = null

    vm.selectedPriceListItemId = 5
    await vm.addPriceListItem()

    expect(toastMock.warning).toHaveBeenCalledWith('invoice.price_list_requires_context')
    expect(priceListApi.resolve).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
