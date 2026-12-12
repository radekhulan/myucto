import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { BankTransaction } from '@/api/bank'
import BankMatchedDocumentPreview from '../BankMatchedDocumentPreview.vue'

const mocks = vi.hoisted(() => ({ issued: vi.fn(), received: vi.fn(), other: vi.fn(), canRead: vi.fn() }))
vi.mock('@/api/invoices', () => ({ invoicesApi: {
  get: mocks.issued, pdfUrl: (id: number) => `/issued/${id}/pdf`, importedPdfUrl: (id: number) => `/issued/${id}/original`,
} }))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: {
  get: mocks.received, pdfUrl: (id: number) => `/received/${id}/original`, ourPdfUrl: (id: number) => `/received/${id}/pdf`,
} }))
vi.mock('@/api/otherItems', () => ({ otherItemsApi: { get: mocks.other } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: mocks.canRead }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

const pdf = { props: ['src'], template: '<div :data-src="src" />' }
const transaction = (match: Partial<BankTransaction> = {}) => ({ id: 21, matched_invoice_id: null, ...match }) as BankTransaction
const invoice = { total_with_vat: 120, currency: 'CZK', due_date: '2026-03-16' }
const stubs = { PdfFrame: pdf, RouterLink: RouterLinkStub }

beforeEach(() => {
  vi.resetAllMocks()
  mocks.canRead.mockReturnValue(true)
  mocks.issued.mockResolvedValue(invoice)
  mocks.received.mockResolvedValue(invoice)
})

describe('náhled dokladu bankovního pohybu', () => {
  it('nesahá na doklady bez párování nebo bez oprávnění', async () => {
    const wrapper = mount(BankMatchedDocumentPreview, { props: { transaction: transaction() }, global: { stubs } })
    mocks.canRead.mockImplementation((permission: string) => permission !== 'purchase_invoices')
    await wrapper.setProps({ transaction: transaction({ matched_purchase_invoice_id: 8 }) })
    await flushPromises()
    expect(wrapper.find('[data-test="bank-matched-document-preview"]').exists()).toBe(false)
    expect(mocks.issued).not.toHaveBeenCalled()
    expect(mocks.received).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('zobrazí originál přijaté faktury a při chybě obrázku použije PDF z dat dokladu', async () => {
    mocks.received.mockResolvedValue({ ...invoice, pdf_path: 'file.png', pdf_original_name: 'doklad.png' })
    const wrapper = mount(BankMatchedDocumentPreview, {
      props: { transaction: transaction({ matched_purchase_invoice_id: 8, matched_purchase_ref: 'P-8' }) }, global: { stubs },
    })
    await flushPromises()
    expect(mocks.received).toHaveBeenCalledExactlyOnceWith(8)
    expect(wrapper.get('img').attributes('src')).toBe('/received/8/original')
    await wrapper.get('img').trigger('error')
    expect(wrapper.find('[data-src="/received/8/pdf"]').exists()).toBe(true)
    await wrapper.get('button[aria-expanded]').trigger('click')
    expect(wrapper.find('[data-src]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('z jedné platby vybírá jednotlivé faktury a ignoruje pozdní odpověď z prvního výběru', async () => {
    let complete!: (value: typeof invoice) => void
    mocks.issued.mockReturnValueOnce(new Promise(resolve => { complete = resolve }))
    const wrapper = mount(BankMatchedDocumentPreview, {
      props: { transaction: transaction({
        matched_invoice_id: 7,
        matched_invoices: [7, 9].map(id => ({ invoice_id: id, varsymbol: String(id), client_name: null, amount: 120, invoice_type: 'invoice' })),
      }) }, global: { stubs },
    })
    const choices = wrapper.findAll('button[aria-pressed]')
    expect(choices).toHaveLength(2)
    await choices[1]!.trigger('click')
    await flushPromises()
    complete(invoice)
    await flushPromises()
    expect(wrapper.get('[data-src]').attributes('data-src')).toBe('/issued/9/pdf')
    expect(wrapper.getComponent(RouterLinkStub).props('to')).toBe('/invoices/9')
    expect(mocks.issued.mock.calls).toEqual([[7], [9]])
    wrapper.unmount()
  })
})
