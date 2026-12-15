import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { EetCapabilityDevice, EetCreditNoteRefundInfo, EetPaymentPreview, EetRecord } from '@/api/eet'
import AcceptPaymentDialog from '../AcceptPaymentDialog.vue'
import EetCorrectionDialog from '../EetCorrectionDialog.vue'
import EetCreditNoteRefundDialog from '../EetCreditNoteRefundDialog.vue'
import QrInPersonPayment from '../QrInPersonPayment.vue'

const m = vi.hoisted(() => ({
  capabilities: vi.fn(),
  previewPayment: vi.fn(),
  createPaymentIntent: vi.fn(),
  cancelPaymentIntent: vi.fn(),
  markPaid: vi.fn(),
  previewCorrection: vi.fn(),
  createCorrection: vi.fn(),
}))

vi.mock('@/api/eet', () => ({
  eetApi: {
    capabilities: m.capabilities, previewPayment: m.previewPayment,
    createPaymentIntent: m.createPaymentIntent, cancelPaymentIntent: m.cancelPaymentIntent,
    previewCorrection: m.previewCorrection, createCorrection: m.createCorrection,
  },
}))
vi.mock('@/api/invoices', () => ({ invoicesApi: { markPaid: m.markPaid } }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { id: 8 } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (value: string) => value, formatDateTime: (value: string) => value, formatMoney: (value: number) => String(value),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/components/ui/Modal.vue', () => ({ default: { template: '<div><slot /><slot name="footer" /></div>' } }))

const kitchen: EetCapabilityDevice = {
  id: 1, code: 'BON-1', name: 'Kuchyně', unit_id: 1, unit_number: 1, unit_name: 'Restaurace', pos_profile: 'kitchen',
  cash_register_id: null, delegation: 'none', delegating_eic: null,
}
const legacy: EetCapabilityDevice = {
  id: 2, code: 'KASA-1', name: 'Starší pokladna', unit_id: 1, unit_number: 1, unit_name: 'Restaurace', cash_register_id: null,
}
const retail: EetCapabilityDevice = { ...kitchen, id: 3, code: 'KASA-2', pos_profile: 'retail' }
const sale = { invoiceId: 7, currency: 'CZK', remaining: 100, defaultDeviceId: kitchen.id }
const refund: EetCreditNoteRefundInfo = {
  invoice_id: 7, invoice_number: 'F-7', refund_amount: '100.00', currency: 'CZK',
  evidenced: { records: 1, remaining_czk: '100.00', remaining: '100.00', currency: 'CZK' },
}

beforeEach(() => {
  vi.clearAllMocks()
  localStorage.clear()
  m.capabilities.mockResolvedValue({ devices: [kitchen, legacy, retail] })
  m.previewPayment.mockResolvedValue({
    eet: { decision: 'required', reason_code: 'test', message: '', policy_version: 'test' },
    creates_record: true, blocks_acceptance: false, requires: [], amount: '100.00', currency: 'CZK',
  } satisfies EetPaymentPreview)
  m.createPaymentIntent.mockResolvedValue({ payment_event_id: 9, payment_order_status: 'initiated', amount: '100.00', qr: null })
  m.cancelPaymentIntent.mockResolvedValue(undefined)
  m.markPaid.mockResolvedValue({})
})
afterEach(() => { vi.useRealTimers() })

describe('zařízení pro úhrady a vratky EET', () => {
  it('ignoruje zapamatovanou kuchyň a pro náhled zvolí dostupné starší zařízení', async () => {
    localStorage.setItem('eet.device.8', String(kitchen.id))
    const wrapper = mount(AcceptPaymentDialog, { props: sale })
    await flushPromises()
    const select = wrapper.get<HTMLSelectElement>('[data-test="eet-pay-device"]')
    expect([...select.element.options].map(option => option.value)).toEqual(['2', '3'])
    expect(select.element.value).toBe('2')

    await vi.waitFor(() => expect(m.previewPayment).toHaveBeenLastCalledWith(expect.objectContaining({ device_id: legacy.id })))
    wrapper.unmount()
  })

  it('vytvoří QR s prodejním zařízením a kuchyň nenabídne ani při změně', async () => {
    localStorage.setItem('eet.device.8', String(kitchen.id))
    const wrapper = mount(QrInPersonPayment, { props: { ...sale, defaultDeviceId: retail.id } })
    await flushPromises()
    expect(m.createPaymentIntent).toHaveBeenCalledWith(
      expect.objectContaining({ device_id: retail.id }), expect.any(String),
    )
    await wrapper.get('[data-test="eet-qr-edit-toggle"]').trigger('click')
    const select = wrapper.get<HTMLSelectElement>('[data-test="eet-qr-device"]')
    expect([...select.element.options].map(option => option.value)).toEqual(['2', '3'])
    expect(select.element.value).toBe('3')
    wrapper.unmount()
  })

  it('nepošle kuchyň v požadavku na QR ani tehdy, když lze načíst jen kuchyň', async () => {
    m.capabilities.mockResolvedValue({ devices: [kitchen] })
    const wrapper = mount(QrInPersonPayment, { props: sale })
    await flushPromises()

    expect(m.createPaymentIntent).toHaveBeenCalledTimes(1)
    expect(m.createPaymentIntent.mock.lastCall?.[0]).not.toHaveProperty('device_id')
    await wrapper.get('[data-test="eet-qr-edit-toggle"]').trigger('click')
    expect(wrapper.find('[data-test="eet-qr-device"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('u kontaktní vratky dokončí refundaci přes prodejní zařízení', async () => {
    const wrapper = mount(EetCreditNoteRefundDialog, {
      props: { creditNoteId: 11, refund, defaultDeviceId: kitchen.id },
    })
    await flushPromises()
    const select = wrapper.get<HTMLSelectElement>('[data-test="eet-refund-device"]')
    expect([...select.element.options].map(option => option.value)).toEqual(['2', '3'])
    await select.setValue('3')
    await wrapper.get('[data-test="eet-refund-submit"]').trigger('click')
    expect(m.markPaid).toHaveBeenCalledWith(11, expect.any(String), {
      eet: { channel: 'cash', contact_context: 'in_person', eet_device_id: retail.id },
    })
    wrapper.unmount()
  })

  it('při opravě původní tržby z kuchyně ponechá volbu původního zařízení na serveru', async () => {
    vi.useFakeTimers()
    const record = {
      record_id: 20, kind: 'sale', device_id: kitchen.id, device_code: kitchen.code, total_amount: '100.00', currency: 'CZK',
    } as EetRecord
    m.previewCorrection.mockResolvedValue({ allowed: true, remaining: '100.00', corrected_total: '0.00',
      proposed: { total_amount: '-100.00', device_id: kitchen.id } })
    m.createCorrection.mockResolvedValue({ kind: 'refund', amount: '-100.00', currency: 'CZK' })
    const wrapper = mount(EetCorrectionDialog, { props: { record } })
    await vi.advanceTimersByTimeAsync(350)
    await flushPromises()

    expect(m.capabilities).not.toHaveBeenCalled()
    expect(wrapper.findAll('select').map(select => select.attributes('data-test'))).toEqual(['eet-correction-reason'])
    expect(m.previewCorrection).toHaveBeenCalledWith(record.record_id, { reason: 'refund' })
    await wrapper.get('[data-test="eet-correction-submit"]').trigger('click')
    expect(m.createCorrection).toHaveBeenCalledWith(record.record_id, { reason: 'refund' }, expect.any(String))
    wrapper.unmount()
  })
})
