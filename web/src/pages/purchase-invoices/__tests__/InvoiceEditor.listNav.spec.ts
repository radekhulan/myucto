import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'
import { readListNavContext, writeListNavContext } from '@/composables/useListNavigation'

// Editor otevřený z detailu, na který se přišlo ze seznamu: odkazy zpět vedou na seznam
// se stejnými filtry a volba „Po uložení otevřít další doklad" pokračuje dalším dokladem.

const m = vi.hoisted(() => ({
  get: vi.fn(),
  update: vi.fn(),
  overview: vi.fn(),
  getDocument: vi.fn(),
  saveDocument: vi.fn(),
  dimensionsEnabled: false,
  saveAndPostEnabled: false,
  canPost: true,
  push: vi.fn(),
  replace: vi.fn(),
  info: vi.fn(),
  transition: vi.fn(),
  postPurchase: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '301' }, query: {} }),
  useRouter: () => ({
    push: m.push,
    replace: m.replace,
    resolve: (to: unknown) => ({ fullPath: typeof to === 'string' ? to : JSON.stringify(to) }),
    beforeEach: () => () => {},
  }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a :href="to"><slot /></a>' },
}))

vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }),
}))

vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: {
    get: m.get,
    create: vi.fn(),
    update: m.update,
    transition: m.transition,
    uploadPdf: vi.fn(),
    deletePdf: vi.fn(),
    pdfUrl: () => '',
    expenseSuggestions: vi.fn().mockResolvedValue({ items: {} }),
    dismissExtractionWarning: vi.fn(),
    acceptAiPostingSuggestion: vi.fn(),
    rejectAiPostingSuggestion: vi.fn(),
    listGrouped: vi.fn().mockResolvedValue({ data: [] }),
  },
}))

vi.mock('@/api/dimensions', () => ({
  dimensionsApi: { overview: m.overview, getDocument: m.getDocument, saveDocument: m.saveDocument },
  compactDimensions: (map: Record<number, number | null> | null | undefined) => {
    const out: Record<number, number> = {}
    for (const [k, v] of Object.entries(map ?? {})) if (v) out[Number(k)] = v
    return out
  },
}))

vi.mock('@/api/invoices', () => ({ PAYMENT_METHODS: ['bank_transfer', 'cash', 'card', 'direct_debit'] }))
vi.mock('@/api/accounting', () => ({
  accountingApi: { listAccounts: vi.fn().mockResolvedValue([]), listPostingRules: vi.fn().mockResolvedValue({}), postPurchase: m.postPurchase },
  postingErrorI18nKey: () => null,
}))
vi.mock('@/api/codebooks', () => ({
  codebooksApi: {
    vatRates: vi.fn().mockResolvedValue([{ id: 1, rate_percent: 21, is_default: true }]),
    currencies: vi.fn().mockResolvedValue([{ id: 1, code: 'CZK', label: 'Kč' }]),
    units: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/api/stock', () => ({ stockApi: { searchItems: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/expenseCategories', () => ({ expenseCategoriesApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/projects', () => ({ projectsApi: { list: vi.fn().mockResolvedValue({ data: [] }) } }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/settings', () => ({ settingsApi: { createCurrency: vi.fn() } }))
vi.mock('@/api/clients', () => ({ clientsApi: { getVatStatus: vi.fn() } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (v: number, c?: string) => `${v} ${c ?? ''}`.trim() }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: m.info }),
}))
vi.mock('@/composables/useAccountingPeriodToast', () => ({ useAccountingPeriodToast: () => vi.fn() }))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useRowFocus', () => ({ focusLastRow: vi.fn() }))
vi.mock('@/directives/vMath', () => ({ evalMath: { mounted: vi.fn(), updated: vi.fn() } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: (key: string) => (key === 'accounting.journal.post' ? m.canPost : true),
    get saveAndPostEnabled() { return m.saveAndPostEnabled },
    isClientRole: false,
    isSuperadmin: false,
    hasCommercialFeatures: true,
    user: { id: 1 },
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({
    currentSupplierId: 1,
    currentSupplier: { accounting_mode: 'double_entry', stock_enabled: false, dimensions_enabled: m.dimensionsEnabled },
  }),
}))

import InvoiceEditor from '@/pages/purchase-invoices/InvoiceEditor.vue'

function item(id: number, description: string) {
  return {
    id,
    description,
    quantity: 1,
    duration_minutes: null,
    unit: 'ks',
    unit_price_without_vat: 100,
    vat_rate_id: 1,
    order_index: id,
    expense_kind: null,
    accrual_from: null,
    accrual_to: null,
    stock_item_id: null,
  }
}

function makeInvoice(): PurchaseInvoice {
  return {
    id: 301,
    vendor_id: 5,
    vendor_invoice_number: 'FP-301',
    varsymbol: '301',
    document_kind: 'invoice',
    issue_date: '2026-06-01',
    tax_date: '2026-06-01',
    due_date: '2026-06-15',
    received_at: '2026-06-02',
    currency_id: 1,
    currency: 'CZK',
    exchange_rate: null,
    exchange_rate_source: 'manual',
    reverse_charge: false,
    vat_deduction: 'full',
    vat_deduction_percent: 100,
    tax_deductible: true,
    language: 'cs',
    status: 'draft',
    advance_paid_amount: 0,
    rounding: 0,
    items: [item(1, 'Materiál A'), item(2, 'Materiál B')],
    vat_overrides: [],
    vat_allocations: [],
    locked: { is_locked: false },
  } as unknown as PurchaseInvoice
}

const stubs = {
  AutomationBadge: true,
  ConfidenceLabel: true,
  StockDescriptionField: true,
  ExpenseKindSuggestionHint: true,
  VendorPicker: true,
  ClientFormModal: true,
  PdfDropzone: true,
  PaymentCurrencyBlock: true,
  ExchangeRateInput: true,
  EmptyState: true,
  DocumentSidePreview: true,
}

const LIST_PATH = '/purchase-invoices?status=draft&q=kontrola'
const OPEN_NEXT_KEY = 'myinvoice.purchase-invoice-editor.open-next.1'

function listContext(ids: number[], currentId = 301) {
  writeListNavContext('purchase-invoices', {
    ids, firstPage: 1, lastPage: 1, pages: 1, params: { status: 'draft' },
    listPath: LIST_PATH, scope: '1', openedId: null, currentId,
  })
}

function invoiceWith(id: number, status: string): PurchaseInvoice {
  return { ...makeInvoice(), id, status } as PurchaseInvoice
}

describe('InvoiceEditor.vue (přijaté) - kontext seznamu a další doklad po uložení', () => {
  beforeEach(() => {
    sessionStorage.clear()
    localStorage.clear()
    m.get.mockReset().mockImplementation((id: number) => Promise.resolve(invoiceWith(id, id === 303 ? 'received' : 'draft')))
    m.update.mockReset().mockResolvedValue({ ...makeInvoice(), _warnings: [] })
    m.overview.mockReset().mockResolvedValue({ enabled: false, group: null, types: [], values: [] })
    m.push.mockReset()
    m.replace.mockReset().mockResolvedValue(undefined)
    m.info.mockReset()
    m.transition.mockReset().mockResolvedValue(invoiceWith(301, 'received'))
    m.postPurchase.mockReset().mockResolvedValue({})
    m.saveAndPostEnabled = false
    m.canPost = true
  })
  afterEach(() => { sessionStorage.clear(); localStorage.clear() })

  async function mounted() {
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()
    return wrapper
  }

  async function save(wrapper: Awaited<ReturnType<typeof mounted>>) {
    await wrapper.find('form').trigger('submit')
    await flushPromises()
  }

  it('odkazy zpět vedou na seznam se stejnými filtry', async () => {
    listContext([300, 301, 302])
    const wrapper = await mounted()
    expect(wrapper.get('[data-test="purchase-editor-back-to-list"]').attributes('href')).toBe(LIST_PATH)
    expect(wrapper.get('[data-test="purchase-editor-back"]').attributes('href')).toBe(LIST_PATH)
  })

  it('bez kontextu seznamu vede zpět na celý seznam a volba není', async () => {
    const wrapper = await mounted()
    expect(wrapper.find('[data-test="purchase-editor-open-next"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="purchase-editor-back-to-list"]').attributes('href')).toBe('/purchase-invoices')
  })

  it('u posledního dokladu seznamu volba není', async () => {
    listContext([300, 301])
    const wrapper = await mounted()
    expect(wrapper.find('[data-test="purchase-editor-open-next"]').exists()).toBe(false)
  })

  it('volba je ve výchozím stavu vypnutá: Uložit otevře detail uloženého dokladu a kontext zachová', async () => {
    listContext([300, 301, 302])
    const wrapper = await mounted()
    const box = wrapper.get('[data-test="purchase-editor-open-next"] input').element as HTMLInputElement
    expect(box.checked).toBe(false)
    await save(wrapper)
    expect(m.push).toHaveBeenCalledWith('/purchase-invoices/301')
    expect(m.replace).not.toHaveBeenCalled()
    expect(readListNavContext('purchase-invoices')).toMatchObject({ currentId: 301, ids: [300, 301, 302] })
  })

  it('zapnutá volba se pamatuje pro uživatele v localStorage', async () => {
    listContext([300, 301, 302])
    const wrapper = await mounted()
    await wrapper.get('[data-test="purchase-editor-open-next"] input').setValue(true)
    expect(localStorage.getItem(OPEN_NEXT_KEY)).toBe('1')
    const again = await mounted()
    expect((again.get('[data-test="purchase-editor-open-next"] input').element as HTMLInputElement).checked).toBe(true)
    await again.get('[data-test="purchase-editor-open-next"] input').setValue(false)
    expect(localStorage.getItem(OPEN_NEXT_KEY)).toBeNull()
  })

  it('se zapnutou volbou otevře další koncept seznamu v editoru', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    listContext([300, 301, 302])
    const wrapper = await mounted()
    await save(wrapper)
    expect(m.update).toHaveBeenCalledTimes(1)
    expect(m.get).toHaveBeenLastCalledWith(302)
    expect(m.replace).toHaveBeenCalledWith({ name: 'purchase-invoice-edit', params: { id: 302 } })
    expect(m.push).not.toHaveBeenCalled()
    expect(readListNavContext('purchase-invoices')).toMatchObject({ openedId: 302, listPath: LIST_PATH })
  })

  it('se zapnutou volbou otevře další doklad mimo koncept v detailu', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    listContext([301, 303])
    const wrapper = await mounted()
    await save(wrapper)
    expect(m.replace).toHaveBeenCalledWith({ name: 'purchase-invoice-detail', params: { id: 303 } })
    expect(m.push).not.toHaveBeenCalled()
  })

  it('platí i pro Uložit a zaúčtovat', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    m.saveAndPostEnabled = true
    listContext([300, 301, 302])
    const wrapper = await mounted()
    await wrapper.get('[data-test="save-and-post"]').trigger('click')
    await flushPromises()
    expect(m.postPurchase).toHaveBeenCalledWith(301)
    expect(m.replace).toHaveBeenCalledWith({ name: 'purchase-invoice-edit', params: { id: 302 } })
    expect(m.push).not.toHaveBeenCalled()
  })

  it('nezdařené zaúčtování nechá uživatele na detailu uloženého dokladu', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    m.saveAndPostEnabled = true
    m.postPurchase.mockRejectedValueOnce(new Error('zamčené období'))
    listContext([300, 301, 302])
    const wrapper = await mounted()
    await wrapper.get('[data-test="save-and-post"]').trigger('click')
    await flushPromises()
    expect(m.push).toHaveBeenCalledWith('/purchase-invoices/301')
    expect(m.replace).not.toHaveBeenCalled()
  })

  it('u posledního dokladu zůstane na detailu a oznámí, že byl poslední', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    listContext([300, 301])
    const wrapper = await mounted()
    await save(wrapper)
    expect(m.push).toHaveBeenCalledWith('/purchase-invoices/301')
    expect(m.info).toHaveBeenCalledWith('purchase_invoice.actions.open_next_last')
  })

  it('bez kontextu seznamu zapnutá volba nic nemění', async () => {
    localStorage.setItem(OPEN_NEXT_KEY, '1')
    const wrapper = await mounted()
    await save(wrapper)
    expect(m.push).toHaveBeenCalledWith('/purchase-invoices/301')
    expect(m.info).not.toHaveBeenCalled()
  })
})
