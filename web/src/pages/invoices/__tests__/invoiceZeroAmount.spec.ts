import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { ActionItem } from '@/components/ui/ActionBar.vue'

const m = vi.hoisted(() => ({
  issue: vi.fn(),
  markPaid: vi.fn(),
  requestApproval: vi.fn(),
  updateApprovalStatus: vi.fn(),
  invoice: {
    id: 9, supplier_id: 1, status: 'draft', invoice_type: 'invoice',
    varsymbol: '2610001', currency: 'CZK', total: 0, amount_to_pay: 0,
    issue_date: '2026-10-01', tax_date: '2026-10-01', due_date: '2026-10-15',
    items: [], public_token: null, public_viewed_at: null,
  } as Record<string, unknown>,
}))

// Načtení detailu volá desítky endpointů; pro viditelnost akce stačí, že všechny
// odpoví prázdně a jen `get` vrátí fakturu.
function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({ invoicesApi: emptyApi({ issue: m.issue, markPaid: m.markPaid, requestApproval: m.requestApproval, updateApprovalStatus: m.updateApprovalStatus, get: vi.fn(async () => m.invoice), listPayments: vi.fn().mockResolvedValue({ payments: [], bank_transactions: [] }) }) }))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
    isClientRole: false,
    isSuperadmin: false,
    isCompanyAdminRole: true,
    hasCommercialFeatures: true,
    invoicePublicLinksEnabled: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_records', stock_enabled: false } }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import InvoiceDetail from '../InvoiceDetail.vue'

const LINES = (...prices: number[]) => prices.map(p => ({ description: 'Synthetic', quantity: 1, unit_price_without_vat: p }))

async function open<T>(read: (vm: { invoiceActions: ActionItem[]; settledWithoutPaymentText: string; invoiceStatus: string; requestApproval(): Promise<void>; approvalStatusDraft: string; updateApprovalStatus(): Promise<void> }) => T): Promise<T> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/:id', component: { render: () => null } }],
  })
  await router.push('/invoices/9')
  const wrapper = mount({ ...InvoiceDetail, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  try {
    return await read(wrapper.vm as unknown as Parameters<typeof read>[0])
  } finally {
    wrapper.unmount()
  }
}

async function shown(key: string): Promise<boolean> {
  const item = await open(vm => vm.invoiceActions.find(a => a.key === key))
  expect(item).toBeDefined()
  return Boolean(item!.show)
}

describe('nulová faktura v detailu', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.issue.mockResolvedValue({ ...m.invoice, status: 'paid', nothing_to_pay: true })
    m.markPaid.mockResolvedValue({ ...m.invoice, status: 'paid', nothing_to_pay: true })
    m.requestApproval.mockResolvedValue({ invoice: m.invoice, sent_to: [] })
    m.updateApprovalStatus.mockResolvedValue({ invoice: m.invoice })
    Object.assign(m.invoice, { status: 'draft', amount_to_pay: 0, items: LINES(12000, -12000), parent_invoice_id: null, paid_total: 0, advance_paid_amount: 0, nothing_to_pay: undefined })
  })

  afterEach(() => {
    setLoadedDisplayPrefs(null)
    vi.restoreAllMocks()
  })

  it('koncept jde vystavit', async () => {
    expect(await shown('issue')).toBe(true)
  })

  it('při vypnutém potvrzování se na nulu přesto ptá a posílá potvrzení až po souhlasu', async () => {
    setLoadedDisplayPrefs({ skip_issue_invoice: true })
    const prompt = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    await open(async vm => {
      const action = vm.invoiceActions.find(a => a.key === 'issue')!
      await action.run!()
      expect(prompt).toHaveBeenCalledWith(expect.stringContaining('zeroInvoice.confirm_issue'))
      expect(m.issue).not.toHaveBeenCalled()
      await action.run!()
      expect(m.issue).toHaveBeenCalledExactlyOnceWith(9, { confirm_zero_invoice: true })
      expect(vm.invoiceStatus).toBe('no_payment')
    })
  })

  it('pro auto-vystavení po žádosti či ručním schválení vyžaduje souhlas', async () => {
    const prompt = vi.spyOn(window, 'confirm').mockReturnValue(false)
    await open(async vm => {
      vm.approvalStatusDraft = 'approved'
      await vm.requestApproval()
      await vm.updateApprovalStatus()
      expect(m.requestApproval).not.toHaveBeenCalled()
      expect(m.updateApprovalStatus).not.toHaveBeenCalled()
      prompt.mockReturnValue(true)
      await vm.requestApproval()
      await vm.updateApprovalStatus()
      expect(m.requestApproval).toHaveBeenCalledExactlyOnceWith(9, { confirm_zero_invoice: true })
      expect(m.updateApprovalStatus).toHaveBeenCalledExactlyOnceWith(9, 'approved', undefined, { confirm_zero_invoice: true })
    })
  })

  it('starší vystavenou fakturu lze vyřídit bez vytváření platby a poděkování', async () => {
    m.invoice.status = 'issued'
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await open(async vm => {
      const action = vm.invoiceActions.find(a => a.key === 'mark-paid')!
      expect(action.show).toBe(true)
      expect(action.label).toBe('zeroInvoice.resolve')
      await action.run!()
      expect(m.markPaid).toHaveBeenCalledWith(9, expect.any(String), { sendThanks: false })
    })
  })

  it('nezobrazuje fiktivní platbu, ale nezatají přeplatek ani skutečnou úhradu', async () => {
    m.invoice.status = 'paid'
    expect(await open(vm => vm.settledWithoutPaymentText)).toBe('zeroInvoice.nothing_to_pay')
    expect(await open(vm => vm.invoiceStatus)).toBe('no_payment')
    expect(await shown('unmark-paid')).toBe(false)
    m.invoice.paid_total = 100
    expect(await open(vm => vm.invoiceStatus)).not.toBe('no_payment')
    m.invoice.amount_to_pay = 100
    expect(await open(vm => vm.settledWithoutPaymentText)).toBe('invoice.payments.imported_without_details')
  })

  it('odpočet zálohy na řádku není nulová faktura', async () => {
    m.invoice.items = [...LINES(12000), { ...LINES(-12000)[0], advance_invoice_id: 33 }]
    expect(await shown('issue')).toBe(true)
    m.invoice.status = 'paid'
    expect(await open(vm => vm.invoiceStatus)).toBe('paid')
  })

  it.each([
    ['se zápornou částkou', -100, LINES(12000, -12100)],
    ['jen se zápornými řádky', 0, LINES(-0.4)],
    ['s textem místo částky', 0, [{ ...LINES(0)[0], item_kind: 'text' }]],
    ['s chybějící cenou', 0, [{ ...LINES(0)[0], manual_price: true }]],
  ])('%s se nenabízí', async (_name, amount, items) => {
    Object.assign(m.invoice, { amount_to_pay: amount, items })
    expect(await shown('issue')).toBe(false)
    m.invoice.status = 'issued'
    expect(await shown('mark-paid')).toBe(false)
  })
})
