import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { PurchaseInvoice } from '@/api/purchaseInvoices'
import type { StockDocument } from '@/api/stock'

// ── Mockovaný stav (hoisted) ──────────────────────────────────────────────────
const m = vi.hoisted(() => ({
  get: vi.fn(),
  activity: vi.fn(),
  receiptPropose: vi.fn(),
  receiptList: vi.fn(),
  unlinkAdvance: vi.fn(),
  settlementCandidates: vi.fn(),
  taxDocumentAdvanceCandidates: vi.fn(),
  linkTaxDocumentAdvance: vi.fn(),
  unlinkTaxDocumentAdvance: vi.fn(),
  push: vi.fn(),
  route: null as null | { params: { id: string } },
  stockEnabled: false,
  stockRead: true,
  stockWrite: true,
  offsetsWrite: true,
  journalPost: true,
  accountingMode: 'double_entry',
  accountingRead: true,
  commercial: true,
  isClientRole: false,
  companyAdmin: false,
  openingBalance: vi.fn(),
  markOpeningBalance: vi.fn(),
  unmarkOpeningBalance: vi.fn(),
}))

// vue-router — useRoute (id), useRouter (push), RouterLink jako jednoduchý stub.
vi.mock('vue-router', async () => {
  const { reactive } = await vi.importActual<typeof import('vue')>('vue')
  m.route = reactive({ params: { id: '258' } })
  return {
    useRoute: () => m.route,
    useRouter: () => ({ push: m.push }),
    RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
  }
})

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))

// API klient — jen get + activity, ostatní URL/akce jsou no-op (v testu se nevolají).
vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: {
    get: m.get,
    activity: m.activity,
    unlinkAdvance: m.unlinkAdvance,
    settlementCandidates: m.settlementCandidates,
    taxDocumentAdvanceCandidates: m.taxDocumentAdvanceCandidates,
    linkTaxDocumentAdvance: m.linkTaxDocumentAdvance,
    unlinkTaxDocumentAdvance: m.unlinkTaxDocumentAdvance,
    openingBalance: m.openingBalance,
    markOpeningBalance: m.markOpeningBalance,
    unmarkOpeningBalance: m.unmarkOpeningBalance,
    pdfUrl: () => '',
    sourceUrl: () => '',
    ourPdfUrl: () => '',
    isdocUrl: () => '',
    pohodaUrl: () => '',
  },
}))

// Lepkavý přepínač bočního náhledu (useSidePreview) čte per-user preference. Bez mocku
// by se přes `@/i18n` protáhl skutečný createI18n, který tenhle test na vue-i18n nemá.
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))

vi.mock('@/composables/useFormat', () => ({
  formatMoney: (v: number, c?: string) => `${v} ${c ?? ''}`.trim(),
  formatUnitPrice: (v: number) => String(v),
  formatDate: (d: string | null | undefined) => d ?? '',
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }),
}))

vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: (permission: string) => permission === 'stock' ? m.stockRead : permission === 'accounting' ? m.accountingRead : true,
    canWrite: (permission: string) => permission === 'stock' ? m.stockWrite : permission === 'accounting.offsets' ? m.offsetsWrite
      : permission === 'accounting.journal.post' ? m.journalPost : true,
    get hasCommercialFeatures() { return m.commercial },
    get isClientRole() { return m.isClientRole },
    get isCompanyAdminRole() { return m.companyAdmin },
    isSuperadmin: false,
    user: { id: 1 },
  }),
}))

vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({
    currentSupplier: {
      get accounting_mode() { return m.accountingMode },
      get stock_enabled() { return m.stockEnabled },
    },
  }),
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: { postPurchase: vi.fn(), accountingDocumentPdfUrl: vi.fn((source: string, id: number) => `/pdf/${source}/${id}`) },
  postingErrorI18nKey: () => 'error',
  postingErrorMessage: () => 'error',
}))

vi.mock('@/api/stock', () => ({
  stockApi: { receiptPropose: m.receiptPropose, receiptList: m.receiptList },
}))

import InvoiceDetail from '@/pages/purchase-invoices/InvoiceDetail.vue'

function makeInvoice(overrides: Partial<PurchaseInvoice> = {}): PurchaseInvoice {
  return {
    id: 258,
    supplier_id: 1,
    vendor_id: 5,
    varsymbol: '2026258',
    vendor_invoice_number: 'FP-258',
    vendor_company_name: 'Dodavatel s.r.o.',
    vendor_ic: null,
    vendor_dic: null,
    document_kind: 'invoice',
    issue_date: '2026-06-01',
    tax_date: '2026-06-01',
    due_date: '2026-06-15',
    received_at: '2026-06-02',
    currency_id: 1,
    currency: 'CZK',
    exchange_rate: null,
    exchange_rate_date: null,
    exchange_rate_source: 'manual',
    reverse_charge: false,
    is_fixed_asset: false,
    vendor_is_vat_payer: true,
    vat_deduction: 'full',
    vat_deduction_percent: 100,
    tax_deductible: true,
    language: 'cs',
    note_above_items: null,
    note_below_items: null,
    vendor_snapshot: null,
    own_snapshot: null,
    total_without_vat: 1000,
    total_vat: 210,
    total_with_vat: 1210,
    rounding: 0,
    advance_paid_amount: 0,
    amount_to_pay: 1210,
    payment_currency_id: null,
    payment_currency: null,
    payment_exchange_rate: null,
    paid_amount_payment_ccy: null,
    paid_amount_invoice_ccy: null,
    exchange_diff_base: null,
    payment_account_number: null,
    payment_bank_code: null,
    payment_iban: null,
    payment_bic: null,
    payment_variable_symbol: null,
    payment_account_source: null,
    status: 'paid',
    booked_at: null,
    paid_at: '2026-06-14',
    cancelled_at: null,
    pdf_path: null,
    pdf_hash: null,
    pdf_size_bytes: null,
    pdf_original_name: null,
    pdf_uploaded_at: null,
    source_path: null,
    source_hash: null,
    source_size_bytes: null,
    source_original_name: null,
    source_format: null,
    source_uploaded_at: null,
    vat_classification_code: null,
    expense_category_id: null,
    ai_posting_suggestion: null,
    advance_purchase_invoice_id: null,
    advance_link_suggested_id: null,
    linked_advance: null,
    parent_purchase_invoice_id: null,
    linked_parent: null,
    has_parent_candidates: false,
    corrected_by: [],
    advance_link_suggestion: null,
    settled_by: null,
    has_advance_candidates: false,
    has_settlement_candidates: false,
    bank_payments: null,
    cash_payments: null,
    mark_paid_unposted: false,
    extraction_warning: null,
    created_by: 1,
    created_at: '2026-06-01',
    updated_at: '2026-06-01',
    items: [],
    vat_breakdown: [],
    ...overrides,
  } as unknown as PurchaseInvoice
}

function makeStockDocument(id: number, status: StockDocument['status'], number: string | null): StockDocument {
  return {
    id,
    supplier_id: 1,
    doc_type: 'receipt',
    origin: 'purchase_invoice',
    warehouse_id: 3,
    warehouse_to_id: null,
    doc_number: number,
    doc_date: '2026-06-02',
    description: 'Příjem z přijaté faktury',
    partner_name: 'Dodavatel s.r.o.',
    invoice_id: null,
    purchase_invoice_id: 258,
    purchase_order_id: null,
    stock_take_id: null,
    journal_entry_id: null,
    reversal_document_id: null,
    status,
    booked_at: status === 'draft' ? null : '2026-06-02 10:00:00',
    booked_by: status === 'draft' ? null : 1,
    created_by: 1,
    created_at: '2026-06-02 09:00:00',
    updated_at: '2026-06-02 10:00:00',
    allow_over_delivery: false,
    warehouse_code: 'HL',
    warehouse_name: 'Hlavní sklad',
  }
}

const stubs = {
  ActionBar: { name: 'ActionBar', props: ['actions'], template: '<div />' },
  LockedBadge: true,
  PostingBadge: true,
  WhyChip: true,
  PdfDropzone: true,
  LinkedDocumentsPanel: true,
  InvoiceBankMatchModal: { name: 'InvoiceBankMatchModal', props: ['docId'], template: '<div data-test="bank-match-modal" />' },
  StockReceiptModal: {
    name: 'StockReceiptModal',
    emits: ['close', 'created'],
    template: '<button data-test="create-receipt" @click="$emit(\'created\', { id: 777 })" />',
  },
}

const bankLinks = (wrapper: ReturnType<typeof mount>) =>
  wrapper
    .findAllComponents({ name: 'RouterLink' })
    .filter((l) => {
      const to = l.props('to') as { name?: string } | string
      return typeof to === 'object' && to?.name === 'bank-detail'
    })

describe('InvoiceDetail.vue — bankovní úhrady', () => {
  beforeEach(() => {
    m.get.mockReset()
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.receiptPropose.mockReset()
    m.receiptList.mockReset()
    m.receiptPropose.mockResolvedValue({ lines: [], cost_candidates: [], purchase_invoice_id: 258, not_receivable_kind: 'advance' })
    m.receiptList.mockResolvedValue([])
    m.push.mockReset()
    m.stockEnabled = false
    m.stockRead = true
    m.stockWrite = true
    m.offsetsWrite = true
    m.isClientRole = false
    if (m.route) m.route.params.id = '258'
  })

  it.each([
    ['period_closed', true], ['period_closing', true], ['date_locked', true],
    ['booked', false], ['posted', false], ['accountant_managed', false],
  ] as const)('klientské smazání konceptu při zámku %s: %s', async (reason, visible) => {
    m.isClientRole = true
    m.get.mockResolvedValue(makeInvoice({
      status: 'draft',
      bank_payments: [], cash_payments: [], settlement_payments: [],
      locked: { is_locked: true, reasons: [reason], booked_at: null, journal_entry_id: null,
        period_status: null, date_locked: false, accountant_managed: reason === 'accountant_managed' },
    }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    try {
      const actions = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean }[]
      expect(actions.find(a => a.key === 'delete')?.show).toBe(visible)
      expect(actions.find(a => a.key === 'edit')?.show).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it.each(['bank_payments', 'cash_payments', 'settlement_payments', 'unavailable'] as const)('klient nesmaže zamčený koncept při %s', async field => {
    m.isClientRole = true
    m.get.mockResolvedValue(makeInvoice({
      status: 'draft', paid_amount: 0,
      bank_payments: [], cash_payments: [], settlement_payments: [],
      ...(field === 'unavailable' ? { bank_payments: undefined } : { [field]: [{ id: 7 }] }),
      locked: { is_locked: true, reasons: ['period_closed'], booked_at: null, journal_entry_id: null,
        period_status: 'closed', date_locked: false, accountant_managed: false },
    }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    try {
      const actions = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean }[]
      expect(actions.find(a => a.key === 'delete')?.show).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })

  it('řádek s kartou vede na skladovou kartu v tabulce i na telefonu', async () => {
    m.stockEnabled = true
    m.get.mockResolvedValue(makeInvoice({ items: [
      { id: 1, description: 'Hrnek', quantity: 1, unit: 'ks', unit_price_without_vat: 100, vat_rate_snapshot: 21, stock_item_id: 7 },
      { id: 2, description: 'Doprava', quantity: 1, unit: 'ks', unit_price_without_vat: 50, vat_rate_snapshot: 21 },
    ] as unknown as PurchaseInvoice['items'] }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    try {
      const links = wrapper.findAllComponents({ name: 'RouterLink' }).filter(l => l.props('to') === '/stock/items/7')
      expect(links.map(l => l.text())).toEqual(['Hrnek', 'Hrnek'])
      expect(wrapper.text()).toContain('Doprava')
    } finally {
      wrapper.unmount()
    }
  })

  it('zavře párování s bankou při přechodu na jiný doklad', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'received', amount_to_pay: 1200 }))
    const errors: unknown[] = []
    const wrapper = mount(InvoiceDetail, { global: { stubs, config: { errorHandler: error => { errors.push(error) } } } })
    await flushPromises()
    expect(errors).toEqual([])
    const actions = wrapper.findComponent({ name: 'ActionBar' }).props('actions') as { key: string; run?: () => void }[]
    actions.find(action => action.key === 'bank-match')?.run?.()
    await flushPromises()
    expect(wrapper.findComponent({ name: 'InvoiceBankMatchModal' }).exists()).toBe(true)
    m.route!.params.id = '259'
    await flushPromises()
    expect(wrapper.findComponent({ name: 'InvoiceBankMatchModal' }).exists()).toBe(false)
    wrapper.unmount()
  })

  // Lišta má :desktop-inline="2": u správce by Upravit (force) odsunulo párování do „…“.
  it.each([
    ['received', ['t-paid', 'bank-match', 'force-edit']],
    ['paid', ['force-edit', 'bank-match']],
  ] as const)('Spárovat s bankou stojí u neuhrazeného dokladu hned za úhradou (%s)', async (status, expected) => {
    m.companyAdmin = true
    m.get.mockResolvedValue(makeInvoice({ status, amount_to_pay: 1210, paid_amount: 0, remaining_amount: 1210 }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    try {
      const actions = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: unknown; tier?: string }[]
      const inline = actions.filter(a => (a.show === undefined || !!a.show) && ['primary', 'secondary', undefined].includes(a.tier))
      const ordered = [...inline.filter(a => a.tier === 'primary'), ...inline.filter(a => a.tier !== 'primary')].map(a => a.key)
      expect(ordered.slice(0, expected.length)).toEqual(expected)
    } finally {
      m.companyAdmin = false
      wrapper.unmount()
    }
  })

  it('zaplacená faktura s bank_payments → odkaz(y) na bankovní výpis se správným statement_id', async () => {
    m.get.mockResolvedValue(
      makeInvoice({
        bank_payments: [
          { bank_transaction_id: 11, statement_id: 42, amount: 1000, posted_at: '2026-06-14', counterparty: 'Alfa', currency: 'CZK', journal_entry_id: 501 },
          { bank_transaction_id: 12, statement_id: 43, amount: 210, posted_at: '2026-06-15', counterparty: null, currency: 'CZK', journal_entry_id: 502 },
        ],
      }),
    )
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    const links = bankLinks(wrapper)
    expect(links).toHaveLength(2)
    expect(links[0].props('to')).toEqual({ name: 'bank-detail', params: { id: 42 } })
    expect(links[1].props('to')).toEqual({ name: 'bank-detail', params: { id: 43 } })
  })

  it('faktura bez bank_payments → žádný odkaz na bankovní výpis', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'received', paid_at: null, bank_payments: [] }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(bankLinks(wrapper)).toHaveLength(0)
  })

  it('inkaso ukáže způsob úhrady bez nadbytečného vysvětlení', async () => {
    m.get.mockResolvedValue(makeInvoice({ payment_method: 'direct_debit' }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.text()).toContain('payment_method.direct_debit')
    expect(wrapper.text()).not.toContain('payment_method.non_transfer_tooltip')
  })

  it('bankovní úhrada → proklik i na zaúčtování úhrady (deník s entry_id)', async () => {
    m.get.mockResolvedValue(
      makeInvoice({
        bank_payments: [
          { bank_transaction_id: 11, statement_id: 42, amount: 1210, posted_at: '2026-06-14', counterparty: 'Alfa', currency: 'CZK', journal_entry_id: 777 },
        ],
      }),
    )
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    const journalLinks = wrapper.findAllComponents({ name: 'RouterLink' }).filter((l) => {
      const to = l.props('to') as { name?: string; query?: { entry_id?: string } }
      return typeof to === 'object' && to?.name === 'accounting-journal' && to?.query?.entry_id === '777'
    })
    expect(journalLinks.length).toBeGreaterThanOrEqual(1)
  })

  it('hotovostní úhrada → proklik na pokladnu (register) i na zaúčtování úhrady', async () => {
    m.get.mockResolvedValue(
      makeInvoice({
        cash_payments: [
          { cash_document_id: 9, doc_number: 'VPD-2026-0003', amount: 1210, date: '2026-06-14', register_id: 3, register_name: 'Hlavní pokladna', journal_entry_id: 888, currency: 'CZK' },
        ],
      }),
    )
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    const links = wrapper.findAllComponents({ name: 'RouterLink' })
    const cashLink = links.find((l) => {
      const to = l.props('to') as { name?: string; query?: { register_id?: string } }
      return typeof to === 'object' && to?.name === 'accounting-cash' && to?.query?.register_id === '3'
    })
    const journalLink = links.find((l) => {
      const to = l.props('to') as { name?: string; query?: { entry_id?: string } }
      return typeof to === 'object' && to?.name === 'accounting-journal' && to?.query?.entry_id === '888'
    })
    expect(cashLink).toBeTruthy()
    expect(journalLink).toBeTruthy()
  })

  it('spárovaná nezaúčtovaná platba → platba se zobrazí s označením a upozorněním', async () => {
    m.get.mockResolvedValue(
      makeInvoice({
        status: 'paid',
        bank_payments: [
          { bank_transaction_id: 21, statement_id: 52, amount: 133.03, posted_at: '2026-11-24', counterparty: 'Alfa', currency: 'CZK',
            journal_entry_id: null, posted: false, posting_note: 'cross_currency', original_amount: 5.81, original_currency: 'USD' },
        ],
        bank_payments_unposted: true,
      }),
    )
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(bankLinks(wrapper)).toHaveLength(1)
    expect(wrapper.find('[data-testid="pi-bank-payment-unposted"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="pi-bank-payments-unposted"]').text()).toContain('purchase_invoice.payment_provenance.bank_unposted_cross_currency')
    expect(wrapper.text()).toContain('USD')
  })

  it('mark_paid_unposted → výrazné upozornění, žádná úhrada k prokliku', async () => {
    m.get.mockResolvedValue(
      makeInvoice({ status: 'paid', paid_at: '2026-06-14', bank_payments: [], cash_payments: [], mark_paid_unposted: true }),
    )
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.text()).toContain('purchase_invoice.payment_provenance.mark_paid_unposted')
    expect(bankLinks(wrapper)).toHaveLength(0)
  })

  it('uhrazená faktura se zaokrouhlením → uhrazeno ukazuje zaplacenou částku po zaokrouhlení', async () => {
    // Závazek je v nominálu (9 750,57), haléřový rozdíl jde při úhradě na 548; zaplaceno bylo 9 751,00.
    m.get.mockResolvedValue(makeInvoice({ status: 'paid', currency: 'CZK', total_with_vat: 9750.57, amount_to_pay: 9750.57, rounding: 0.43, paid_amount: 9750.57, remaining_amount: 0 }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-testid="pi-paid-amount"]').text()).toContain('9751 CZK')
    expect(wrapper.get('[data-testid="pi-remaining-amount"]').text()).toContain('0 CZK')
  })

  it('částečně uhrazená faktura se zaokrouhlením → uhrazeno beze změny', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'booked', currency: 'CZK', total_with_vat: 9750.57, amount_to_pay: 9750.57, rounding: 0.43, paid_amount: 5000, remaining_amount: 4750.57 }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-testid="pi-paid-amount"]').text()).toContain('5000 CZK')
  })

  it('uhrazená faktura s nedoplatkem → uhrazeno, zbývá, upozornění a akce „Vyrovnat zbytek"', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'paid', currency: 'EUR', amount_to_pay: 236.84, paid_amount: 233.17, remaining_amount: 3.67, paid_shortfall: true }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-testid="pi-paid-amount"]').text()).toContain('233.17 EUR')
    expect(wrapper.get('[data-testid="pi-remaining-amount"]').text()).toContain('3.67 EUR')
    expect(wrapper.text()).toContain('purchase_invoice.payment_summary.shortfall_note')
    const actions = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean }[]
    expect(actions.find(a => a.key === 'settle-rest')?.show).toBe(true)
  })

  it('neuhrazená faktura nabídne vzájemný zápočet s dodavatelem jen s právem k zápočtům', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'received', amount_to_pay: 1200, remaining_amount: 1200 }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const offset = () => (wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean; to?: unknown }[])
      .find(a => a.key === 'mutual-offset')
    expect(offset()?.show).toBe(true)
    expect(offset()?.to).toEqual({ name: 'accounting-offsets', query: { partner_id: '5', docs: 'purchase_invoice:258' } })

    m.offsetsWrite = false
    const denied = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    expect((denied.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean }[])
      .find(a => a.key === 'mutual-offset')?.show).toBe(false)
  })

  it('plně uhrazená faktura → bez upozornění i bez akce vyrovnání', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'paid', paid_amount: 1210, remaining_amount: 0, paid_shortfall: false }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-testid="pi-remaining-amount"]').text()).toContain('0 CZK')
    expect(wrapper.text()).not.toContain('purchase_invoice.payment_summary.shortfall_note')
    const actions = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean }[]
    expect(actions.find(a => a.key === 'settle-rest')?.show).toBe(false)
  })
})

describe('InvoiceDetail.vue — vazba daňového dokladu k platbě', () => {
  beforeEach(() => {
    m.get.mockReset()
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
  })

  it('upozorní na DDKP bez zálohy i bez finální faktury', async () => {
    m.get.mockResolvedValue(makeInvoice({ document_kind: 'tax_document' }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.text()).toContain('purchase_invoice.tax_document_link.missing')
  })

  it('neupozorní na samostatný DDKP vyúčtovaný finální fakturou', async () => {
    m.get.mockResolvedValue(makeInvoice({
      document_kind: 'tax_document',
      settled_by: {
        id: 21314,
        varsymbol: '202621314',
        vendor_invoice_number: 'FV-21314',
        document_kind: 'invoice',
        issue_date: '2026-06-30',
        total_with_vat: 1210,
        currency: 'CZK',
        status: 'paid',
      },
    }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.text()).toContain('purchase_invoice.advance_link.settled_by')
    expect(wrapper.text()).not.toContain('purchase_invoice.tax_document_link.missing')
  })

  it('naváže uhrazený DDKP na navrženou zálohu z detailu a vazbu zase zruší', async () => {
    const advance = {
      id: 901, varsymbol: 'ZAL-901', vendor_invoice_number: 'Z-901', document_kind: 'advance' as const,
      issue_date: '2026-04-08', total_with_vat: 1210, currency: 'CZK', status: 'paid' as const,
    }
    m.get.mockResolvedValue(makeInvoice({ document_kind: 'tax_document', status: 'paid' }))
    m.taxDocumentAdvanceCandidates.mockResolvedValue([
      { id: 901, varsymbol: 'ZAL-901', vendor_invoice_number: 'Z-901', issue_date: '2026-04-08', status: 'paid',
        total_with_vat: 1210, covered: 0, remaining: 1210, fits: true, suggested: true, key: 'vendor_amount_payment_date' },
      { id: 902, varsymbol: 'ZAL-902', vendor_invoice_number: 'Z-902', issue_date: '2026-03-08', status: 'paid',
        total_with_vat: 1210, covered: 1210, remaining: 0, fits: false, suggested: false, key: null },
    ])
    m.linkTaxDocumentAdvance.mockResolvedValue(makeInvoice({
      document_kind: 'tax_document', status: 'paid', parent_purchase_invoice_id: 901, linked_parent: advance,
    }))
    m.unlinkTaxDocumentAdvance.mockResolvedValue(makeInvoice({ document_kind: 'tax_document', status: 'paid' }))
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    await wrapper.get('[data-test="tax-document-link"]').trigger('click')
    await flushPromises()
    const options = wrapper.findAll('[data-test="tax-document-advance-candidate"]')
    expect(options).toHaveLength(2)
    expect(options[0].text()).toContain('purchase_invoice.tax_document_link.suggested')
    expect(options[1].attributes('disabled')).toBeDefined()

    await options[0].trigger('click')
    await flushPromises()
    expect(m.linkTaxDocumentAdvance).toHaveBeenCalledWith(258, 901)
    expect(wrapper.find('[data-test="tax-document-linked"]').text()).toContain('ZAL-901')
    expect(wrapper.find('[data-test="tax-document-missing"]').exists()).toBe(false)

    await wrapper.get('[data-test="tax-document-unlink"]').trigger('click')
    await flushPromises()
    expect(m.unlinkTaxDocumentAdvance).toHaveBeenCalledWith(258)
    expect(wrapper.find('[data-test="tax-document-missing"]').exists()).toBe(true)
    confirmSpy.mockRestore()
  })

  it('koncept DDKP vazbu z detailu nenabízí (vybírá se v úpravě)', async () => {
    m.get.mockResolvedValue(makeInvoice({ document_kind: 'tax_document', status: 'draft' }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.find('[data-test="tax-document-missing"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="tax-document-link"]').exists()).toBe(false)
  })
})

describe('InvoiceDetail.vue — víc navázaných záloh', () => {
  const advance = (id: number, total: number) => ({
    id,
    varsymbol: `ZAL-${id}`,
    vendor_invoice_number: `Z-${id}`,
    document_kind: 'advance' as const,
    issue_date: '2026-01-15',
    total_with_vat: total,
    currency: 'CZK',
    status: 'paid' as const,
  })

  beforeEach(() => {
    m.get.mockReset()
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.receiptPropose.mockReset()
    m.receiptPropose.mockResolvedValue({ lines: [], cost_candidates: [], purchase_invoice_id: 258, not_receivable_kind: 'advance' })
    m.receiptList.mockReset()
    m.receiptList.mockResolvedValue([])
    m.unlinkAdvance.mockReset()
    m.stockEnabled = false
    if (m.route) m.route.params.id = '258'
  })

  it('zobrazí všechny navázané zálohy a odpojí jen vybranou', async () => {
    const advances = [advance(901, 1500), advance(902, 1600), advance(903, 1700)]
    m.get.mockResolvedValue(makeInvoice({ linked_advance: advances[0], linked_advances: advances }))
    m.unlinkAdvance.mockResolvedValue(makeInvoice({ linked_advance: advances[0], linked_advances: [advances[0], advances[2]] }))
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    const rows = wrapper.findAll('[data-test="linked-advance-row"]')
    expect(rows).toHaveLength(3)
    expect(rows.map(r => r.text())).toEqual([
      expect.stringContaining('ZAL-901'),
      expect.stringContaining('ZAL-902'),
      expect.stringContaining('ZAL-903'),
    ])
    expect(wrapper.text()).toContain('purchase_invoice.advance_link.linked_to_many')
    expect(wrapper.find('[data-test="linked-advance-add"]').exists()).toBe(true)

    await rows[1].find('[data-test="linked-advance-unlink"]').trigger('click')
    await flushPromises()

    expect(m.unlinkAdvance).toHaveBeenCalledWith(258, 902)
    expect(wrapper.findAll('[data-test="linked-advance-row"]')).toHaveLength(2)
    confirmSpy.mockRestore()
  })
})

describe('InvoiceDetail.vue — záloha čerpaná víc fakturami', () => {
  const final = (id: number) => ({
    id,
    varsymbol: `FA-${id}`,
    vendor_invoice_number: null,
    document_kind: 'invoice' as const,
    issue_date: '2026-02-15',
    total_with_vat: 100,
    currency: 'EUR',
    status: 'booked' as const,
  })

  beforeEach(() => {
    m.get.mockReset()
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.receiptPropose.mockReset()
    m.receiptPropose.mockResolvedValue({ lines: [], cost_candidates: [], purchase_invoice_id: 258, not_receivable_kind: 'advance' })
    m.receiptList.mockReset()
    m.receiptList.mockResolvedValue([])
    m.settlementCandidates.mockReset()
    m.settlementCandidates.mockResolvedValue([final(803)])
    m.stockEnabled = false
    if (m.route) m.route.params.id = '258'
  })

  it('ukáže všechny čerpající faktury, zbytek zálohy a nabídne čerpat další fakturou', async () => {
    m.get.mockResolvedValue(makeInvoice({
      document_kind: 'advance',
      currency: 'EUR',
      settled_by: final(801),
      settled_by_all: [final(801), final(802)],
      advance_balance: { paid: 300, drawn: 200, remaining: 100, shareable: true },
      has_settlement_candidates: true,
    }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.findAll('[data-test="advance-settled-by-row"]').map(r => r.text())).toEqual([
      expect.stringContaining('FA-801'),
      expect.stringContaining('FA-802'),
    ])
    expect(wrapper.find('[data-test="advance-balance"]').text()).toContain('purchase_invoice.advance_link.balance')

    await wrapper.find('[data-test="advance-draw-more"]').trigger('click')
    await flushPromises()

    expect(m.settlementCandidates).toHaveBeenCalledWith(258)
    expect(wrapper.text()).toContain('FA-803')
  })

  it('upozorní na odpočet ze zdroje převodu, jehož výši zápis nedokládá', async () => {
    for (const unverified of [true, false]) {
      m.get.mockResolvedValue(makeInvoice({
        document_kind: 'advance',
        settled_by: final(801),
        settled_by_all: [final(801)],
        advance_balance: { paid: 1210, drawn: 0, remaining: 1210, shareable: true, source_draw_unverified: unverified },
      }))
      const wrapper = mount(InvoiceDetail, { global: { stubs } })
      await flushPromises()
      expect(wrapper.find('[data-test="advance-draw-unverified"]').exists()).toBe(unverified)
    }
  })

  it('stejné upozornění ukáže i na faktuře, které se týká', async () => {
    for (const unverified of [true, false]) {
      m.get.mockResolvedValue(makeInvoice({ linked_advances: [final(258)], source_deduction_unverified: unverified }))
      const wrapper = mount(InvoiceDetail, { global: { stubs } })
      await flushPromises()
      expect(wrapper.find('[data-test="source-deduction-unverified"]').exists()).toBe(unverified)
    }
  })

  it('vyčerpaná záloha další čerpání nenabízí', async () => {
    m.get.mockResolvedValue(makeInvoice({
      document_kind: 'advance',
      currency: 'EUR',
      settled_by: final(801),
      settled_by_all: [final(801)],
      advance_balance: { paid: 100, drawn: 100, remaining: 0, shareable: true },
      has_settlement_candidates: true,
    }))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.find('[data-test="advance-draw-more"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="advance-settled-by-row"]')).toHaveLength(1)
  })
})

describe('InvoiceDetail.vue — převzato z počátečních stavů', () => {
  const opening = (inOpening: boolean) => inOpening
    ? { in_opening: true, entry_id: 50, entry_date: '2026-01-01' }
    : { in_opening: false, entry_id: null, entry_date: null }
  const confirmStubs = {
    ...stubs,
    ConfirmDialog: { name: 'ConfirmDialog', props: ['title', 'message', 'confirmLabel', 'variant', 'busy'], emits: ['confirm', 'cancel'],
      template: '<button data-test="confirm-ok" @click="$emit(\'confirm\')">{{ message }}</button>' },
  }
  const actionsOf = (wrapper: ReturnType<typeof mount>) =>
    wrapper.getComponent({ name: 'ActionBar' }).props('actions') as { key: string; show?: boolean; tier?: string; variant?: string; run?: () => void }[]

  beforeEach(() => {
    m.get.mockReset()
    m.get.mockResolvedValue(makeInvoice({ status: 'received', issue_date: '2025-12-01', tax_date: '2025-12-01' }))
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.stockEnabled = false
    m.journalPost = true
    m.accountingMode = 'double_entry'
    m.accountingRead = true
    m.commercial = true
    m.isClientRole = false
    m.openingBalance.mockReset().mockResolvedValue(opening(false))
    m.markOpeningBalance.mockReset().mockResolvedValue(opening(true))
    m.unmarkOpeningBalance.mockReset().mockResolvedValue(opening(false))
    if (m.route) m.route.params.id = '258'
  })

  it('účetní doklad (PDF) v „…“ jen v podvojném účetnictví a s právem číst účetnictví', async () => {
    const itemOf = async () => {
      const wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
      await flushPromises()
      const item = (actionsOf(wrapper) as Array<{ key: string; show?: boolean; tier?: string; href?: string }>)
        .find(a => a.key === 'accounting-document')!
      wrapper.unmount()
      return item
    }
    const shown = await itemOf()
    expect(shown.show).toBe(true)
    expect(shown.tier).toBe('overflow')
    expect(shown.href).toBe('/pdf/purchase-invoices/258')
    m.accountingRead = false
    expect((await itemOf()).show).toBe(false)
    m.accountingRead = true
    m.accountingMode = 'tax_evidence'
    expect((await itemOf()).show).toBe(false)
    m.accountingMode = 'double_entry'
    m.commercial = false
    expect((await itemOf()).show).toBe(false)
    m.commercial = true
    // Koncept zápis nemá; stejně jako u pokladny, interního dokladu a ostatní položky se akce nenabízí.
    m.get.mockResolvedValue(makeInvoice({ status: 'draft', issue_date: '2025-12-01', tax_date: '2025-12-01' }))
    expect((await itemOf()).show).toBe(false)
  })

  it('označí doklad po potvrzení v dialogu (PUT) a ukáže štítek', async () => {
    const wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
    await flushPromises()
    const mark = actionsOf(wrapper).find(a => a.key === 'opening-balance-mark')
    expect(mark?.show).toBe(true)
    expect(mark?.tier).toBe('advanced')
    expect(actionsOf(wrapper).find(a => a.key === 'opening-balance-unmark')?.show).toBe(false)
    expect(wrapper.find('[data-test="opening-balance-badge"]').exists()).toBe(false)

    mark?.run?.()
    await flushPromises()
    expect(m.markOpeningBalance).not.toHaveBeenCalled()
    expect(wrapper.getComponent({ name: 'ConfirmDialog' }).props('message')).toBe('accounting.opening_balance_document.mark_confirm')
    m.openingBalance.mockResolvedValue(opening(true))
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()

    expect(m.markOpeningBalance).toHaveBeenCalledWith(258)
    expect(wrapper.find('[data-test="opening-balance-badge"]').exists()).toBe(true)
    expect(actionsOf(wrapper).find(a => a.key === 'opening-balance-unmark')?.show).toBe(true)
    expect(actionsOf(wrapper).find(a => a.key === 'post')?.show).toBe(false)
    wrapper.unmount()
  })

  it('zruší označení po potvrzení (DELETE)', async () => {
    m.openingBalance.mockResolvedValue(opening(true))
    const wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
    await flushPromises()
    expect(wrapper.find('[data-test="opening-balance-badge"]').exists()).toBe(true)
    actionsOf(wrapper).find(a => a.key === 'opening-balance-unmark')?.run?.()
    await flushPromises()
    m.openingBalance.mockResolvedValue(opening(false))
    wrapper.getComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
    await flushPromises()
    expect(m.unmarkOpeningBalance).toHaveBeenCalledWith(258)
    expect(wrapper.find('[data-test="opening-balance-badge"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez práva zaúčtovat, klientovi ani v daňové evidenci akci nenabídne', async () => {
    m.journalPost = false
    let wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
    await flushPromises()
    expect(actionsOf(wrapper).find(a => a.key === 'opening-balance-mark')?.show).toBe(false)
    wrapper.unmount()

    m.journalPost = true
    m.isClientRole = true
    wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
    await flushPromises()
    expect(actionsOf(wrapper).find(a => a.key === 'opening-balance-mark')?.show).toBe(false)
    wrapper.unmount()

    m.isClientRole = false
    m.accountingMode = 'tax_records'
    m.openingBalance.mockClear()
    wrapper = mount(InvoiceDetail, { global: { stubs: confirmStubs } })
    await flushPromises()
    expect(m.openingBalance).not.toHaveBeenCalled()
    expect(actionsOf(wrapper).find(a => a.key === 'opening-balance-mark')?.show).toBe(false)
    wrapper.unmount()
  })
})

describe('InvoiceDetail.vue — skladové příjemky', () => {
  beforeEach(() => {
    m.get.mockReset()
    m.get.mockResolvedValue(makeInvoice({ status: 'received' }))
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.receiptPropose.mockReset()
    m.receiptPropose.mockResolvedValue({
      purchase_invoice: { id: 258, varsymbol: '2026258', vendor_invoice_number: 'FP-258', vendor_name: 'Dodavatel s.r.o.', currency_code: 'CZK', exchange_rate: null },
      lines: [{ purchase_invoice_item_id: 1, purchase_order_line_id: null, stock_item_id: 10, description: 'Zboží', quantity: '2', already_received: '0', remaining_qty: '2', unit_cost: '100' }],
      has_lines_to_receive: true,
      cost_candidates: [],
      pf_changed_after_receipt: false,
    })
    m.receiptList.mockReset()
    m.receiptList.mockResolvedValue([])
    m.push.mockReset()
    m.stockEnabled = true
    m.stockRead = true
    m.stockWrite = true
    m.offsetsWrite = true
    if (m.route) m.route.params.id = '258'
  })

  it('řídí vytvoření příjemky oprávněním ke skladu a otevře vytvořený draft', async () => {
    m.stockWrite = false
    const withoutPermission = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const deniedAction = (withoutPermission.findComponent({ name: 'ActionBar' }).props('actions') as Array<{ key: string; show?: boolean }>).find(a => a.key === 'stock-receipt')
    expect(deniedAction?.show).toBe(false)
    withoutPermission.unmount()

    m.stockWrite = true
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const action = (wrapper.findComponent({ name: 'ActionBar' }).props('actions') as Array<{ key: string; show?: boolean; run?: () => void }>).find(a => a.key === 'stock-receipt')
    expect(action?.show).toBe(true)
    action?.run?.()
    await flushPromises()
    await wrapper.find('[data-test="create-receipt"]').trigger('click')
    expect(m.push).toHaveBeenCalledWith('/stock/documents/777')
  })

  it('nabídne příjemku i faktuře, která má jen řádky bez kódu a bez karty', async () => {
    const line = { purchase_invoice_item_id: 2, purchase_order_line_id: null, stock_item_id: null, description: 'Zboží bez kódu', quantity: '1', already_received: '0', remaining_qty: '1', unit_cost: '100' }
    m.receiptPropose.mockResolvedValue({ lines: [], unmatched_lines: [], uncoded_lines: [line], has_lines_to_receive: true, cost_candidates: [], pf_changed_after_receipt: false })
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const action = (wrapper.findComponent({ name: 'ActionBar' }).props('actions') as Array<{ key: string; show?: boolean }>).find(a => a.key === 'stock-receipt')
    expect(action?.show).toBe(true)
  })

  it('nenabídne příjemku, když server hlásí, že není co přijmout (zboží přijaté, zbývá jen doprava)', async () => {
    const received = { purchase_invoice_item_id: 1, purchase_order_line_id: null, stock_item_id: 10, description: 'Zboží', quantity: '2', already_received: '2', remaining_qty: '0', unit_cost: '100' }
    m.receiptPropose.mockResolvedValue({ lines: [received], unmatched_lines: [], uncoded_lines: [], has_lines_to_receive: false, cost_candidates: [{ purchase_invoice_item_id: 2, description: 'Doprava', amount: '150.00' }], pf_changed_after_receipt: false })
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const action = (wrapper.findComponent({ name: 'ActionBar' }).props('actions') as Array<{ key: string; show?: boolean }>).find(a => a.key === 'stock-receipt')
    expect(action?.show).toBe(false)
  })

  it('zobrazí historii draft, posted i reversed příjemek a rozliší prázdný stav', async () => {
    m.receiptList.mockResolvedValue([
      makeStockDocument(41, 'draft', null),
      makeStockDocument(42, 'posted', 'PRI-2026-0042'),
      makeStockDocument(43, 'reversed', 'PRI-2026-0043'),
    ])
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    const targets = wrapper.findAllComponents({ name: 'RouterLink' }).map(link => link.props('to'))
    expect(targets).toEqual(expect.arrayContaining(['/stock/documents/41', '/stock/documents/42', '/stock/documents/43']))
    expect(wrapper.text()).toContain('stock.receipt.draft_number')
    expect(wrapper.text()).toContain('stock.doc_status.posted')
    expect(wrapper.text()).toContain('stock.doc_status.reversed')

    wrapper.unmount()
    m.receiptList.mockResolvedValue([])
    const emptyWrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    expect(emptyWrapper.text()).toContain('stock.receipt.history_empty')
  })

  it('zobrazí chybu načtení skladu místo prázdné historie', async () => {
    m.receiptList.mockRejectedValue(new Error('Sklad není dostupný'))
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()

    expect(wrapper.text()).toContain('Sklad není dostupný')
    expect(wrapper.text()).not.toContain('stock.receipt.history_empty')
  })

  it('po rychlé změně faktury nepřepíše historii opožděná odpověď předchozí faktury', async () => {
    let resolveFirst: ((documents: StockDocument[]) => void) | undefined
    const first = new Promise<StockDocument[]>(resolve => { resolveFirst = resolve })
    m.get.mockImplementation((invoiceId: number) => Promise.resolve(makeInvoice({ id: invoiceId, vendor_invoice_number: `FP-${invoiceId}` })))
    m.receiptList.mockImplementation((invoiceId: number) => invoiceId === 258
      ? first
      : Promise.resolve([makeStockDocument(259, 'posted', 'PRI-NOVA')]))

    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    m.route!.params.id = '259'
    await flushPromises()
    expect(wrapper.text()).toContain('PRI-NOVA')

    resolveFirst?.([makeStockDocument(258, 'posted', 'PRI-STARA')])
    await flushPromises()
    expect(wrapper.text()).toContain('PRI-NOVA')
    expect(wrapper.text()).not.toContain('PRI-STARA')
  })
})

describe('InvoiceDetail.vue — nabídka akcí', () => {
  type Action = { key: string; show?: unknown; tier?: string; group?: string; variant?: string; label?: string; run?: () => void }
  const actionsOf = async () => {
    const wrapper = mount(InvoiceDetail, { global: { stubs } })
    await flushPromises()
    const items = wrapper.getComponent({ name: 'ActionBar' }).props('actions') as Action[]
    wrapper.unmount()
    return items.filter(a => a.show === undefined || !!a.show)
  }
  const keysOf = (items: Action[], tier: string) => items.filter(a => (a.tier ?? 'secondary') === tier).map(a => a.key)

  beforeEach(() => {
    m.get.mockReset()
    m.activity.mockReset()
    m.activity.mockResolvedValue([])
    m.stockEnabled = false
    m.accountingMode = 'double_entry'
    m.accountingRead = true
    m.commercial = true
    m.isClientRole = false
    m.companyAdmin = false
    m.openingBalance.mockReset().mockResolvedValue({ in_opening: false, entry_id: null, entry_date: null })
    if (m.route) m.route.params.id = '258'
  })

  it('u konceptu je Upravit první sekundární akcí, hned za hlavním krokem', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'draft' }))
    const items = await actionsOf()
    expect(keysOf(items, 'secondary')[0]).toBe('edit')
    expect(items.find(a => a.key === 'force-edit')).toBeUndefined()
  })

  it('správce má Upravit (force) v liště hned za párováním s bankou, stále jako varovnou akci s potvrzením', async () => {
    m.companyAdmin = true
    m.get.mockResolvedValue(makeInvoice({ status: 'received' }))
    const items = await actionsOf()
    expect(keysOf(items, 'secondary').slice(0, 2)).toEqual(['bank-match', 'force-edit'])
    const forceEdit = items.find(a => a.key === 'force-edit')!
    expect(forceEdit).toMatchObject({ label: 'purchase_invoice.force_edit', variant: 'warning' })
    expect(items.find(a => a.key === 'edit')).toBeUndefined()
    // Potvrzení zůstává: bez souhlasu se editor neotevře.
    m.push.mockReset()
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    forceEdit.run!()
    expect(confirm).toHaveBeenCalledOnce()
    expect(m.push).not.toHaveBeenCalled()
    confirm.mockRestore()
  })

  it('bez práva správce se Upravit (force) nenabízí', async () => {
    m.get.mockResolvedValue(makeInvoice({ status: 'received' }))
    expect((await actionsOf()).find(a => a.key === 'force-edit')).toBeUndefined()
  })

  it('akce v „…“ jsou ve skupinách a storno se smazáním stojí úplně dole', async () => {
    m.companyAdmin = true
    m.get.mockResolvedValue(makeInvoice({ status: 'received' }))
    const items = await actionsOf()
    for (const a of items.filter(i => i.tier === 'overflow')) expect(a.group, a.key).toBeTruthy()
    const group = (key: string) => items.find(a => a.key === key)?.group
    expect(group('payment-calendar')).toBe('common.action_groups.payments')
    expect(group('vendor')).toBe('common.action_groups.communication')
    expect(group('expense-template')).toBe('common.action_groups.accounting')
    expect(group('posting-rule')).toBe('common.action_groups.accounting')
    for (const key of ['clone', 'exp-pdf', 'exp-isdoc', 'exp-pohoda']) expect(group(key), key).toBe('common.action_groups.documents')
    const destructive = keysOf(items, 'destructive')
    expect(destructive).toContain('t-cancelled')
    for (const key of destructive) expect(items.find(a => a.key === key)?.variant, key).toBe('danger')
  })
})
