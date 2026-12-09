import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { shallowMount, flushPromises, RouterLinkStub } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { api } from '@/api/client'
import type { Invoice } from '@/api/invoices'
import type { ActionItem } from '@/components/ui/ActionBar.vue'
import { formatMoney } from '@/composables/useFormat'

// Pozastávka (zádržné) v detailu vystavené faktury: blok jen u faktury, která ji má,
// „Uhrazeno bez pozastávky" předvyplní částečnou úhradu a splatnost se mění samostatnou akcí.

const m = vi.hoisted(() => ({
  invoice: {} as Partial<Invoice>,
  get: vi.fn(),
  setRetention: vi.fn(),
  canWrite: (_: string): boolean => true,
}))

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({
  invoicesApi: emptyApi({
    get: m.get,
    setRetention: m.setRetention,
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
    canRead: (permission: string) => permission !== 'eet', canWrite: (p: string) => m.canWrite(p), isClientRole: false, isSuperadmin: false,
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
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import InvoiceDetail from '../InvoiceDetail.vue'

interface DetailVm {
  invoiceActions: ActionItem[]
  partialOpen: boolean
  partialAmount: string
  retentionDialogOpen: boolean
  retentionDueDraft: string
  retentionNoteDraft: string
  saveRetention: () => Promise<void>
}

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

const visible = (vm: DetailVm) => vm.invoiceActions.filter(a => a.show === undefined || a.show).map(a => a.key)

describe('pozastávka v detailu faktury', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite = () => true
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] })
    m.invoice = {
      id: 9, client_id: 3, invoice_type: 'invoice', status: 'issued',
      varsymbol: 'F-9', currency: 'CZK', language: 'cs',
      issue_date: '2026-12-01', tax_date: '2026-12-01', due_date: '2026-12-15',
      totals: { without_vat: 10000, vat: 0, with_vat: 10000, rounding: 0, advance_paid_amount: 0, amount_to_pay: 10000 },
      amount_to_pay: 10000, paid_total: 0, items: [], vat_breakdown: [],
      retention_mode: null, retention_percent: null, retention_amount: 0, retention_due_date: null, retention_note: null,
      retention_state: null,
    }
    m.get.mockImplementation(async () => m.invoice)
  })
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('bez pozastávky blok, štítek ani akce pozastávky nevykreslí', async () => {
    const wrapper = await detail()
    expect(wrapper.find('[data-test="retention-block"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="retention-badge"]').exists()).toBe(false)
    const keys = visible(wrapper.vm as unknown as DetailVm)
    expect(keys).not.toContain('paid-without-retention')
    expect(keys).not.toContain('retention-due')
    wrapper.unmount()
  })

  it('s pozastávkou ukáže blok, štítek, stav a akce úhrady bez pozastávky a splatnosti', async () => {
    Object.assign(m.invoice, {
      retention_mode: 'percent', retention_percent: 5, retention_amount: 500, retention_due_date: null, retention_note: 'Do předání díla',
      retention_state: { amount: 500, amount_now: 9500, outstanding_now: 9500, outstanding: 500, paid: false, due_date: null, is_due: false, is_overdue: false },
    })
    const wrapper = await detail()
    const block = wrapper.get('[data-test="retention-block"]')
    expect(block.text()).toContain(formatMoney(500, 'CZK'))
    expect(block.text()).toContain(formatMoney(9500, 'CZK'))
    expect(block.text()).toContain('invoice.retention.until_completion')
    expect(block.text()).toContain('Do předání díla')
    expect(wrapper.get('[data-test="retention-status"]').text()).toBe('invoice.retention.status_unpaid')
    expect(wrapper.find('[data-test="retention-badge"]').exists()).toBe(true)

    const vm = wrapper.vm as unknown as DetailVm
    expect(visible(vm)).toEqual(expect.arrayContaining(['paid-without-retention', 'retention-due']))
    vm.invoiceActions.find(a => a.key === 'paid-without-retention')!.run!()
    expect(vm.partialOpen).toBe(true)
    expect(vm.partialAmount).toBe('9500')
    wrapper.unmount()
  })

  it('splatnost pozastávky uloží samostatným voláním a akci skryje bez práva k úhradám', async () => {
    Object.assign(m.invoice, {
      retention_mode: 'amount', retention_percent: null, retention_amount: 800, retention_due_date: null, retention_note: null,
      retention_state: { amount: 800, amount_now: 9200, outstanding_now: 0, outstanding: 800, paid: false, due_date: '2026-12-01', is_due: true, is_overdue: true },
    })
    m.setRetention.mockResolvedValue({ ...m.invoice, retention_due_date: '2027-06-30' })
    const wrapper = await detail()
    expect(wrapper.get('[data-test="retention-status"]').text()).toBe('invoice.retention.status_overdue')
    const vm = wrapper.vm as unknown as DetailVm
    expect(visible(vm)).not.toContain('paid-without-retention')
    vm.invoiceActions.find(a => a.key === 'retention-due')!.run!()
    expect(vm.retentionDialogOpen).toBe(true)
    vm.retentionDueDraft = '2027-06-30'
    vm.retentionNoteDraft = ' Po kolaudaci '
    await vm.saveRetention()
    expect(m.setRetention).toHaveBeenCalledWith(9, { retention_due_date: '2027-06-30', retention_note: 'Po kolaudaci' })
    expect(vm.retentionDialogOpen).toBe(false)
    wrapper.unmount()

    m.canWrite = (p: string) => p !== 'invoices.mark_paid'
    const limited = await detail()
    expect(visible(limited.vm as unknown as DetailVm)).not.toContain('retention-due')
    limited.unmount()
  })
})
