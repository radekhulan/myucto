import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import BankTransactionOriginalAmountModal from '../BankTransactionOriginalAmountModal.vue'
import type { BankTransaction } from '@/api/bank'

const m = vi.hoisted(() => ({ set: vi.fn(), success: vi.fn(), currencies: vi.fn() }))
vi.mock('@/api/bank', () => ({ bankApi: { setOriginalAmount: m.set } }))
vi.mock('@/api/codebooks', () => ({ codebooksApi: { currencies: m.currencies } }))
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
  m.currencies.mockResolvedValue([{ code: 'CZK' }, { code: 'EUR' }, { code: 'UAH' }])
})

const options = (wrapper: ReturnType<typeof mount>) =>
  wrapper.get('[data-test="original-amount-currency"]').findAll('option').map(o => o.element.value)

describe('BankTransactionOriginalAmountModal', () => {
  it('uloží částku v cizí měně, ukáže kurz platby a ohlásí zaúčtování', async () => {
    const row = tx()
    const wrapper = mount(BankTransactionOriginalAmountModal, { props: { tx: row, accountCurrency: 'CZK' }, global: { stubs: stub } })
    await wrapper.get('[data-test="original-amount-input"]').setValue('5,81')
    await wrapper.get('[data-test="original-amount-currency"]').setValue('USD')
    expect(wrapper.get('[data-test="original-amount-rate"]').text()).toContain('22.897')
    await wrapper.get('[data-test="original-amount-save"]').trigger('click')
    await flushPromises()
    expect(m.set).toHaveBeenCalledWith(41, '5.81', 'USD')
    expect(row.original_amount).toBe(-5.81)
    expect(m.success).toHaveBeenCalledWith('bank.original_amount.saved_posted')
    expect(wrapper.emitted('saved')).toHaveLength(1)
  })

  it('nabídne EUR i další měny ČNB a firmy, výchozí je EUR a měna účtu chybí', async () => {
    const wrapper = mount(BankTransactionOriginalAmountModal, { props: { tx: tx(), accountCurrency: 'CZK' }, global: { stubs: stub } })
    await flushPromises()
    const offered = options(wrapper)
    expect(offered.slice(0, 2)).toEqual(['EUR', 'USD'])
    expect(offered).toEqual(expect.arrayContaining(['GBP', 'CHF', 'PLN', 'HUF', 'JPY', 'UAH']))
    expect(offered).not.toContain('CZK')
    expect((wrapper.get('[data-test="original-amount-currency"]').element as HTMLSelectElement).value).toBe('EUR')
    await wrapper.get('[data-test="original-amount-input"]').setValue('5,00')
    await wrapper.get('[data-test="original-amount-save"]').trigger('click')
    await flushPromises()
    expect(m.set).toHaveBeenCalledWith(41, '5.00', 'EUR')
  })

  it('na eurovém účtu nenabídne EUR, měnu spárovaného dokladu dá na první místo a bez číselníku měn nespadne', async () => {
    m.currencies.mockRejectedValue(new Error('forbidden'))
    const row = tx({ currency: 'EUR', matched_purchase_invoices: [{ purchase_invoice_id: 7, ref: 'PF-1', vendor_name: 'Dodavatel', amount: 10, currency: 'GBP' }] })
    const wrapper = mount(BankTransactionOriginalAmountModal, { props: { tx: row, accountCurrency: 'EUR' }, global: { stubs: stub } })
    await flushPromises()
    const offered = options(wrapper)
    expect(offered[0]).toBe('GBP')
    expect(offered).toContain('CZK')
    expect(offered).not.toContain('EUR')
  })

  it('uloženou částku umí odebrat', async () => {
    const wrapper = mount(BankTransactionOriginalAmountModal, {
      props: { tx: tx({ original_amount: -5.81, original_currency: 'USD' }), accountCurrency: 'CZK' }, global: { stubs: stub },
    })
    expect((wrapper.get('[data-test="original-amount-currency"]').element as HTMLSelectElement).value).toBe('USD')
    await wrapper.get('[data-test="original-amount-clear"]').trigger('click')
    await flushPromises()
    expect(m.set).toHaveBeenCalledWith(41, null, null)
  })
})
