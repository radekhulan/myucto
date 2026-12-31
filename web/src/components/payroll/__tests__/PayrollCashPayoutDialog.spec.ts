import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PayrollCashPayoutDialog from '../PayrollCashPayoutDialog.vue'
import type { PayrollPaymentBatch } from '@/api/payrollPayments'

const m = vi.hoisted(() => ({ listRegisters: vi.fn(), cashPayout: vi.fn() }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values?: unknown) => key + (values ? JSON.stringify(values) : '') }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value, formatMoneyMinor: (value: number) => String(value / 100) }))
vi.mock('@/api/cash', () => ({ cashApi: { listRegisters: m.listRegisters, documentPdfUrl: (id: number) => `/pdf/${id}` } }))
vi.mock('@/api/payrollPayments', () => ({ payrollPaymentsApi: { cashPayout: m.cashPayout } }))

const batch = {
  id: 4, channel: 'cash', export_format: 'manual', planned_payment_date: '2027-01-15', currency_code: 'CZK',
  declared_total_minor: 500_000, declared_item_count: 2, settled_minor: 100_000, exports: [],
} as unknown as PayrollPaymentBatch
const register = { id: 7, name: 'Hlavní', currency_code: 'CZK', is_active: true, is_default: true, balance: 10_000 }
const stubs = { DateInput: true, Modal: { template: '<div><slot /><slot name="footer" /></div>' }, RouterLink: { template: '<a><slot /></a>' } }

async function open() {
  const wrapper = mount(PayrollCashPayoutDialog, { props: { batch, today: '2027-01-11' }, global: { stubs } })
  await flushPromises()
  return wrapper
}

describe('PayrollCashPayoutDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.listRegisters.mockResolvedValue([{ ...register, id: 6, currency_code: 'EUR' }, register])
  })

  it('pays from the default CZK register and lists the vouchers to print', async () => {
    m.cashPayout.mockResolvedValue({
      documents: [{ id: 31, doc_number: 'VPD1', employee_name: 'Syntetická osoba', amount_minor: 400_000 }],
      skipped: ['Jiná osoba'], warnings: [],
    })
    const wrapper = await open()
    expect(wrapper.findAll('[data-test="cash-payout-register"] option')).toHaveLength(1)
    expect(wrapper.find('[data-test="cash-payout-missing"]').exists()).toBe(false)

    await wrapper.get('[data-test="cash-payout-submit"]').trigger('click')
    await flushPromises()

    expect(m.cashPayout).toHaveBeenCalledExactlyOnceWith(4, { register_id: 7, paid_on: '2027-01-11' })
    expect(wrapper.emitted('paid')).toHaveLength(1)
    expect(wrapper.get('a[href="/pdf/31"]').text()).toContain('VPD1')
    expect(wrapper.get('[data-test="cash-payout-skipped"]').text()).toContain('Jiná osoba')
    expect(wrapper.find('[data-test="cash-payout-submit"]').exists()).toBe(false)
  })

  it('warns when the register does not hold enough cash', async () => {
    m.listRegisters.mockResolvedValue([{ ...register, balance: 1_500 }])
    const wrapper = await open()
    expect(wrapper.get('[data-test="cash-payout-missing"]').text()).toContain('2500')
  })

  it('leads to the cash register when the company has none', async () => {
    m.listRegisters.mockResolvedValue([])
    const wrapper = await open()
    expect(wrapper.find('[data-test="cash-payout-no-register"] a').exists()).toBe(true)
    expect(wrapper.find('[data-test="cash-payout-submit"]').exists()).toBe(false)
  })
})
