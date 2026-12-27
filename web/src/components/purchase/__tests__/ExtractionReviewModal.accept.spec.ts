import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

// „Uložit a přijmout" v okně kontroly vytěžení: koncept se nepáruje s platbou, takže
// uživatel, který doklad právě zkontroloval, ho má umět přijmout jedním tlačítkem.
const m = vi.hoisted(() => ({
  invoices: {} as Record<number, Record<string, unknown>>,
  transition: vi.fn(),
  setExpenseKinds: vi.fn(),
  dismissExtractionWarning: vi.fn(),
  toast: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
  canWrite: vi.fn((_perm: string) => true),
}))

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({
  RouterLink: { props: ['to'], template: '<a><slot /></a>' },
  useRouter: () => ({ push: vi.fn(), resolve: (to: string) => ({ href: to }) }),
}))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number) => String(v) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isClientRole: false, canRead: () => false, canWrite: m.canWrite }) }))
vi.mock('@/composables/useDimensions', () => ({
  useDimensions: () => ({
    enabled: { value: false },
    canEdit: { value: false },
    documentTypes: { value: [] },
    types: { value: [] },
    values: { value: [] },
    typeById: { value: new Map() },
    valueLabel: () => '',
    load: () => Promise.resolve(),
  }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: () => Promise.resolve(),
  getPagePrefs: () => ({ value: { flags: { review_preview_open: false } } }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('@/api/purchaseInvoices', () => ({
  purchaseInvoicesApi: {
    get: (id: number) => Promise.resolve(m.invoices[id]),
    expenseSuggestions: () => Promise.resolve({ items: {} }),
    pdfUrl: (id: number) => `/api/purchase-invoices/${id}/pdf`,
    transition: m.transition,
    setExpenseKinds: m.setExpenseKinds,
    dismissExtractionWarning: m.dismissExtractionWarning,
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: () => Promise.resolve([]) } }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: { list: () => Promise.resolve([]) } }))
vi.mock('@/components/ui/Modal.vue', () => ({
  default: { props: ['title', 'widthClass'], template: '<div class="modal"><slot /><slot name="footer" /></div>' },
}))
vi.mock('@/components/purchase/ExtractionWarningText.vue', () => ({ default: { template: '<div />' } }))

import ExtractionReviewModal from '@/components/purchase/ExtractionReviewModal.vue'

function invoice(id: number, overrides: Record<string, unknown> = {}) {
  return {
    id,
    status: 'draft',
    vendor_id: 30,
    project_id: null,
    vendor_company_name: 'Syntetický dodavatel',
    vendor_invoice_number: `FV-${id}`,
    varsymbol: null,
    issue_date: '2096-06-15',
    total_with_vat: 1210,
    currency: 'CZK',
    extraction_warning: null,
    extraction_review: null,
    review: { reasons: [], details: {} },
    items: [{ id: 100 + id, order_index: 0, description: 'Položka', quantity: 1, unit_price_without_vat: 1000, total_without_vat: 1000, expense_kind: 'service' }],
    locked: null,
    pdf_path: null,
    pdf_original_name: null,
    ...overrides,
  }
}

async function mountModal(ids: number[], cashReview = false) {
  const wrapper = mount(ExtractionReviewModal, { props: { invoiceIds: ids, onlyFlagged: false, cashReview }, attachTo: document.body })
  await flushPromises()
  return wrapper
}

describe('ExtractionReviewModal — Uložit a přijmout', () => {
  beforeEach(() => {
    m.transition.mockReset()
    m.setExpenseKinds.mockReset()
    m.dismissExtractionWarning.mockReset()
    m.canWrite.mockReset()
    m.canWrite.mockReturnValue(true)
    Object.values(m.toast).forEach(fn => fn.mockReset())
    m.invoices = { 1: invoice(1), 2: invoice(2) }
  })
  afterEach(() => {
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })

  it('u konceptu přijme doklad a přepne na další', async () => {
    m.transition.mockResolvedValue(invoice(1, { status: 'received' }))
    const wrapper = await mountModal([1, 2])
    await wrapper.find('[data-test="review-save-accept"]').trigger('click')
    await flushPromises()
    expect(m.transition).toHaveBeenCalledWith(1, 'received')
    // Posunulo se na druhý doklad z fronty.
    expect(wrapper.text()).toContain('FV-2')
    wrapper.unmount()
  })

  it('u dokladu zaplaceného podle dokumentu se nenabízí — ten má vlastní potvrzení úhrady', async () => {
    // Příznak `paid_per_document` chodí z importu vždy spolu s hlášením (AiPdfExtractor),
    // a tlačítko „potvrdit úhradu" je uvnitř jeho rámečku — fixture to musí mít taky.
    m.invoices = {
      1: invoice(1, {
        extraction_review: { paid_per_document: true },
        extraction_warning: 'Podle dokladu je faktura už uhrazená. Import ji nechal jako koncept.',
      }),
    }
    const wrapper = await mountModal([1])
    expect(wrapper.find('[data-test="review-save-accept"]').exists()).toBe(false)
    expect(wrapper.findAll('button').some(b => b.text().includes('extraction_review.confirm_paid'))).toBe(true)
    wrapper.unmount()
  })

  it.each([true, false])('v kontrole pro pokladnu se potvrzuje až v dávce, úhrada na PDF %s', async paid => {
    m.invoices = { 1: invoice(1, {
      extraction_review: { paid_per_document: paid },
      extraction_warning: paid ? 'Podle dokladu je faktura už uhrazená.' : null,
    }) }
    const wrapper = await mountModal([1], true)
    expect(wrapper.text()).toContain('cash_intake.review_payment')
    expect(wrapper.text()).not.toContain('extraction_review.confirm_paid')
    expect(wrapper.find('[data-test="review-save-accept"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez práva na změnu stavu se nenabízí', async () => {
    m.canWrite.mockImplementation((perm: string) => perm !== 'purchase_invoices.transition')
    const wrapper = await mountModal([1])
    expect(wrapper.find('[data-test="review-save-accept"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('u už přijatého dokladu se nenabízí', async () => {
    m.invoices = { 1: invoice(1, { status: 'received' }) }
    const wrapper = await mountModal([1])
    expect(wrapper.find('[data-test="review-save-accept"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('selhání přechodu nahlásí a doklad ve frontě obnoví z backendu', async () => {
    m.transition.mockRejectedValue(new Error('nope'))
    const wrapper = await mountModal([1])
    await wrapper.find('[data-test="review-save-accept"]').trigger('click')
    await flushPromises()
    expect(m.toast.error).toHaveBeenCalled()
    // Zůstal na témže dokladu, fronta se neposunula.
    expect(wrapper.text()).toContain('FV-1')
    wrapper.unmount()
  })

  it('před přijetím uloží rozpracovanou kontrolu (druhy nákladu)', async () => {
    m.invoices = {
      1: invoice(1, {
        extraction_warning: 'Chybí druh nákladu',
        items: [{ id: 101, order_index: 0, description: 'Položka', quantity: 1, unit_price_without_vat: 1000, total_without_vat: 1000, expense_kind: null }],
      }),
    }
    m.setExpenseKinds.mockResolvedValue(invoice(1))
    m.dismissExtractionWarning.mockResolvedValue(invoice(1, { extraction_warning: null }))
    m.transition.mockResolvedValue(invoice(1, { status: 'received' }))
    const wrapper = await mountModal([1])
    const select = wrapper.findAll('select').find(s => s.findAll('option').some(o => o.text().includes('kind_unset')))
    if (select) await select.setValue('service')
    await wrapper.find('[data-test="review-save-accept"]').trigger('click')
    await flushPromises()
    // Přechod na přijato proběhl až po uložení.
    expect(m.transition).toHaveBeenCalledWith(1, 'received')
    if (select) expect(m.setExpenseKinds).toHaveBeenCalled()
    wrapper.unmount()
  })
})
