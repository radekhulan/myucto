import { flushPromises, shallowMount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { SupplierBrief } from '@/api/auth'
import { useSupplierStore } from '@/stores/supplier'
import cs from '@/i18n/cs.json'

// Otevření editoru nesmí řadit požadavky za sebe: doklad se načítá souběžně s číselníky
// a ceník se volá jednou, až s parametry hotového formuláře.

const m = vi.hoisted(() => ({
  get: vi.fn(),
  currencies: vi.fn(),
  priceList: vi.fn(),
  getWorkReport: vi.fn(),
  listAttachments: vi.fn(),
  clientGet: vi.fn(),
  listForClient: vi.fn(),
  eetCapabilities: vi.fn(),
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/codebooks', () => ({ codebooksApi: emptyApi({ currencies: m.currencies }) }))
vi.mock('@/api/invoices', () => ({
  invoicesApi: emptyApi({
    previewVarsymbol: vi.fn().mockResolvedValue({}),
    get: m.get,
    getWorkReport: m.getWorkReport,
    listAttachments: m.listAttachments,
  }),
}))
vi.mock('@/api/clients', () => ({
  clientsApi: emptyApi({ get: m.clientGet, lookupVies: vi.fn().mockResolvedValue({ valid: true, source: 'vies' }) }),
}))
vi.mock('@/api/projects', () => ({ projectsApi: emptyApi({ listForClient: m.listForClient }) }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/api/revenueCategories', () => ({ revenueCategoriesApi: emptyApi() }))
vi.mock('@/api/priceList', () => ({ priceListApi: emptyApi({ list: m.priceList }) }))
vi.mock('@/api/eet', async importOriginal => ({
  ...(await importOriginal<typeof import('@/api/eet')>()),
  eetApi: emptyApi({ capabilities: m.eetCapabilities }),
}))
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

const CURRENCIES = [{ id: 1, code: 'CZK', is_default: true }, { id: 2, code: 'EUR', is_default: false }]

async function mountEditor(path: string, gatewayName?: string, paidOnIssue: string[] = []) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/invoices/new', component: InvoiceEditor },
      { path: '/invoices/:id/edit', component: InvoiceEditor },
      { path: '/invoices/:id', component: { render: () => null } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)
  useSupplierStore().setAvailable(
    [{ id: 1, company_name: 'Syntetická firma', accounting_mode: 'double_entry', payment_gateway_name: gatewayName, paid_on_issue_methods: paidOnIssue } as unknown as SupplierBrief],
    1,
    true,
  )
  return shallowMount(InvoiceEditor, {
    global: {
      plugins: [router, pinia, createI18n({ legacy: false, locale: 'cs', messages: { cs: { payment_method: cs.payment_method } }, missingWarn: false, fallbackWarn: false })],
      directives: { math: {} },
      renderStubDefaultSlot: true,
      stubs: { PartnerIdentityLine: { template: '<p><slot /></p>' } },
    },
  })
}

describe('InvoiceEditor.vue (vydané) - souběžné načtení při otevření', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.priceList.mockResolvedValue({ data: [] })
    m.getWorkReport.mockResolvedValue(null)
    m.listAttachments.mockResolvedValue([])
    m.listForClient.mockResolvedValue([])
    m.eetCapabilities.mockResolvedValue(null)
    m.clientGet.mockResolvedValue({ id: 3, company_name: 'Odběratel s.r.o.', ic: '12345678', dic: '' })
  })

  it('úprava: doklad se načítá před doběhnutím číselníků a ceník jde jednou s jeho parametry', async () => {
    m.get.mockResolvedValue({
      id: 7, status: 'draft', invoice_type: 'invoice', client_id: 3, currency_id: 2, currency: 'EUR',
      issue_date: '2026-11-02', tax_date: '2026-11-03', due_date: '2026-11-16', items: [], tags: [],
    })
    let resolveCurrencies: (v: unknown) => void = () => {}
    m.currencies.mockReturnValue(new Promise(resolve => { resolveCurrencies = resolve }))

    const wrapper = await mountEditor('/invoices/7/edit')
    await flushPromises()

    expect(m.get).toHaveBeenCalledWith(7)
    expect(m.priceList).not.toHaveBeenCalled()
    expect(m.getWorkReport).not.toHaveBeenCalled()

    resolveCurrencies(CURRENCIES)
    await flushPromises()

    expect(m.getWorkReport).toHaveBeenCalledWith(7)
    expect(m.listAttachments).toHaveBeenCalledWith(7)
    expect(m.listForClient).toHaveBeenCalledWith(3)
    expect(m.priceList).toHaveBeenCalledTimes(1)
    expect(m.priceList).toHaveBeenCalledWith(expect.objectContaining({ currency: 'EUR', client_id: 3, rate_date: '2026-11-03' }))
    wrapper.unmount()
  })

  it.each([
    { status: 'draft', snapshot: null, label: 'Platební brána (Stripe)' },
    { status: 'issued', snapshot: null, label: 'Platební brána' },
    { status: 'issued', snapshot: 'GoPay', label: 'Platební brána (GoPay)' },
  ])('na dokladu ($status) zobrazí $label', async ({ status, snapshot, label }) => {
    m.get.mockResolvedValue({
      id: 7, status, invoice_type: 'invoice', client_id: 3, currency_id: 1, currency: 'CZK',
      issue_date: '2026-11-02', tax_date: '2026-11-02', due_date: '2026-11-16', items: [],
      payment_method: 'card_online', payment_gateway_name: snapshot,
    })
    m.currencies.mockResolvedValue(CURRENCIES)

    const wrapper = await mountEditor('/invoices/7/edit?force=1', 'Stripe')
    await flushPromises()
    try {
      expect(wrapper.get('option[value="card_online"]').text()).toBe(label)
    } finally {
      wrapper.unmount()
    }
  })

  it('nový doklad: ceník se při otevření načte jen jednou', async () => {
    m.currencies.mockResolvedValue(CURRENCIES)

    const wrapper = await mountEditor('/invoices/new')
    await flushPromises()

    expect(m.get).not.toHaveBeenCalled()
    expect(m.priceList).toHaveBeenCalledTimes(1)
    expect(m.priceList).toHaveBeenCalledWith(expect.objectContaining({ currency: 'CZK' }))
    wrapper.unmount()
  })

  it('nový doklad s odběratelem z URL: ceník jednou až s odběratelem', async () => {
    m.currencies.mockResolvedValue(CURRENCIES)
    m.clientGet.mockResolvedValue({
      id: 3, company_name: 'Odběratel s.r.o.', ic: '12345678', dic: '', currency_default_id: 2, currency_default: 'EUR', language: 'cs',
    })

    const wrapper = await mountEditor('/invoices/new?client_id=3')
    await flushPromises()

    expect(m.priceList).toHaveBeenCalledTimes(1)
    expect(m.priceList).toHaveBeenCalledWith(expect.objectContaining({ currency: 'EUR', client_id: 3 }))
    wrapper.unmount()
  })

  it('EET: forma uhrazená vystavením předvybere přijetí platby, ostatní volbu nemění', async () => {
    m.currencies.mockResolvedValue(CURRENCIES)
    m.eetCapabilities.mockResolvedValue({ enabled: true, actions: { accept_payment: true } })

    const wrapper = await mountEditor('/invoices/new', undefined, ['card'])
    await flushPromises()
    const method = wrapper.get('select:has(option[value="card_online"])')
    const checked = () => wrapper.get<HTMLInputElement>('[data-test="eet-on-save"] input:checked').element.value
    try {
      expect(checked()).toBe('none')
      await method.setValue('card')
      expect(checked()).toBe('accept')
      await method.setValue('bank_transfer')
      expect(checked()).toBe('none')
      await wrapper.get('[data-test="eet-on-save"] input[value="qr"]').setValue(true)
      await method.setValue('cash')
      expect(checked()).toBe('qr')
    } finally {
      wrapper.unmount()
    }
  })
})
