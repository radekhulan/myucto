import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { nextTick, reactive, type Ref } from 'vue'
import InvoiceBankMatchModal from '../InvoiceBankMatchModal.vue'

const m = vi.hoisted(() => ({
  paymentCandidates: vi.fn(), matchDocument: vi.fn(),
  supplier: null as null | { currentSupplierId: number },
  permissions: null as null | { read: boolean; write: boolean },
  actions: null as null | { purchaseShortfall: Ref<unknown>; matchError: Ref<string> },
  reload: null as null | (() => void),
}))
vi.mock('@/api/bank', () => ({ BANK_BATCH_MATCH_LIMIT: 100, bankApi: { paymentCandidates: m.paymentCandidates } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => m.permissions!.read, canWrite: () => m.permissions!.write }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => m.supplier }))
vi.mock('@/composables/useHotkey', () => ({ useHotkey: () => undefined }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number, currency: string) => `${v} ${currency}` }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (e: { message?: string }, fallback: string) => e.message || fallback, apiErrorCode: () => undefined }))
vi.mock('@/composables/useBankTransactionActions', async () => {
  const { ref } = await import('vue')
  return {
    useBankTransactionActions: (opts: { reload: () => void }) => {
      m.reload = opts.reload
      m.actions = { purchaseShortfall: ref(null), matchError: ref('') }
      return { ...m.actions, matchDocument: m.matchDocument }
    },
  }
})
vi.mock('../BankMatchModal.vue', () => ({
  default: { props: ['actions'], template: '<div v-if="actions.purchaseShortfall.value" data-testid="shortfall">shortfall</div>' },
}))
vi.mock('../BankBatchMatchModal.vue', () => ({
  default: { props: ['ids', 'document'], emits: ['close'], template: '<button data-test="batch-review" @click="$emit(\'close\', false)">{{ ids.join(",") }} {{ document.type }}</button>' },
}))

const candidate = {
  id: 31, statement_id: 8, posted_at: '2097-06-01', amount: -121, currency: 'CZK',
  counterparty_name: 'Synthetic supplier', variable_symbol: '100', description: 'Synthetic payment',
  bank_ref: 'TEST-31', account_number: '1000000005', bank_code: '0100',
}
const result = (items = [candidate], page = 1, pages = 1) => ({ items, total: items.length, page, pages, limit: 50 })
let wrapper: ReturnType<typeof mount> | undefined

beforeEach(() => {
  vi.clearAllMocks()
  m.supplier = reactive({ currentSupplierId: 1 })
  m.permissions = reactive({ read: true, write: true })
  m.paymentCandidates.mockResolvedValue(result())
  m.matchDocument.mockResolvedValue(false)
})
afterEach(() => {
  wrapper?.unmount()
  wrapper = undefined
  vi.useRealTimers()
})

async function open(docType: 'invoice' | 'purchase_invoice' = 'invoice', batchAvailable = false) {
  wrapper = mount(InvoiceBankMatchModal, { props: { docType, docId: 19, docRef: 'TEST-DOC-19', batchAvailable } })
  await flushPromises()
  return wrapper
}

describe('InvoiceBankMatchModal', () => {
  it('loads candidates for the document and requires explicit selection and confirmation', async () => {
    const w = await open('purchase_invoice')
    expect(m.paymentCandidates).toHaveBeenCalledWith({ invoiceId: undefined, purchaseInvoiceId: 19, search: undefined, page: 1 })
    expect(w.get('[data-testid="confirm-match"]').attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('TEST-DOC-19')
    expect(w.text()).toContain('-121 CZK')
    expect(w.text()).toContain('1000000005/0100')
    await w.get('input[type="radio"]').setValue()
    expect(m.matchDocument).not.toHaveBeenCalled()
    await w.get('[data-testid="confirm-match"]').trigger('click')
    await flushPromises()
    expect(m.matchDocument).toHaveBeenCalledWith(31, { id: 19, type: 'purchase_invoice', ref: 'TEST-DOC-19' })
    expect(w.find('[role="dialog"]').exists()).toBe(true)
  })

  it('shows the document summary in the header and keeps the confirm bar outside the scrolling list', async () => {
    m.paymentCandidates.mockResolvedValue({ ...result(), document: {
      id: 19, type: 'invoice', number: 'TEST-DOC-19', variable_symbol: '2097019', currency: 'EUR',
      issue_date: '2097-05-01', due_date: '2097-05-15', amount_to_pay: 1210, remaining: 1000, status: 'sent',
    } })
    const w = await open()
    const summary = w.get('[data-test="invoice-bank-match-summary"]').text()
    for (const text of ['1210 EUR', '1000 EUR', '2097019', 'EUR', '2097-05-01', 'bank.invoice_match.summary.remaining']) expect(summary).toContain(text)
    const body = w.get('[data-test="invoice-bank-match-body"]')
    const footer = w.get('[data-test="invoice-bank-match-footer"]')
    expect(body.classes()).toContain('overflow-y-auto')
    expect(body.find('[data-testid="confirm-match"]').exists()).toBe(false)
    expect(footer.find('[data-testid="confirm-match"]').exists()).toBe(true)
    expect(footer.classes()).toContain('shrink-0')
    // Hledání summary nezahodí, i když nová stránka pohybů doklad nevrátí.
    m.paymentCandidates.mockResolvedValueOnce(result([]))
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(w.find('[data-test="invoice-bank-match-summary"]').exists()).toBe(true)
  })

  it('confirms the selected payment with Enter outside the search field', async () => {
    const w = await open()
    await w.get('[role="dialog"]').trigger('keydown', { key: 'Enter' })
    expect(m.matchDocument).not.toHaveBeenCalled()
    await w.get('input[type="radio"]').setValue()
    await w.get('input[type="search"]').trigger('keydown', { key: 'Enter' })
    expect(m.matchDocument).not.toHaveBeenCalled()
    await w.get('input[type="radio"]').trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(m.matchDocument).toHaveBeenCalledWith(31, { id: 19, type: 'invoice', ref: 'TEST-DOC-19' })
  })

  it('confirms a candidate on double click, but not in batch mode', async () => {
    const w = await open('purchase_invoice', true)
    await w.get('[data-test="invoice-bank-match-candidate"]').trigger('dblclick')
    await flushPromises()
    expect(m.matchDocument).toHaveBeenCalledTimes(1)
    expect(m.matchDocument).toHaveBeenCalledWith(31, { id: 19, type: 'purchase_invoice', ref: 'TEST-DOC-19' })
    m.matchDocument.mockClear()
    await w.get('[data-test="invoice-bank-batch-mode"]').trigger('click')
    await flushPromises()
    await w.get('[data-test="invoice-bank-match-candidate"]').trigger('dblclick')
    await w.get('[role="dialog"]').trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(m.matchDocument).not.toHaveBeenCalled()
  })

  it('ignores obsolete search responses and debounces a new search', async () => {
    vi.useFakeTimers()
    let initialResolve!: (value: ReturnType<typeof result>) => void
    m.paymentCandidates.mockImplementationOnce(() => new Promise(resolve => { initialResolve = resolve }))
    const w = await open()
    await w.get('input[type="search"]').setValue('new payment')
    m.paymentCandidates.mockResolvedValueOnce(result([{ ...candidate, id: 42, counterparty_name: 'New result' }]))
    await vi.advanceTimersByTimeAsync(300)
    await flushPromises()
    initialResolve(result())
    await flushPromises()
    expect(w.text()).toContain('New result')
    expect(w.text()).not.toContain('Synthetic supplier')
    expect(m.paymentCandidates).toHaveBeenLastCalledWith({ invoiceId: 19, purchaseInvoiceId: undefined, search: 'new payment', page: 1 })
  })

  it('resets selection when changing server pages', async () => {
    m.paymentCandidates.mockResolvedValueOnce(result([candidate], 1, 2))
    const w = await open()
    await w.get('input[type="radio"]').setValue()
    m.paymentCandidates.mockResolvedValueOnce(result([{ ...candidate, id: 32 }], 2, 2))
    await w.findAll('button').find(button => button.text() === 'bank.invoice_match.next')!.trigger('click')
    await flushPromises()
    expect(m.paymentCandidates).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }))
    expect(w.get('[data-testid="confirm-match"]').attributes('disabled')).toBeDefined()
  })

  it('keeps the explicit batch selection across pages and restores it from preview', async () => {
    const w = await open('purchase_invoice', true)
    expect(w.find('input[type="radio"]').exists()).toBe(true)
    m.paymentCandidates.mockResolvedValueOnce(result([candidate], 1, 2))
    await w.get('[data-test="invoice-bank-batch-mode"]').trigger('click')
    await flushPromises()
    expect(m.paymentCandidates).toHaveBeenLastCalledWith({ purchaseInvoiceId: 19, invoiceId: undefined, batch: true, search: undefined, page: 1 })
    await w.get('input[type="checkbox"]').setValue(true)
    expect(w.get('[data-test="review-invoice-bank-batch"]').attributes('disabled')).toBeDefined()
    m.paymentCandidates.mockResolvedValueOnce(result([{ ...candidate, id: 32 }], 2, 2))
    await w.findAll('button').find(button => button.text() === 'bank.invoice_match.next')!.trigger('click')
    await flushPromises()
    await w.get('input[type="checkbox"]').setValue(true)
    await w.get('[data-test="review-invoice-bank-batch"]').trigger('click')
    expect(w.get('[data-test="batch-review"]').text()).toBe('31,32 purchase_invoice')
    expect(m.matchDocument).not.toHaveBeenCalled()
    await w.get('[data-test="batch-review"]').trigger('click')
    expect((w.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)
    expect(w.get('[data-test="review-invoice-bank-batch"]').attributes('disabled')).toBeUndefined()
  })

  it('shows candidate loading errors and offers retry', async () => {
    m.paymentCandidates.mockRejectedValueOnce(new Error('Synthetic candidate failure'))
    const w = await open()
    expect(w.get('[role="alert"]').text()).toContain('Synthetic candidate failure')
    await w.findAll('button').find(button => button.text() === 'bank.invoice_match.retry')!.trigger('click')
    await flushPromises()
    expect(w.find('[role="alert"]').exists()).toBe(false)
    expect(w.find('input[type="radio"]').exists()).toBe(true)
  })

  it('prevents duplicate confirms and closes after a successful match', async () => {
    let resolveMatch!: (value: boolean) => void
    m.matchDocument.mockImplementationOnce(() => new Promise(resolve => { resolveMatch = resolve }))
    const w = await open()
    await w.get('input[type="radio"]').setValue()
    await w.get('[data-testid="confirm-match"]').trigger('click')
    await w.get('[data-testid="confirm-match"]').trigger('click')
    expect(m.matchDocument).toHaveBeenCalledTimes(1)
    m.reload!()
    expect(w.emitted('done')).toHaveLength(1)
    resolveMatch(true)
    await flushPromises()
    expect(w.find('[role="dialog"]').exists()).toBe(false)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('keeps the shortfall modal alive after matching until it is dismissed', async () => {
    m.matchDocument.mockImplementationOnce(async () => {
      m.actions!.purchaseShortfall.value = { purchaseInvoiceId: 19, remaining: 21, currency: 'CZK', docNumber: 'TEST-DOC-19' }
      m.reload!()
      return true
    })
    const w = await open('purchase_invoice')
    await w.get('input[type="radio"]').setValue()
    await w.get('[data-testid="confirm-match"]').trigger('click')
    await flushPromises()
    expect(w.find('[role="dialog"]').exists()).toBe(false)
    expect(w.find('[data-testid="shortfall"]').exists()).toBe(true)
    expect(w.emitted('close')).toBeUndefined()
    m.actions!.purchaseShortfall.value = null
    await nextTick()
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('rejects missing permissions and closes when permissions are revoked', async () => {
    m.permissions!.write = false
    const denied = await open()
    expect(m.paymentCandidates).not.toHaveBeenCalled()
    expect(denied.emitted('close')).toHaveLength(1)
    denied.unmount()
    m.permissions!.write = true
    const allowed = await open()
    m.permissions!.read = false
    await nextTick()
    expect(allowed.emitted('close')).toHaveLength(1)
  })

  it('closes on supplier changes and ignores pending candidate responses', async () => {
    let resolveCandidates!: (value: ReturnType<typeof result>) => void
    m.paymentCandidates.mockImplementationOnce(() => new Promise(resolve => { resolveCandidates = resolve }))
    const w = await open()
    m.supplier!.currentSupplierId = 2
    await nextTick()
    expect(w.emitted('close')).toHaveLength(1)
    resolveCandidates(result())
    await flushPromises()
    expect(w.find('input[type="radio"]').exists()).toBe(false)
    expect(m.matchDocument).not.toHaveBeenCalled()
  })
})
