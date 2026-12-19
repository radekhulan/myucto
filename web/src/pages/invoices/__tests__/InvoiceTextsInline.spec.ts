import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

// Popis faktury (#522) a interní poznámka (#389) se v detailu mění samostatnou akcí
// (POST /invoices/{id}/texts), i u vystavené a zaúčtované faktury. Bez textu a bez práva
// zápisu se nic neukáže, interní poznámka jen se zapnutou volbou firmy.

const m = vi.hoisted(() => ({ setTexts: vi.fn() }))
vi.mock('@/api/invoices', () => ({ invoicesApi: { setTexts: m.setTexts } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

import InvoiceTextsInline from '../InvoiceTextsInline.vue'

describe('popis faktury v detailu', () => {
  beforeEach(() => { m.setTexts.mockReset() })

  it('bez popisu a bez práva zápisu nic neukáže', () => {
    const wrapper = mount(InvoiceTextsInline, { props: { invoiceId: 9, description: null, canEdit: false } })
    expect(wrapper.find('[data-test="invoice-description-block"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('ukáže popis i bez práva zápisu, jen bez úprav', () => {
    const wrapper = mount(InvoiceTextsInline, { props: { invoiceId: 9, description: 'Hosting leden 2026', canEdit: false } })
    expect(wrapper.get('[data-test="invoice-description"]').text()).toBe('Hosting leden 2026')
    expect(wrapper.find('[data-test="invoice-description-edit"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('uloží popis samostatnou akcí a prázdný text pošle jako null', async () => {
    m.setTexts.mockResolvedValue({ id: 9, invoice_description: 'Podpora 1. 1. 2026 – 31. 1. 2026' })
    const wrapper = mount(InvoiceTextsInline, { props: { invoiceId: 9, description: null, canEdit: true } })

    await wrapper.get('[data-test="invoice-description-edit"]').trigger('click')
    expect(wrapper.emitted('editing')?.[0]).toEqual([true])
    await wrapper.get('[data-test="invoice-description-input"]').setValue('  Podpora 1. 1. 2026 – 31. 1. 2026 ')
    await wrapper.get('[data-test="invoice-description-save"]').trigger('click')
    await flushPromises()

    expect(m.setTexts).toHaveBeenCalledWith(9, { invoice_description: 'Podpora 1. 1. 2026 – 31. 1. 2026' })
    expect(wrapper.emitted('saved')?.[0]?.[0]).toMatchObject({ invoice_description: 'Podpora 1. 1. 2026 – 31. 1. 2026' })
    expect(wrapper.emitted('editing')?.at(-1)).toEqual([false])

    await wrapper.setProps({ description: 'Hosting' })
    await wrapper.get('[data-test="invoice-description-edit"]').trigger('click')
    await wrapper.get('[data-test="invoice-description-input"]').setValue('   ')
    await wrapper.get('[data-test="invoice-description-save"]').trigger('click')
    await flushPromises()
    expect(m.setTexts).toHaveBeenLastCalledWith(9, { invoice_description: null })
    wrapper.unmount()
  })

  it('interní poznámku bez zapnuté volby neukáže ani s textem', () => {
    const wrapper = mount(InvoiceTextsInline, { props: { invoiceId: 9, description: null, internalNote: 'Tajné', showInternalNote: false, canEdit: true } })
    expect(wrapper.find('[data-test="invoice-internal-note-block"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('se zapnutou volbou interní poznámku ukáže a uloží jen ji', async () => {
    m.setTexts.mockResolvedValue({ id: 9, invoice_description: null, internal_note: 'Platí přes leasing' })
    const wrapper = mount(InvoiceTextsInline, { props: { invoiceId: 9, description: 'Hosting', internalNote: null, showInternalNote: true, canEdit: true } })

    await wrapper.get('[data-test="invoice-internal-note-edit"]').trigger('click')
    expect(wrapper.find('[data-test="invoice-description-edit"]').exists()).toBe(false)
    await wrapper.get('[data-test="invoice-internal-note-input"]').setValue(' Platí přes leasing ')
    await wrapper.get('[data-test="invoice-internal-note-save"]').trigger('click')
    await flushPromises()

    expect(m.setTexts).toHaveBeenCalledWith(9, { internal_note: 'Platí přes leasing' })
    expect(wrapper.emitted('saved')?.[0]?.[0]).toMatchObject({ internal_note: 'Platí přes leasing' })
    wrapper.unmount()
  })
})
