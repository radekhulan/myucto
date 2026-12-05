import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import BankTransactionOriginalAmountModal from '../BankTransactionOriginalAmountModal.vue'
import type { BankTransaction } from '@/api/bank'

const m = vi.hoisted(() => ({ set: vi.fn(), success: vi.fn() }))
vi.mock('@/api/bank', () => ({ bankApi: { setOriginalAmount: m.set } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: object) => params ? `${key} ${JSON.stringify(params)}` : key }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, info: vi.fn(), error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number, currency: string) => `${v} ${currency}` }))

const stub = { Modal: { template: '<section><slot /><slot name="footer" /></section>' } }
const tx = (over: Partial<BankTransaction> = {}) => ({
  id: 41, statement_id: 1, posted_at: '2026-11-24', amount: -133.03, currency: 'CZK', counterparty_name: 'Služba',
  original_amount: null, original_currency: null, ...over,
}) as BankTransaction

beforeEach(() => {
  vi.resetAllMocks()
  m.set.mockResolvedValue({ original_amount: -5.81, original_currency: 'USD', posting: { action: 'posted' } })
})

describe('BankTransactionOriginalAmountModal', () => {
  it('uloží částku v cizí měně, ukáže kurz platby a ohlásí zaúčtování', async () => {
    const row = tx()
    const wrapper = mount(BankTransactionOriginalAmountModal, { props: { tx: row, accountCurrency: 'CZK' }, global: { stubs: stub } })
    await wrapper.get('[data-test="original-amount-input"]').setValue('5,81')
    await wrapper.get('[data-test="original-amount-currency"]').setValue('usd')
    expect(wrapper.get('[data-test="original-amount-rate"]').text()).toContain('22.897')
    await wrapper.get('[data-test="original-amount-save"]').trigger('click')
    await flushPromises()
    expect(m.set).toHaveBeenCalledWith(41, '5.81', 'USD')
    expect(row.original_amount).toBe(-5.81)
    expect(m.success).toHaveBeenCalledWith('bank.original_amount.saved_posted')
    expect(wrapper.emitted('saved')).toHaveLength(1)
  })

  it('měnu účtu nepovolí a uloženou částku umí odebrat', async () => {
    const wrapper = mount(BankTransactionOriginalAmountModal, {
      props: { tx: tx({ original_amount: -5.81, original_currency: 'USD' }), accountCurrency: 'CZK' }, global: { stubs: stub },
    })
    await wrapper.get('[data-test="original-amount-currency"]').setValue('CZK')
    expect(wrapper.get('[data-test="original-amount-save"]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="original-amount-clear"]').trigger('click')
    await flushPromises()
    expect(m.set).toHaveBeenCalledWith(41, null, null)
  })
})
