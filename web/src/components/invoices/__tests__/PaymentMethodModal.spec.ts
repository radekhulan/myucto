import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import PaymentMethodModal from '../PaymentMethodModal.vue'

const request = vi.hoisted(() => ({ createDocument: vi.fn() }))

vi.mock('@/api/cash', () => ({
  cashApi: {
    listRegisters: async () => [{ id: 8, name: 'Syntetická pokladna', account_code: '211.100', is_active: true }],
    createDocument: request.createDocument,
  },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: number) => String(value) }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => (params?.number ? `${key} ${params.number}` : key) }),
}))

describe('PaymentMethodModal', () => {
  // Popis PPD jde do deníku i pokladní knihy: číslo zálohy z něj nesmí zmizet.
  it('u hotovostní úhrady zálohy nese popis PPD číslo zálohy', async () => {
    request.createDocument.mockResolvedValue({ doc_number: 'PPD-SYN' })
    const wrapper = mount(PaymentMethodModal, {
      props: { docType: 'invoice', docId: 7, docNumber: 'SYN-7', amount: 100, isProforma: true },
      global: { stubs: { DateInput: true } },
    })
    await wrapper.findAll('button').find(button => button.text() === 'invoice.pay_method.cash')!.trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'invoice.pay_common.confirm')!.trigger('click')
    await flushPromises()
    expect(request.createDocument).toHaveBeenLastCalledWith(expect.objectContaining({
      invoice_id: 7, description: 'invoice.pay_cash.proforma SYN-7',
    }))
    wrapper.unmount()
  })

  it.each([true, false])('ukáže správnou částku a náhled podle zaokrouhlení %s', async roundedCashPayment => {
    request.createDocument.mockClear()
    request.createDocument.mockResolvedValue({ doc_number: 'VPD-1' })
    const wrapper = mount(PaymentMethodModal, {
      props: {
        docType: 'purchase_invoice', docId: 7, docNumber: 'SYN-491', amount: 101, currency: 'CZK', roundedCashPayment,
      },
      global: { stubs: { DateInput: true } },
    })
    await wrapper.findAll('button').find(button => button.text() === 'invoice.pay_method.cash')!.trigger('click')
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>('input[type=number]').element.value).toBe('101')
    expect(wrapper.get('input[type=number]').attributes('disabled')).toBeDefined()
    expect(wrapper.text().includes('321 MD / 211.100 D')).toBe(!roundedCashPayment)

    await wrapper.findAll('button').find(button => button.text() === 'invoice.pay_common.confirm')!.trigger('click')
    await flushPromises()
    expect(request.createDocument).toHaveBeenCalledWith(expect.objectContaining({ purchase_invoice_id: 7, total_amount: 101 }))
    expect(wrapper.emitted('done')).toHaveLength(1)
  })

  // Zápočet proti účtu uzavírá pohledávku/závazek, dobropis saldo snižuje opačně.
  it.each([true, false])('dobropis (%s) nenabízí zápočet proti účtu', async isCreditNote => {
    const wrapper = mount(PaymentMethodModal, {
      props: { docType: 'purchase_invoice', docId: 9, docNumber: 'SYN-D', amount: 100, currency: 'CZK', isCreditNote },
      global: { stubs: { DateInput: true } },
    })
    const hasSettlement = wrapper.findAll('button').some(button => button.text() === 'invoice.pay_method.settlement')
    expect(hasSettlement).toBe(!isCreditNote)
    wrapper.unmount()
  })
})
