import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'

// Stejné číslo dokladu u dodavatele (issue #140): server vrátí 409 s nabídkou potvrzení,
// editor se zeptá a po souhlasu uloží znovu s allow_duplicate_number. Bez souhlasu
// zůstává chyba a druhý pokus se neposílá.

const m = vi.hoisted(() => ({
  get: vi.fn(),
  update: vi.fn(),
  overview: vi.fn(),
  getDocument: vi.fn(),
  saveDocument: vi.fn(),
  warning: vi.fn(),
  push: vi.fn(),
  dimensionsEnabled: false,
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '301' }, query: {} }),
  useRouter: () => ({ push: m.push, replace: vi.fn() }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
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
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: vi.fn().mockResolvedValue([]) } }))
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
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number, c?: string) => `${v} ${c ?? ''}`.trim(),
  formatDate: (d: string) => d,
}))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: m.warning, info: vi.fn() }),
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useRowFocus', () => ({ focusLastRow: vi.fn() }))
vi.mock('@/directives/vMath', () => ({ evalMath: { mounted: vi.fn(), updated: vi.fn() } }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => true,
    canWrite: () => true,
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

function duplicateError() {
  return Object.assign(new Error('dup'), {
    response: { status: 409, data: { error: { code: 'vendor_invoice_duplicate', message: 'dup', can_confirm: true } } },
  })
}

describe('InvoiceEditor.vue — stejné číslo dokladu u dodavatele', () => {
  beforeEach(() => {
    m.get.mockReset().mockResolvedValue(makeInvoice())
    m.update.mockReset()
    m.warning.mockReset()
    m.push.mockReset()
    m.overview.mockReset().mockResolvedValue({ enabled: false, group: null, types: [], values: [] })
  })

  it('možná duplicita s jiným datem vystavení: varování s prolinkem na existující doklad', async () => {
    m.update.mockResolvedValueOnce({
      ...makeInvoice(),
      _warnings: ['vendor_invoice_likely_duplicate'],
      _warning_meta: { vendor_invoice_likely_duplicate: { matches: [{
        id: 88, vendor_invoice_number: 'FP-301', issue_date: '2026-06-03', total_with_vat: 1210, currency: 'CZK', status: 'received', varsymbol: null,
      }] } },
    })
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(m.update).toHaveBeenCalledTimes(1)
    const call = m.warning.mock.calls.find(c => c[0] === 'purchase_invoice.warning.vendor_invoice_likely_duplicate')
    expect(call?.[1]?.label).toBe('purchase_invoice.warning.vendor_invoice_likely_duplicate_open')
    call?.[1]?.handler()
    expect(m.push).toHaveBeenCalledWith('/purchase-invoices/88')
  })

  it('po potvrzení uloží doklad znovu s allow_duplicate_number', async () => {
    m.update.mockRejectedValueOnce(duplicateError()).mockResolvedValueOnce({ ...makeInvoice(), _warnings: [] })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(confirm).toHaveBeenCalledOnce()
    expect(m.update).toHaveBeenCalledTimes(2)
    expect(m.update.mock.calls[0][1].allow_duplicate_number).toBeUndefined()
    expect(m.update.mock.calls[1][1].allow_duplicate_number).toBe(true)
    expect(m.update.mock.calls[1][1]).not.toHaveProperty('advance_paid_amount')
    confirm.mockRestore()
  })

  it('bez potvrzení zůstane chyba a druhý pokus se nepošle', async () => {
    m.update.mockRejectedValueOnce(duplicateError())
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(m.update).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-error-banner]').exists()).toBe(true)
    confirm.mockRestore()
  })

  it('shoda se stornovaným dokladem: vlastní text a po odmítnutí odkaz na vrácení ze storna', async () => {
    m.update.mockRejectedValueOnce(Object.assign(new Error('storno'), {
      response: { status: 409, data: { error: { code: 'vendor_invoice_duplicate', message: 'storno', can_confirm: true, cancelled_duplicate_id: 77 } } },
    }))
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(confirm).toHaveBeenCalledWith('purchase_invoice.duplicate_number_confirm_cancelled')
    expect(m.update).toHaveBeenCalledTimes(1)
    const link = wrapper.findAllComponents({ name: 'RouterLink' }).find(l => l.props('to') === '/purchase-invoices/77')
    expect(link?.text()).toContain('purchase_invoice.duplicate_cancelled_open')
    confirm.mockRestore()
  })
})

describe('InvoiceEditor.vue — uložení uhrazené zálohy', () => {
  it.each([undefined, 0])('posílá částku jen při vlastní změně pole (%s)', async (manualValue) => {
    const invoice = { ...makeInvoice(), advance_paid_amount: 400 }
    m.get.mockReset().mockResolvedValue(invoice)
    m.update.mockReset().mockResolvedValue(invoice)
    m.overview.mockReset().mockResolvedValue({ enabled: false, group: null, types: [], values: [] })
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()

    if (manualValue !== undefined) {
      await wrapper.get('input[type="number"][step="0.01"][min="0"]').setValue(manualValue)
    }
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(m.update).toHaveBeenCalledOnce()
    expect(m.update.mock.calls[0][1].advance_paid_amount).toBe(manualValue)
  })
})
