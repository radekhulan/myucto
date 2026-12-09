import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'

// Ověření DIČ ve VIES jde na externí službu a bez cache trvá i desítky sekund. Editor
// vystaveného dokladu ho proto nesmí čekat: zbytek dokladu (výkaz, přílohy) se načte hned
// a stav VIES se doplní, až služba odpoví.

const m = vi.hoisted(() => ({
  get: vi.fn(),
  getWorkReport: vi.fn(),
  listAttachments: vi.fn(),
  clientGet: vi.fn(),
  lookupVies: vi.fn(),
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
  invoicesApi: emptyApi({
    previewVarsymbol: vi.fn().mockResolvedValue({}),
    get: m.get,
    getWorkReport: m.getWorkReport,
    listAttachments: m.listAttachments,
  }),
}))
vi.mock('@/api/clients', () => ({
  clientsApi: emptyApi({ get: m.clientGet, lookupVies: m.lookupVies }),
}))
vi.mock('@/api/projects', () => ({ projectsApi: emptyApi() }))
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

async function mountEditor() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/invoices/:id/edit', component: InvoiceEditor },
      { path: '/invoices/:id', component: { render: () => null } },
    ],
  })
  await router.push('/invoices/7/edit')
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)
  useSupplierStore().setAvailable(
    [{ id: 1, company_name: 'Syntetická firma', accounting_mode: 'double_entry' } as unknown as SupplierBrief],
    1,
    true,
  )
  const wrapper = shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: {} }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
      stubs: { PartnerIdentityLine: { template: '<p><slot /></p>' } },
    },
  })
  await flushPromises()
  return wrapper
}

describe('InvoiceEditor.vue (vydané) - ověření VIES na pozadí', () => {
  it('načte výkaz a přílohy, i když VIES ještě neodpověděl, a stav doplní později', async () => {
    m.get.mockResolvedValue({ id: 7, status: 'issued', client_id: 3, currency: 'CZK', issue_date: '2026-12-01', tax_date: '2026-12-01', due_date: '2026-12-15', items: [], tags: [] })
    m.getWorkReport.mockResolvedValue(null)
    m.listAttachments.mockResolvedValue([])
    m.clientGet.mockResolvedValue({ id: 3, company_name: 'Odběratel s.r.o.', ic: '12345678', dic: 'CZ12345678', is_vat_payer: true })
    let answer: (v: unknown) => void = () => {}
    m.lookupVies.mockReturnValue(new Promise(resolve => { answer = resolve }))

    const wrapper = await mountEditor()

    expect(m.lookupVies).toHaveBeenCalledWith('CZ12345678')
    expect(m.getWorkReport).toHaveBeenCalledWith(7)
    expect(m.listAttachments).toHaveBeenCalledWith(7)
    expect(wrapper.get('[data-test="client-vies"]').text()).toBe('invoice.vies.checking_short')

    answer({ valid: true, name: 'Odběratel s.r.o.', source: 'vies' })
    await flushPromises()
    const vies = wrapper.get('[data-test="client-vies"]')
    expect(vies.text()).toBe('invoice.vies.valid_short')
    expect(vies.text()).not.toContain('CZ12345678')
    expect(vies.attributes('title')).toBe('Odběratel s.r.o.')
    wrapper.unmount()
  })
})
