import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { useBankTransactionActions } from '../useBankTransactionActions'
import BankMatchModal from '@/components/bank/BankMatchModal.vue'
import type { BankTransaction, MatchCandidate, MatchSuggestion } from '@/api/bank'

// Dialog „Ručně spárovat": návrh nabízel tři faktury stejné částky, dvě už zaplacené.
// Server je při čtení vyřadí; zbylá je doporučená a potvrzení posílá její pořadí
// v uloženém návrhu. Zaplacené doklady ve spodním seznamu jsou potlačené.

const mocks = vi.hoisted(() => ({
  bank: { matchCandidates: vi.fn(), splitSuggestions: vi.fn(), acceptMatchSuggestion: vi.fn(), rejectMatchSuggestion: vi.fn() },
  reload: vi.fn(), toast: vi.fn(),
}))
vi.mock('@/api/membershipBank', () => ({ membershipBankApi: { candidates: vi.fn().mockResolvedValue({ candidates: [], next_after_id: null }) } }))
vi.mock('@/api/bank', () => ({ bankApi: mocks.bank }))
vi.mock('@/api/accounting', () => ({ accountingApi: {} }))
vi.mock('@/api/otherItems', () => ({ otherItemsApi: { bankCandidates: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: { listGrouped: vi.fn() } }))
vi.mock('@/api/invoices', () => ({ invoicesApi: { searchMatchable: vi.fn() } }))
vi.mock('@/api/gopay', () => ({ gopayApi: { payoutCandidate: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/documentRequests', () => ({ documentRequestsApi: {} }))
vi.mock('vue-router', () => ({ useRouter: () => ({}), RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, te: () => false }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true, hasCommercialFeatures: true, isClientRole: false }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'double_entry' } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.toast, error: mocks.toast, info: mocks.toast }) }))
vi.mock('@/composables/useHotkey', () => ({ useHotkey: () => {} }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number, currency = 'CZK') => `${v} ${currency}` }))

const tx = { id: 41, amount: -373, currency: 'CZK', posted_at: '2099-06-20', match_status: 'unmatched', statement_id: 3 } as BankTransaction
const suggestion: MatchSuggestion = {
  id: 501, bank_transaction_id: 41, kind: 'single', reason: 'ambiguous_amount_date_match', top_score: 0.35, margin: null,
  deterministic_core: false, status: 'pending', created_at: '2099-06-20 10:00:00',
  candidates: [{
    type: 'purchase_invoice', index: 2, recommended: true, invoice_id: null, invoice_ids: null, purchase_invoice_id: 903,
    score: 0.35, signals: { amount_remaining: 0.3, due_proximity: 0.05 }, flags: [], fee_amount: null, overpayment_amount: null,
    display: { ref: 'SYN-2099-000903', party: 'Synthetic vendor', amount: 373, currency: 'CZK', due_date: '2099-06-20', paid: false },
  }],
}
const listed = [
  { type: 'purchase_invoice', id: 903, ref: 'SYN-2099-000903', amount: 373, currency: 'CZK', paid: false },
  { type: 'purchase_invoice', id: 901, ref: 'SYN-2099-000901', amount: 373, currency: 'CZK', paid: true },
] as unknown as MatchCandidate[]

beforeEach(() => {
  vi.clearAllMocks()
  mocks.bank.matchCandidates.mockResolvedValue({ candidates: listed, fallback: false })
  mocks.bank.splitSuggestions.mockResolvedValue({ suggestions: [], window: 7, max: 5 })
  mocks.bank.acceptMatchSuggestion.mockResolvedValue({ matched: true, posting: null })
})

describe('dialog Ručně spárovat s přepočteným návrhem', () => {
  it('shows the sole unpaid candidate as recommended, suppresses paid rows and accepts the stored index', async () => {
    const actions = useBankTransactionActions({ reload: mocks.reload })
    actions.setSuggestions(new Map([[41, suggestion]]))
    actions.startMatch(tx)
    await flushPromises()
    const wrapper = mount(BankMatchModal, { props: { actions }, global: { stubs: { SearchableSelect: true, DateInput: true } } })
    await flushPromises()

    expect(wrapper.get('[data-test="bank-match-modal"]').classes()).toContain('max-w-3xl')
    const cards = wrapper.findAll('[data-test="match-candidate"]')
    expect(cards).toHaveLength(1)
    expect(cards[0]!.find('[data-test="match-candidate-recommended"]').exists()).toBe(true)
    expect(cards[0]!.find('[data-test="match-candidate-paid"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-test="match-candidate-row-paid"]')).toHaveLength(1)
    expect(wrapper.get('[data-test="match-candidate-row-paid"]').classes()).toContain('opacity-70')

    const accept = cards[0]!.findAll('button').find(button => button.text().includes('bank.match_v2.accept'))
    await accept!.trigger('click')
    await flushPromises()
    expect(mocks.bank.acceptMatchSuggestion).toHaveBeenCalledWith(501, 2)
    expect(actions.suggestionFor(41)).toBeUndefined()
    wrapper.unmount()
  })

  it('labels a paid candidate in the suggestion panel when one is still shown', async () => {
    const actions = useBankTransactionActions({ reload: mocks.reload })
    const paid = { ...suggestion.candidates[0]!, recommended: false, display: { ...suggestion.candidates[0]!.display, paid: true } }
    actions.setSuggestions(new Map([[41, { ...suggestion, candidates: [paid] }]]))
    actions.startMatch(tx)
    await flushPromises()
    const wrapper = mount(BankMatchModal, { props: { actions }, global: { stubs: { SearchableSelect: true, DateInput: true } } })
    await flushPromises()
    expect(wrapper.find('[data-test="match-candidate-paid"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('po odmítnutí zastaralého návrhu ho zahodí, zavře dialog a obnoví seznam', async () => {
    mocks.bank.acceptMatchSuggestion.mockRejectedValue({
      response: { status: 409, data: { error: { code: 'candidate_stale', message: 'Doklad je mezitím uhrazený.' } } },
    })
    const actions = useBankTransactionActions({ reload: mocks.reload })
    actions.setSuggestions(new Map([[41, suggestion]]))
    actions.startMatch(tx)
    await flushPromises()
    await actions.acceptTxSuggestion(41, 0)

    expect(actions.suggestionFor(41)).toBeUndefined()
    expect(actions.matchingTx.value).toBeNull()
    expect(mocks.reload).toHaveBeenCalledTimes(1)
  })
})
