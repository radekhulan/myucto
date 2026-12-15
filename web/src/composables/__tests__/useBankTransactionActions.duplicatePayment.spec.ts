import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { useBankTransactionActions } from '../useBankTransactionActions'
import BankMatchModal from '@/components/bank/BankMatchModal.vue'
import type { BankTransaction, MatchCandidate } from '@/api/bank'

// Ruční párování s dokladem, který už kryje jiná platba: server vrátí 409
// `document_already_paid`, UI se zeptá a jen po potvrzení pošle párování znovu
// s `forceDuplicatePayment`. Bez potvrzení se nic nespáruje.

const mocks = vi.hoisted(() => ({
  bank: { matchCandidates: vi.fn(), splitSuggestions: vi.fn(), matchManual: vi.fn() },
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
const settled = { type: 'purchase_invoice', id: 901, ref: 'SYN-2099-000901', amount: 373, currency: 'CZK', paid: true, settled: true } as unknown as MatchCandidate
const duplicate = Object.assign(new Error('409'), { response: { status: 409, data: { error: { code: 'document_already_paid', message: 'Přijatá faktura SYN-2099-000901 je už uhrazená jinou platbou.' } } } })

beforeEach(() => {
  vi.clearAllMocks()
  mocks.bank.matchCandidates.mockResolvedValue({ candidates: [settled], fallback: false })
  mocks.bank.splitSuggestions.mockResolvedValue({ suggestions: [], window: 7, max: 5 })
})

async function openModal() {
  const actions = useBankTransactionActions({ reload: mocks.reload })
  actions.startMatch(tx)
  await flushPromises()
  const wrapper = mount(BankMatchModal, { props: { actions }, global: { stubs: { SearchableSelect: true, DateInput: true } } })
  await flushPromises()
  return wrapper
}

describe('ruční párování dokladu uhrazeného jinou platbou', () => {
  it('labels the candidate and matches it only after confirmation', async () => {
    mocks.bank.matchManual.mockRejectedValueOnce(duplicate).mockResolvedValueOnce({ matched: true, posting: null })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = await openModal()

    expect(wrapper.find('[data-test="match-candidate-settled"]').exists()).toBe(true)
    await wrapper.get('[data-test="match-candidate-row-paid"]').trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('bank.duplicate_payment_force_confirm'))
    expect(mocks.bank.matchManual).toHaveBeenCalledTimes(2)
    expect(mocks.bank.matchManual.mock.calls[1]![1]).toMatchObject({ purchaseInvoiceId: 901, forceDuplicatePayment: true })
    expect(mocks.reload).toHaveBeenCalled()
    wrapper.unmount()
  })

  it('does not match when the user declines', async () => {
    mocks.bank.matchManual.mockRejectedValueOnce(duplicate)
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = await openModal()

    await wrapper.get('[data-test="match-candidate-row-paid"]').trigger('click')
    await flushPromises()

    expect(mocks.bank.matchManual).toHaveBeenCalledTimes(1)
    expect(mocks.reload).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
