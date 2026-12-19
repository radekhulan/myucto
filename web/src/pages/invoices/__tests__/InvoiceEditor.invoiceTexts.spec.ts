import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import type { InvoicePayload } from '@/api/invoices'
import { useSupplierStore } from '@/stores/supplier'

// Popis faktury (#522): nepovinné pole v hlavičce editoru. Prázdné se posílá jako null,
// vyplněné oříznuté. Interní poznámka (#389) je volba firmy: bez ní pole není a klíč se
// neposílá (server uloženou poznámku nechá být).

const m = vi.hoisted(() => ({
  create: vi.fn(),
  update: vi.fn(),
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
  invoicesApi: emptyApi({ previewVarsymbol: vi.fn().mockResolvedValue({}), create: m.create, update: m.update }),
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

interface EditorVm {
  form: { invoice_description: string; internal_note: string }
  buildPayload: (items: never[]) => InvoicePayload
  saveDocument: (payload: InvoicePayload) => Promise<void>
}

async function mountEditor(tagsEnabled = true, internalNoteEnabled = false) {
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
    [{ id: 1, company_name: 'Syntetická firma', accounting_mode: 'double_entry', tags_enabled: tagsEnabled, invoice_internal_note_enabled: internalNoteEnabled } as unknown as SupplierBrief],
    1,
    true,
  )
  await flushPromises()
  return wrapper
}

describe('InvoiceEditor.vue (vydané) - popis faktury', () => {
  it('nabídne pole popisu a bez vyplnění ho pošle jako null', async () => {
    const wrapper = await mountEditor()
    expect(wrapper.find('[data-test="invoice-description"]').exists()).toBe(true)
    const vm = wrapper.vm as unknown as EditorVm
    expect(vm.buildPayload([]).invoice_description).toBeNull()
    wrapper.unmount()
  })

  it('vyplněný popis pošle oříznutý', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('[data-test="invoice-description"]').setValue('  Hosting leden 2026  ')
    const vm = wrapper.vm as unknown as EditorVm
    expect(vm.buildPayload([]).invoice_description).toBe('Hosting leden 2026')
    wrapper.unmount()
  })
})

describe('InvoiceEditor.vue (vydané) - interní poznámka', () => {
  it('bez zapnuté volby pole neukáže a poznámku neposílá', async () => {
    const wrapper = await mountEditor(true, false)
    expect(wrapper.find('[data-test="invoice-internal-note"]').exists()).toBe(false)
    expect('internal_note' in (wrapper.vm as unknown as EditorVm).buildPayload([])).toBe(false)
    wrapper.unmount()
  })

  it('se zapnutou volbou pole ukáže a poznámku pošle', async () => {
    const wrapper = await mountEditor(true, true)
    await wrapper.get('[data-test="invoice-internal-note"]').setValue('  Platí přes leasing\nkontakt pan Novák ')
    const vm = wrapper.vm as unknown as EditorVm
    expect(vm.buildPayload([]).internal_note).toBe('Platí přes leasing\nkontakt pan Novák')
    vm.form.internal_note = ''
    expect(vm.buildPayload([]).internal_note).toBeNull()
    wrapper.unmount()
  })
})
