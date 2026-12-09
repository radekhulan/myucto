import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { ref } from 'vue'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'

const m = vi.hoisted(() => ({
  get: vi.fn(),
  overview: vi.fn(),
  release: null as null | (() => void),
  listAccounts: vi.fn(),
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
  VendorPicker: true,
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

const openRows = (wrapper: VueWrapper) => wrapper.findAll('[data-test="item-details-row"]').length
const openMobile = (wrapper: VueWrapper) => wrapper.findAll('[data-test="item-details-toggle-mobile"]')
  .filter(b => b.attributes('aria-expanded') === 'true').length

describe('InvoiceEditor.vue (přijaté) - účetní pohled', () => {
  beforeEach(() => {
    m.get.mockReset().mockResolvedValue(makeInvoice())
    m.overview.mockReset().mockResolvedValue({ enabled: false, group: null, types: [], values: [] })
    m.release = null
    m.listAccounts.mockReset().mockResolvedValue([{ id: 1, account_code: '501', name: 'Spotřeba materiálu', account_type: 'expense', is_active: true, parent_id: null, is_synthetic: true }])
    setLoadedDisplayPrefs({})
    phoneRef.value = false
  })
  afterEach(() => { vi.restoreAllMocks() })

  async function mounted(prefs: Record<string, unknown>) {
    const wrapper = mount(InvoiceEditor, { global: { stubs } })
    await flushPromises()
    await arrive(prefs)
    return wrapper
  }

  it('bez předvolby jsou podrobnosti položek zabalené', async () => {
    const wrapper = await mounted({})
    expect(openRows(wrapper)).toBe(0)
    expect(openMobile(wrapper)).toBe(0)
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    expect(toggle.attributes('aria-pressed')).toBe('false')
    expect(toggle.text()).toBe('accounting_view.show')
  })

  it('s předvolbou Rozbalovat Zaúčtování se editor otevře v účetním pohledu, i když předvolba přijde pozdě', async () => {
    const wrapper = await mounted({ posting_open: true })
    expect(openRows(wrapper)).toBe(2)
    expect(openMobile(wrapper)).toBe(2)
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    expect(toggle.attributes('aria-pressed')).toBe('true')
    expect(toggle.text()).toBe('accounting_view.hide')
  })

  it('přepínač rozbalí a zabalí všechny položky a šipka dál funguje', async () => {
    const wrapper = await mounted({})
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    await toggle.trigger('click')
    expect(openRows(wrapper)).toBe(2)
    expect(openMobile(wrapper)).toBe(2)

    await wrapper.findAll('[data-test="item-details-toggle"]')[1].trigger('click')
    expect(openRows(wrapper)).toBe(1)

    await toggle.trigger('click')
    expect(openRows(wrapper)).toBe(0)
    expect(openMobile(wrapper)).toBe(0)
  })

  it('v účetním pohledu se rozbalí i nově přidaná položka', async () => {
    const wrapper = await mounted({ posting_open: true })
    const add = wrapper.findAll('button').find(b => b.text() === 'purchase_invoice.items.add')!
    await add.trigger('click')
    expect(openRows(wrapper)).toBe(3)
  })

  it('přepnutí v editoru předvolbu neukládá', async () => {
    const wrapper = await mounted({})
    await wrapper.get('[data-test="accounting-view-toggle"]').trigger('click')
    const { storedDisplayPrefs } = await import('@/composables/useDisplayPrefs')
    expect(storedDisplayPrefs.value).toEqual({})
  })

  it('výchozí volba účtu ukáže účet, na který se položka zaúčtuje', async () => {
    const wrapper = await mounted({ posting_open: true })
    const defaultOption = () => wrapper.findAll('[data-test="item-account-column"]')[0].find('option').text()
    expect(defaultOption()).toBe('purchase_invoice.items.expense_account_default')

    wrapper.findComponent({ name: 'DraftPostingPreviewPanel' }).vm.$emit('loaded', {
      lines: [], balanced: true, already_posted: null, item_defaults: [{ order_index: 0, account_code: '501' }],
    })
    await flushPromises()
    expect(defaultOption()).toBe('purchase_invoice.items.expense_account_default_resolved 501 Spotřeba materiálu')
    expect(wrapper.findAll('[data-test="item-account-column"]')[1].find('option').text()).toBe('purchase_invoice.items.expense_account_default')

    wrapper.findComponent({ name: 'DraftPostingPreviewPanel' }).vm.$emit('loaded', null)
    await flushPromises()
    expect(defaultOption()).toBe('purchase_invoice.items.expense_account_default')
  })

  it('v účetním pohledu jsou účet a druh nákladu v podřádku pod položkou, ne ve sloupci', async () => {
    const wrapper = await mounted({})
    const headers = () => wrapper.findAll('th').map(th => th.text())
    expect(headers()).toContain('purchase_invoice.items.expense_kind')
    expect(wrapper.find('[data-test="item-account-column"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="item-accounting-row"]').exists()).toBe(false)

    await wrapper.get('[data-test="accounting-view-toggle"]').trigger('click')
    expect(headers()).not.toContain('purchase_invoice.items.account_column')
    expect(headers()).not.toContain('purchase_invoice.items.expense_kind')
    const rows = wrapper.findAll('[data-test="item-accounting-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].get('td').attributes('colspan')).toBe('7')
    expect(rows[0].find('.justify-end').exists()).toBe(true)
    expect(rows[0].find('[data-test="item-account-column"]').exists()).toBe(true)
    expect(rows[0].find('[data-test="item-kind-compact"]').exists()).toBe(true)
    expect(rows[0].find('[data-test="item-accrual-add"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-test="item-account-column"]')).toHaveLength(2)
    expect(wrapper.find('[data-test="item-expense-account"]').exists()).toBe(false)

    await wrapper.findAll('[data-test="item-account-column"]')[0].setValue('501')
    await wrapper.findAll('[data-test="item-kind-compact"]')[0].setValue('material')
    const vm = wrapper.vm as unknown as { form: { items: Array<{ expense_account_code: string | null, expense_kind: string | null }> } }
    expect(vm.form.items[0].expense_account_code).toBe('501')
    expect(vm.form.items[0].expense_kind).toBe('material')

    await wrapper.get('[data-test="accounting-view-toggle"]').trigger('click')
    expect(headers()).toContain('purchase_invoice.items.expense_kind')
    expect(wrapper.find('[data-test="item-kind-compact"]').exists()).toBe(false)
  })

  it('náhled zápisu stojí hned pod položkami', async () => {
    const wrapper = await mounted({ posting_open: true })
    const panel = wrapper.findComponent({ name: 'DraftPostingPreviewPanel' })
    expect(panel.exists()).toBe(true)
    expect(panel.element.previousElementSibling?.contains(wrapper.get('[data-test="accounting-view-toggle"]').element)).toBe(true)
  })

  it('v úzkém formuláři má popis minimální šířku a účet je kompaktní', async () => {
    const wrapper = await mounted({ posting_open: true })
    expect(wrapper.get('[data-test="item-description-header"]').classes()).toContain('min-w-48')
    const account = wrapper.findAll('[data-test="item-account-column"]')[0]
    expect(account.classes()).toContain('text-xs')
    expect(account.attributes('title')).toBe('purchase_invoice.items.expense_account_default')
    const kind = wrapper.findAll('[data-test="item-kind-compact"]')[0]
    expect(kind.classes()).toContain('text-xs')
    expect(kind.classes()).toContain('border-neutral-300')
    expect(kind.classes()).not.toContain('border-transparent')
  })

  it('přepínač účetního pohledu je tlačítko s ikonou a zvýrazněným zapnutým stavem', async () => {
    const wrapper = await mounted({})
    const toggle = wrapper.get('[data-test="accounting-view-toggle"]')
    expect(toggle.find('svg').exists()).toBe(true)
    expect(toggle.classes()).toContain('h-8!')
    expect(toggle.classes()).toContain('border-neutral-300')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-pressed')).toBe('true')
    expect(toggle.classes()).toContain('bg-primary-50')
  })

  it('v účetním pohledu se rozbalení a smazání položky přesune do posledního sloupce', async () => {
    const wrapper = await mounted({ posting_open: true })
    const lastCells = wrapper.findAll('tbody > tr').map(tr => tr.findAll('td').at(-1)!)
      .filter(td => td?.find('button[title="purchase_invoice.items.remove"]').exists())
    expect(lastCells).toHaveLength(2)
    expect(lastCells[0].find('[data-test="item-details-toggle"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-test="item-details-toggle"]')).toHaveLength(2)
  })
})
