import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createI18n } from 'vue-i18n'
import { posApi, type PosReceiptReturnDetail } from '@/api/pos'
import PosReceiptHistory from './PosReceiptHistory.vue'

vi.mock('@/api/pos', () => ({ posApi: { receiptHistory: vi.fn(), returnHistory: vi.fn(), returnDetail: vi.fn(), prepareReturn: vi.fn() } }))
vi.mock('@/composables/useFormat', () => ({ formatDateTime: () => '' }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: () => '' }))
vi.mock('./PosReceiptPrintLinks.vue', () => ({ default: { template: '<span />' } }))

const i18n = createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false })
const receipt = { receipt_id: 7, invoice_id: 5, number: 'U001', channel: 'cash' as const, amount: '100.00' }
const prepare = '[data-test="pos-return-prepare"]'

async function openReceipt(fields: Partial<PosReceiptReturnDetail> = {}) {
  vi.mocked(posApi.receiptHistory).mockResolvedValue([{ ...receipt, status: 'paid', returned_amount: '0', created_at: '2026-01-02' }])
  vi.mocked(posApi.returnDetail).mockResolvedValue({
    ...receipt, thermal_printable: true, returns: [], cash_available: true, allow_return: true,
    requires_eet_device: true, may_correct_eet: true,
    items: [{ id: 8, description: 'Položka', unit: 'ks', quantity: '2', available_quantity: '2', unit_price: '50' }],
    ...fields,
  })
  const wrapper = mount(PosReceiptHistory, {
    props: {
      supplierId: 1, deviceId: 4, refundMode: true, online: true, canReturn: true, canReturnCash: true,
      fixedRegister: true, cashRegisterId: 2, registers: [], storageKey: 'refund-test', recent: [], receiptPaper: 80, blocked: false,
    },
    global: { plugins: [i18n], stubs: { RouterLink: true } },
  })
  await flushPromises()
  expect(wrapper.text()).toContain('pos.returns.select_receipt')
  await wrapper.get('li button').trigger('click')
  await flushPromises()
  return wrapper
}

describe('Vratka z pokladny', () => {
  it('dohledá vratku po výpadku, ověří serverový stav a neopakuje výplatu', async () => {
    const row = { invoice_id: 12, receipt_id: 7, number: 'D001', receipt_number: 'U001', receipt_date: '2026-01-02',
      channel: 'cash' as const, amount: '50.00', status: 'paid', eet_missing: true }
    const wrapper = await openReceipt({ returns: [row] })
    vi.mocked(posApi.returnHistory).mockResolvedValueOnce({ items: [{ ...row, status: 'draft' }], has_more: false })
    await wrapper.findAll('button').find(b => b.text() === 'pos.returns.back_to_history')!.trigger('click')
    await wrapper.get('[role="tablist"]').findAll('button')[1]!.trigger('click')
    await flushPromises()
    expect(posApi.returnHistory).toHaveBeenCalledWith(1, expect.objectContaining({ return_view: 'open' }), expect.anything())
    expect(wrapper.text()).toContain('D001')
    await wrapper.get('li button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('pos.returns.eet_missing')
    expect(wrapper.find('[data-test="pos-return-complete"]').exists()).toBe(false)
    expect(posApi.prepareReturn).not.toHaveBeenCalled()
  })

  it('umožní částečnou vratku z původní účtenky jen online a mimo probíhající platbu', async () => {
    const wrapper = await openReceipt()
    expect(wrapper.text()).toContain('pos.returns.eet_correction')
    const quantity = wrapper.get('input[inputmode="decimal"]')
    await quantity.setValue('3')
    expect(wrapper.get(prepare).attributes('disabled')).toBeDefined()
    await quantity.setValue('1')
    expect(wrapper.get(prepare).attributes('disabled')).toBeUndefined()
    await wrapper.setProps({ blocked: true })
    expect(wrapper.get(prepare).attributes('disabled')).toBeDefined()
    await wrapper.setProps({ blocked: false, online: false })
    expect(wrapper.text()).toContain('pos.returns.online_required')
    expect(wrapper.get(prepare).attributes('disabled')).toBeDefined()
    await wrapper.setProps({ canReturn: false })
    expect(wrapper.find(prepare).exists()).toBe(false)
  })

  it.each([
    [{ cash_available: false }, 'cash.error.refund_not_enabled'],
    [{ may_correct_eet: false }, 'pos.returns.eet_device_required'],
  ] as const)('nepředvolí převod při omezení %o', async (fields, warning) => {
    const wrapper = await openReceipt(fields)
    await wrapper.get('input[inputmode="decimal"]').setValue('1')
    expect(wrapper.text()).toContain(warning)
    expect(wrapper.get(prepare).attributes('disabled')).toBeDefined()
    await wrapper.get('form').trigger('submit')
    expect(posApi.prepareReturn).not.toHaveBeenCalled()
    await wrapper.get('select').setValue('bank_transfer')
    expect(wrapper.text()).toContain('pos.returns.remote_transfer')
    expect(wrapper.text()).not.toContain('pos.returns.eet_correction')
    expect(wrapper.get(prepare).attributes('disabled')).toBeUndefined()
  })

  it('rozliší výplatu od stavu EET a upozorní na nesoulad částky', async () => {
    const refund = { invoice_id: 12, number: 'D001', channel: 'cash' as const, amount: '50.00', status: 'paid' }
    const wrapper = await openReceipt({ returns: [
      { ...refund, eet_status: 'pending', eet_amount: '-50.00' },
      { ...refund, invoice_id: 13, eet_status: 'confirmed', eet_amount: '-40.00' },
      { ...refund, invoice_id: 14, eet_status: null },
    ] })
    const badges = wrapper.findAll('[data-test="eet-record-badge"]')
    expect(badges.map(b => b.text())).toEqual(['eet.state.pending', 'eet.state.confirmed'])
    expect(wrapper.text()).toContain('-50,00')
    expect(wrapper.text().match(/pos\.returns\.eet_amount_mismatch/g)).toHaveLength(1)
  })
})
