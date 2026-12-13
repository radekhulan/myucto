import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

// Detail vydané faktury: dotazy, které potřebují jen id z URL, startují spolu
// s načtením dokladu. Výsledky se použijí až po úspěšném načtení dokladu.

const m = vi.hoisted(() => ({
  resolveInvoice: (_: unknown) => {},
  rejectInvoice: (_: unknown) => {},
  get: vi.fn(),
  activity: vi.fn(),
  getWorkReport: vi.fn(),
  listPdfs: vi.fn(),
  listAttachments: vi.fn(),
  listPayments: vi.fn(),
  openingBalance: vi.fn(),
  documentsForInvoice: vi.fn(),
  sourceReceipts: vi.fn(),
  reportSales: vi.fn(),
  fifoFrom: null as string | null,
  accountingRead: true,
}))

const invoice = {
  id: 9, supplier_id: 1, client_id: 4, status: 'sent', invoice_type: 'invoice',
  varsymbol: '2610001', currency: 'CZK', total: 1210, amount_to_pay: 1210, paid_total: 0,
  issue_date: '2026-10-01', tax_date: '2026-10-01', due_date: '2026-10-15',
  items: [], public_token: null, public_viewed_at: null,
}

function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/api/invoices', () => ({
  invoicesApi: emptyApi({
    get: m.get,
    activity: m.activity,
    getWorkReport: m.getWorkReport,
    listPdfs: m.listPdfs,
    listAttachments: m.listAttachments,
    listPayments: m.listPayments,
    openingBalance: m.openingBalance,
  }),
}))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi({ documentsForInvoice: m.documentsForInvoice, sourceReceipts: m.sourceReceipts, reportSales: m.reportSales }) }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: (key: string) => key !== 'accounting' || m.accountingRead,
    canWrite: () => true,
    isClientRole: false,
    isSuperadmin: false,
    isCompanyAdminRole: true,
    hasCommercialFeatures: true,
    invoicePublicLinksEnabled: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({
    currentSupplierId: 1,
    currentSupplier: { accounting_mode: 'double_entry', stock_enabled: true, stock_fifo_from: m.fifoFrom },
  }),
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

type DetailVm = {
  invoice: { id: number } | null
  error: string
  activity: unknown[]
  pdfHistory: unknown[]
  attachments: unknown[]
  stockCardDocuments: { id: number }[]
  fifoReport: { items: { invoice_item_id: number }[] } | null
}

async function mountDetail() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/invoices/:id', component: { render: () => null } }],
  })
  await router.push('/invoices/9')
  const wrapper = mount({ ...InvoiceDetail, render: () => null }, { global: { plugins: [router] } })
  return { wrapper, vm: wrapper.vm as unknown as DetailVm }
}

describe('detail vydané faktury: souběžné načtení', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.get.mockImplementation(() => new Promise((resolve, reject) => {
      m.resolveInvoice = resolve
      m.rejectInvoice = reject
    }))
    m.activity.mockResolvedValue([{ id: 1 }])
    m.getWorkReport.mockResolvedValue(null)
    m.listPdfs.mockResolvedValue([{ id: 2 }])
    m.listAttachments.mockResolvedValue([{ id: 3 }])
    m.listPayments.mockResolvedValue({ payments: [], bank_transactions: [] })
    m.openingBalance.mockResolvedValue({ in_opening: false })
    m.documentsForInvoice.mockResolvedValue([{ id: 41 }])
    m.sourceReceipts.mockResolvedValue([])
    m.fifoFrom = null
    m.accountingRead = true
  })

  it('dotazy jen s id startují dřív, než doklad dorazí', async () => {
    const { wrapper, vm } = await mountDetail()
    await flushPromises()

    expect(m.get).toHaveBeenCalledWith(9)
    for (const call of [m.activity, m.getWorkReport, m.listPdfs, m.listAttachments, m.documentsForInvoice, m.sourceReceipts]) {
      expect(call).toHaveBeenCalledWith(9)
    }
    // Závislé na stavu dokladu čekají na doklad.
    expect(m.listPayments).not.toHaveBeenCalled()
    expect(m.openingBalance).not.toHaveBeenCalled()
    // Výsledky se nepoužijí, dokud doklad nedorazí.
    expect(vm.activity).toEqual([])
    expect(vm.pdfHistory).toEqual([])

    m.resolveInvoice(invoice)
    await flushPromises()

    expect(vm.invoice?.id).toBe(9)
    expect(vm.activity).toEqual([{ id: 1 }])
    expect(vm.pdfHistory).toEqual([{ id: 2 }])
    expect(vm.attachments).toEqual([{ id: 3 }])
    expect(vm.stockCardDocuments.map(d => d.id)).toEqual([41])
    expect(m.listPayments).toHaveBeenCalledWith(9)
    expect(m.openingBalance).toHaveBeenCalledWith(9)
    expect(m.reportSales).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('načte FIFO až u vydané skladové faktury a spojí pouze její řádky', async () => {
    m.fifoFrom = '2026-10-01'
    m.reportSales.mockResolvedValue({
      fifo_available: true,
      items: [{ invoice_item_id: 12, fifo: { status: 'complete', gross_profit_czk: '30.00' } }],
      pagination: { pages: 1 },
    })
    const { wrapper, vm } = await mountDetail()
    await flushPromises()
    expect(m.reportSales).not.toHaveBeenCalled()
    m.resolveInvoice({ ...invoice, items: [{ id: 12, stock_item_id: 7 }] })
    await flushPromises()
    expect(m.reportSales).toHaveBeenCalledExactlyOnceWith({ invoice_id: 9, include_fifo: true, per_page: 500 })
    expect(vm.fifoReport?.items[0]?.invoice_item_id).toBe(12)
    wrapper.unmount()
  })

  it('u uživatele bez čtení účetnictví náklady nepoptává', async () => {
    m.fifoFrom = '2026-10-01'
    m.accountingRead = false
    const { wrapper } = await mountDetail()
    await flushPromises()
    m.resolveInvoice({ ...invoice, items: [{ id: 12, stock_item_id: 7 }] })
    await flushPromises()
    expect(m.reportSales).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('chyba jednoho dotazu neovlivní ostatní', async () => {
    m.listPdfs.mockRejectedValue(new Error('boom'))
    const { wrapper, vm } = await mountDetail()
    m.resolveInvoice(invoice)
    await flushPromises()

    expect(vm.error).toBe('')
    expect(vm.pdfHistory).toEqual([])
    expect(vm.activity).toEqual([{ id: 1 }])
    expect(vm.attachments).toEqual([{ id: 3 }])
    wrapper.unmount()
  })

  it('když se doklad nenačte, souběžné výsledky se nepoužijí', async () => {
    const { wrapper, vm } = await mountDetail()
    m.rejectInvoice(new Error('nenalezeno'))
    await flushPromises()

    expect(vm.invoice).toBeNull()
    expect(vm.error).not.toBe('')
    expect(vm.activity).toEqual([])
    expect(vm.attachments).toEqual([])
    expect(vm.stockCardDocuments).toEqual([])
    expect(m.listPayments).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
