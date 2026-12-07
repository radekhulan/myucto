import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, reactive } from 'vue'
import { useBankTransactionActions, type BankTransactionActions } from '../useBankTransactionActions'
import type { BankTransaction } from '@/api/bank'

const mocks = vi.hoisted(() => ({ deleteTransaction: vi.fn(), reload: vi.fn(), client: false, importWrite: true }))
vi.mock('@/api/bank', () => ({ bankApi: { deleteTransaction: mocks.deleteTransaction } }))
vi.mock('@/api/membershipBank', () => ({ membershipBankApi: {} }))
vi.mock('@/api/otherItems', () => ({ otherItemsApi: {} }))
vi.mock('@/api/accounting', () => ({ accountingApi: {} }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/gopay', () => ({ gopayApi: {} }))
vi.mock('@/api/invoices', () => ({ invoicesApi: {} }))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: {} }))
vi.mock('@/api/documentRequests', () => ({ documentRequestsApi: {} }))
vi.mock('vue-router', () => ({ useRouter: () => ({}) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k: string) => k, te: () => false }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({
  isClientRole: mocks.client,
  canRead: () => true,
  canWrite: (key: string) => key !== 'bank.import' || mocks.importWrite,
}) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => supplier }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useHotkey', () => ({ useHotkey: () => {} }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyMinor: String, formatDate: String }))

const supplier = reactive({ currentSupplierId: 1, currentSupplier: { accounting_mode: 'double_entry' } as Record<string, string> })
const tx = (patch: Partial<BankTransaction> = {}) => ({ id: 41, amount: 24911.66, currency: 'CZK', match_status: 'unmatched', source: 'statement', posting: null, ...patch }) as unknown as BankTransaction

function harness() {
  let actions!: BankTransactionActions
  mount(defineComponent({ setup() {
    actions = useBankTransactionActions({ reload: mocks.reload })
    return () => null
  } }))
  return actions
}

beforeEach(() => {
  vi.clearAllMocks()
  mocks.client = false
  mocks.importWrite = true
  mocks.deleteTransaction.mockResolvedValue({ deleted: true, statement_id: 7 })
})

describe('deleting a single bank transaction', () => {
  it('is offered only for a free statement transaction to staff with import rights', () => {
    const actions = harness()
    expect(actions.canRunDetailAction(tx(), 'delete')).toBe(true)
    expect(actions.canRunDetailAction(tx({ match_status: 'ignored' }), 'delete')).toBe(true)
    expect(actions.canRunDetailAction(tx({ match_status: 'manual' }), 'delete')).toBe(false)
    expect(actions.canRunDetailAction(tx({ posting: { status: 'posted' } } as Partial<BankTransaction>), 'delete')).toBe(false)
    expect(actions.canRunDetailAction(tx({ source: 'email_notice' }), 'delete')).toBe(false)
    mocks.importWrite = false
    expect(actions.canRunDetailAction(tx(), 'delete')).toBe(false)
    mocks.importWrite = true
    mocks.client = true
    expect(harness().canRunDetailAction(tx(), 'delete')).toBe(false)
  })

  it('deletes after confirmation and reloads the list', async () => {
    const actions = harness()
    actions.deleteTx(tx())
    expect(actions.deleteTarget.value?.id).toBe(41)
    await actions.confirmDelete()
    await flushPromises()
    expect(mocks.deleteTransaction).toHaveBeenCalledExactlyOnceWith(41)
    expect(mocks.reload).toHaveBeenCalled()
    expect(actions.deleteTarget.value).toBeNull()
  })

  it('keeps the dialog with the server reason when the bank document forbids deletion', async () => {
    mocks.deleteTransaction.mockRejectedValue({ response: { data: { error: { code: 'transaction_not_deletable', message: 'Smazat jde jen pohyb načtený z bankovního API.' } } } })
    const actions = harness()
    actions.deleteTx(tx())
    await actions.confirmDelete()
    expect(actions.deleteTarget.value?.id).toBe(41)
    expect(actions.deleteError.value).not.toBe('')
  })
})
