import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import LandedCostSourcePicker from '../LandedCostSourcePicker.vue'

const mocks = vi.hoisted(() => ({ listGrouped: vi.fn(), get: vi.fn() }))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: mocks }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

describe('LandedCostSourcePicker', () => {
  it('hledá zaúčtované přijaté faktury a nabízí jen nákladové položky bez naskladnění', async () => {
    const invoice = { id: 8, vendor_invoice_number: 'D2026-011', vendor_company_name: 'Dodavatel', issue_date: '2026-11-02' }
    mocks.listGrouped.mockResolvedValue({ data: [{ invoices: [invoice] }] })
    mocks.get.mockResolvedValue({
      ...invoice,
      items: [
        { id: 80, description: 'Skladová položka', stock_item_id: 50, total_without_vat: 100 },
        { id: 81, description: 'Doprava', total_without_vat: 42 },
        { id: 82, description: 'Clo', total_without_vat: 12 },
        { id: 83, description: 'Sleva', total_without_vat: -10 },
      ],
    })
    const wrapper = mount(LandedCostSourcePicker, {
      props: { excludedInvoiceId: 8, excludedItemIds: [82] },
      global: {
        stubs: {
          SearchableSelect: {
            name: 'SearchableSelect',
            props: ['modelValue', 'options', 'disabled'],
            emits: ['search', 'update:modelValue'],
            template: '<div />',
          },
        },
      },
    })
    const [invoiceSelect, itemSelect] = wrapper.findAllComponents({ name: 'SearchableSelect' })
    invoiceSelect!.vm.$emit('search', 'D2026')
    await flushPromises()
    expect(mocks.listGrouped).toHaveBeenCalledWith({
      q: 'D2026', booked: '1', document_kind: ['invoice', 'receipt'], per_page: 15,
    })
    expect(invoiceSelect!.props('options')).toEqual([
      { value: 8, label: 'D2026-011', secondary: 'Dodavatel · 2026-11-02' },
    ])
    invoiceSelect!.vm.$emit('update:modelValue', 8)
    await wrapper.setProps({ invoiceId: 8 })
    await flushPromises()

    expect(mocks.get).toHaveBeenCalledWith(8)
    expect(itemSelect!.props('options')).toEqual([{ value: 81, label: 'Doprava' }])
    itemSelect!.vm.$emit('update:modelValue', 81)
    expect(wrapper.emitted('change')?.at(-1)).toEqual([
      { purchase_invoice_id: 8, purchase_invoice_item_id: 81, description: 'Doprava' },
    ])
  })
})
