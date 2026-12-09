import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'

const m = vi.hoisted(() => ({
  get: vi.fn(),
  overview: vi.fn(),
  release: null as null | (() => void),
  listAccounts: vi.fn(),
  vendor: null as null | Record<string, unknown>,
  verifyAccount: vi.fn(),
}))
const phoneRef = ref(false)

vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => phoneRef, installPhoneViewport: () => {} }))

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '301' }, query: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => new Promise<void>(resolve => { m.release = resolve }),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${Object.values(params).join(' ')}` : key, locale: { value: 'cs' } }),
}))
vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: {
    get: m.get,
    create: vi.fn(),
    update: vi.fn(),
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
  dimensionsApi: { overview: m.overview, getDocument: vi.fn(), saveDocument: vi.fn() },
  compactDimensions: () => ({}),
}))
vi.mock('@/api/invoices', () => ({ PAYMENT_METHODS: ['bank_transfer', 'cash', 'card', 'direct_debit'] }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: m.listAccounts, listPostingRules: vi.fn().mockResolvedValue({}) } }))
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
vi.mock('@/api/paymentOrders', () => ({ paymentOrdersApi: { verifyAccount: m.verifyAccount } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (v: number, c?: string) => `${v} ${c ?? ''}`.trim() }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
vi.mock('@/composables/useRowFocus', () => ({ focusLastRow: vi.fn() }))
vi.mock('@/directives/vMath', () => ({ evalMath: { mounted: vi.fn(), updated: vi.fn() } }))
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
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({
    currentSupplierId: 1,
    currentSupplier: { accounting_mode: 'double_entry', stock_enabled: false, dimensions_enabled: false },
  }),
}))

import InvoiceEditor from '@/pages/purchase-invoices/InvoiceEditor.vue'
import { setLoadedDisplayPrefs } from '@/composables/useDisplayPrefs'

function makeInvoice(): PurchaseInvoice {
  const item = (id: number) => ({
    id, description: `Položka ${id}`, quantity: 1, duration_minutes: null, unit: 'ks',
    unit_price_without_vat: 100, vat_rate_id: 1, order_index: id, expense_kind: null,
    accrual_from: null, accrual_to: null, stock_item_id: null,
  })
  return {
    id: 301, vendor_id: 5, vendor_invoice_number: 'FP-301', varsymbol: '301', document_kind: 'invoice',
    issue_date: '2026-06-01', tax_date: '2026-06-01', due_date: '2026-06-15', received_at: '2026-06-02',
    currency_id: 1, currency: 'CZK', exchange_rate: null, exchange_rate_source: 'manual',
    reverse_charge: false, vat_deduction: 'full', vat_deduction_percent: 100, tax_deductible: true,
    language: 'cs', status: 'draft', advance_paid_amount: 0, rounding: 0,
    items: [item(1), item(2)], vat_overrides: [], vat_allocations: [], locked: { is_locked: false },
  } as unknown as PurchaseInvoice
}

const stubs = {
  AutomationBadge: true,
  ConfidenceLabel: true,
  StockDescriptionField: true,
  ExpenseKindSuggestionHint: true,
  VendorPicker: {
    props: ['modelValue'],
    emits: ['resolved'],
    mounted(this: { $emit: (e: string, v: unknown) => void }) { this.$emit('resolved', m.vendor) },
    methods: { upsert() {}, reload() {} },
    template: '<div data-test="vendor-picker-stub" />',
  },
  ClientFormModal: true,
  PaymentCurrencyBlock: true,
  ExchangeRateInput: true,
  EmptyState: true,
  DocumentSidePreview: true,
  DraftPostingPreviewPanel: true,
  CapturePhotoButton: { template: '<button type="button" data-testid="capture-photo">foto</button>' },
}

const tick = () => new Promise(resolve => setTimeout(resolve, 0))
async function arrive(prefs: Record<string, unknown>) {
  await tick()
  setLoadedDisplayPrefs(prefs)
  m.release?.()
  await flushPromises()
  await tick()
  await flushPromises()
}


describe('InvoiceEditor.vue (přijaté) - rozbalovací nápovědy polí', () => {
  beforeEach(() => {
    m.get.mockReset().mockResolvedValue({ ...makeInvoice(), reverse_charge: true } as unknown as PurchaseInvoice)
    m.overview.mockReset().mockResolvedValue({ enabled: false, group: null, types: [], values: [] })
    m.release = null
    m.listAccounts.mockReset().mockResolvedValue([])
    m.vendor = null
    m.verifyAccount.mockReset()
    setLoadedDisplayPrefs({})
    phoneRef.value = false
  })
  afterEach(() => { vi.restoreAllMocks() })

  async function mounted() {
    const wrapper = mount(InvoiceEditor, { global: { stubs }, attachTo: document.body })
    await flushPromises()
    await arrive({})
    return wrapper
  }

  it('dlouhé nápovědy Naše číslo a Datum dodání jsou sbalené a ikona je rozbalí', async () => {
    const wrapper = await mounted()
    for (const test of ['hint-varsymbol', 'hint-delivery-date']) {
      const hint = wrapper.get(`[data-test="${test}"]`)
      expect(hint.isVisible()).toBe(false)
      const toggle = wrapper.get(`[data-test="info-toggle"][aria-controls="${hint.attributes('id')}"]`)
      expect(toggle.attributes('aria-expanded')).toBe('false')
      expect(toggle.attributes('aria-label')).toBe('common.field_hint_show')
      await toggle.trigger('click')
      expect(hint.isVisible()).toBe(true)
      expect(toggle.attributes('aria-expanded')).toBe('true')
    }
    wrapper.unmount()
  })

  it('u reverse charge zůstane vidět první věta, zdůvodnění se rozbalí přes Více', async () => {
    const wrapper = await mounted()
    const block = wrapper.get('[data-test="hint-tax-date-rc"]')
    expect(block.text()).toContain('purchase_invoice.fields.tax_date_rc_hint')
    const toggle = block.get('[data-test="info-toggle"]')
    const more = wrapper.get(`#${toggle.attributes('aria-controls')}`)
    expect(more.isVisible()).toBe(false)
    expect(toggle.text()).toBe('common.field_hint_more')
    await toggle.trigger('click')
    expect(more.isVisible()).toBe(true)
    expect(more.text()).toBe('purchase_invoice.fields.tax_date_rc_hint_more')
    expect(toggle.text()).toBe('common.field_hint_less')
    wrapper.unmount()
  })

  it('období odpočtu ukáže krátkou větu, právní zdůvodnění je sbalené', async () => {
    m.get.mockResolvedValue(makeInvoice())
    const wrapper = await mounted()
    const short = wrapper.get('[data-test="hint-vat-claim"]')
    const toggle = short.get('[data-test="info-toggle"]')
    const more = wrapper.get(`#${toggle.attributes('aria-controls')}`)
    expect(more.isVisible()).toBe(false)
    await toggle.trigger('click')
    expect(more.isVisible()).toBe(true)
    expect(more.text()).toBe('purchase_invoice.fields.vat_claim_hint_more')
    wrapper.unmount()
  })
})
