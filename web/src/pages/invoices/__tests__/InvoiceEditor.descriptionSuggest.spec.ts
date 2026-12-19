import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'

// Našeptávač dříve použitých popisů položek je volba firmy (migrace 2480). Bez ní dostane
// pole popisu stejné vlastnosti jako dřív a nic se nenačítá; s ní pole popisy nabízí
// a výběr z ceníku zůstává beze změny.

const m = vi.hoisted(() => ({
  create: vi.fn(),
  update: vi.fn(),
  itemDescriptions: vi.fn(),
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/codebooks', () => ({
  codebooksApi: emptyApi({ currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', is_default: true }]) }),
}))
vi.mock('@/api/invoices', () => ({
  invoicesApi: emptyApi({ previewVarsymbol: vi.fn().mockResolvedValue({}), create: m.create, update: m.update, itemDescriptions: m.itemDescriptions }),
}))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: emptyApi() }))
vi.mock('@/api/priceList', () => ({ priceListApi: emptyApi({ list: vi.fn().mockResolvedValue({ data: [] }) }) }))
vi.mock('@/api/cash', () => ({ cashApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({
  accountingApi: { listPostingRules: vi.fn().mockResolvedValue({}), listAccounts: vi.fn().mockResolvedValue([]) },
}))
vi.mock('@/api/client', () => ({
  api: { get: vi.fn().mockResolvedValue({ data: [] }), post: vi.fn().mockResolvedValue({ data: {} }) },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
    saveAndPostEnabled: false,
    isClientRole: false,
    isSuperadmin: false,
    hasCommercialFeatures: true,
    user: { id: 1 },
  }),
}))

import InvoiceEditor from '../InvoiceEditor.vue'
import StockDescriptionField from '@/components/ui/StockDescriptionField.vue'

async function mountEditor(suggest: boolean | undefined) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/invoices/new', component: InvoiceEditor },
      { path: '/invoices/:id', component: { render: () => null } },
    ],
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
    [{ id: 1, company_name: 'Syntetická firma', accounting_mode: 'double_entry', invoice_item_description_suggest: suggest } as unknown as SupplierBrief],
    1,
    true,
  )
  await flushPromises()
  return wrapper
}

describe('InvoiceEditor.vue (vydané) - našeptávač popisů položek', () => {
  it('bez volby firmy pole popisu našeptávač nemá a nic nenačítá', async () => {
    const wrapper = await mountEditor(undefined)
    const fields = wrapper.findAllComponents(StockDescriptionField)
    expect(fields.length).toBeGreaterThan(0)
    for (const field of fields) {
      expect(field.props('textSuggest')).toBe(false)
      field.vm.$emit('suggest', 'servis')
    }
    await flushPromises()
    expect(m.itemDescriptions).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('se zapnutou volbou načte popisy pro řádek a předá je poli', async () => {
    m.itemDescriptions.mockResolvedValue(['Servis kotle, roční prohlídka'])
    const wrapper = await mountEditor(true)
    const field = wrapper.findAllComponents(StockDescriptionField)[0]!
    expect(field.props('textSuggest')).toBe(true)
    field.vm.$emit('suggest', 'servis')
    await flushPromises()
    expect(m.itemDescriptions).toHaveBeenCalledWith('servis', 8, expect.any(AbortSignal))
    expect(wrapper.findAllComponents(StockDescriptionField)[0]!.props('textSuggestions')).toEqual(['Servis kotle, roční prohlídka'])
    wrapper.unmount()
  })
})
