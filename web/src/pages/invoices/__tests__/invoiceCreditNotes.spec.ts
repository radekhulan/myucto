import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { shallowMount, flushPromises, RouterLinkStub } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { api } from '@/api/client'
import type { Invoice, InvoiceCreditNote } from '@/api/invoices'
import { formatMoney } from '@/composables/useFormat'

const m = vi.hoisted(() => ({
  invoice: {} as Partial<Invoice>,
  get: vi.fn(),
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({
  invoicesApi: emptyApi({
    get: m.get,
    getWorkReport: vi.fn(async () => null),
    pdfUrl: (id: number) => `/api/invoices/${id}/pdf`,
  }),
}))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: emptyApi() }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: (permission: string) => permission !== 'eet', canWrite: () => true, isClientRole: false, isSuperadmin: false,
    isCompanyAdminRole: false, hasCommercialFeatures: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_evidence', stock_enabled: false } }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }),
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import InvoiceDetail from '../InvoiceDetail.vue'

async function detail() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/:id', component: { render: () => null } }],
  })
  await router.push('/invoices/9')
  const wrapper = shallowMount(InvoiceDetail, {
    global: {
      plugins: [router],
      stubs: { DocumentPreviewSplit: { template: '<div><slot /></div>' }, RouterLink: RouterLinkStub },
    },
  })
  await flushPromises()
  return wrapper
}

const creditNote = (id: number, status: InvoiceCreditNote['status'], varsymbol: string | null = `D-${id}`): InvoiceCreditNote =>
  ({ id, varsymbol, status, issue_date: '2026-12-08', total_with_vat: -820, currency: 'CZK' })

describe('dobropisy na detailu faktury', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] })
    m.invoice = {
      id: 9, client_id: 3, invoice_type: 'invoice', status: 'issued',
      varsymbol: 'F-9', currency: 'CZK', language: 'cs',
      issue_date: '2026-12-08', tax_date: '2026-12-08', due_date: '2026-12-22',
      totals: { without_vat: 788.43, vat: 165.57, with_vat: 954, rounding: 0, advance_paid_amount: 0, amount_to_pay: 954 },
      amount_to_pay: 954, paid_total: 0, items: [], vat_breakdown: [],
    }
    m.get.mockImplementation(async () => m.invoice)
  })
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('vypíše dobropisy s odkazem, datem, stavem a částkou a sečte jen vystavené nestornované', async () => {
    m.invoice.credit_notes = [
      creditNote(31, 'issued'),
      creditNote(32, 'paid'),
      creditNote(33, 'cancelled'),
      creditNote(34, 'draft', null),
    ]
    const wrapper = await detail()

    const section = wrapper.get('[data-test="invoice-credit-notes"]')
    const rows = section.findAll('[data-test="invoice-credit-note"]')
    expect(rows).toHaveLength(4)
    const links = wrapper.findAllComponents(RouterLinkStub).map(link => link.props('to'))
    expect(links.filter(to => typeof to === 'string' && to.startsWith('/invoices/')))
      .toEqual(['/invoices/31', '/invoices/32', '/invoices/33', '/invoices/34'])
    expect(rows[0].text()).toContain('D-31')
    expect(rows[0].text()).toContain(formatMoney(-820, 'CZK'))
    expect(rows[3].text()).toContain('#34')
    expect(rows.map(row => row.find('span').classes())).toEqual([
      expect.arrayContaining(['badge-issued']),
      expect.arrayContaining(['badge-paid']),
      expect.arrayContaining(['badge-cancelled']),
      expect.arrayContaining(['badge-draft']),
    ])
    expect(wrapper.get('[data-test="invoice-credit-notes-total"]').text()).toBe(formatMoney(-1640, 'CZK'))
    wrapper.unmount()
  })

  it('bez dobropisů sekci neukáže', async () => {
    m.invoice.credit_notes = []
    const wrapper = await detail()

    expect(wrapper.find('[data-test="invoice-credit-notes"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
