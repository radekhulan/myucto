import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AdvanceVsBulkResult, AdvanceVsPreviewRow } from '@/api/invoices'
import AdvanceVsBulkModal from '../AdvanceVsBulkModal.vue'

// Hromadné odečtení záloh podle VS: náhled po fakturách, potvrzení až po náhledu,
// výsledek po fakturách a emit jen u faktur, kde se zálohy odečetly.

const api = vi.hoisted(() => ({ preview: vi.fn(), apply: vi.fn() }))

vi.mock('@/api/invoices', () => ({
  invoicesApi: { advanceDrawdownByVsPreview: api.preview, advanceDrawdownByVsApply: api.apply },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), warning: vi.fn(), error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (value: number) => String(value),
  formatNumber: (value: number) => String(value),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))

const row = (over: Partial<AdvanceVsPreviewRow>): AdvanceVsPreviewRow => ({
  invoice_id: 1, varsymbol: '2099001', status: 'draft', client_id: 4, client_name: 'Syntetický odběratel',
  currency: 'CZK', variable_symbol: '7700123', amount_to_pay: 10296.5,
  advances: [{ id: 21, varsymbol: 'ZF-21', issue_date: '2099-01-05', available: 12000 }],
  advances_gross: 12000, amount_to_pay_after: -1703.5, overpayment: 1703.5, replace_header_advance: false,
  ready: true, reason: null, message: null, other_clients: [], ...over,
})

const result = (rows: AdvanceVsPreviewRow[]): AdvanceVsBulkResult => ({
  invoices: rows,
  summary: {
    invoices: rows.length, ready: rows.filter(r => r.ready).length, applied: rows.filter(r => r.applied).length,
    skipped: rows.filter(r => !r.ready).length, advances: 1, advances_gross: 12000, overpayments: 1,
  },
})

function mountModal() {
  return mount(AdvanceVsBulkModal, {
    props: { invoiceIds: [1, 2] },
    global: {
      stubs: {
        Modal: { template: '<div><slot /><slot name="footer" /></div>' },
        RouterLink: { props: ['to'], template: '<a :href="String(to)"><slot /></a>' },
      },
    },
  })
}

describe('AdvanceVsBulkModal', () => {
  beforeEach(() => {
    api.preview.mockReset()
    api.apply.mockReset()
  })

  it('ukáže náhled, po potvrzení odečte a ohlásí jen změněné faktury', async () => {
    const skipped = row({
      invoice_id: 2, ready: false, reason: 'no_match', message: 'Zálohy se stejným VS jsou jen na kartě jiného odběratele.',
      advances: [], advances_gross: 0, overpayment: 0, amount_to_pay_after: 500, amount_to_pay: 500,
      other_clients: [{ client_id: 9, client_name: 'Druhá karta', advances: 2, total_with_vat: 2000 }],
    })
    api.preview.mockResolvedValue(result([row({}), skipped]))
    api.apply.mockResolvedValue(result([row({ applied: true })]))
    const wrapper = mountModal()
    await flushPromises()

    expect(api.preview).toHaveBeenCalledWith([1, 2])
    expect(api.apply).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="advance-vs-bulk-row-1"]').text()).toContain('invoice.advance_vs_bulk.refund')
    const other = wrapper.get('[data-test="advance-vs-bulk-row-2"]')
    expect(other.text()).toContain('Zálohy se stejným VS jsou jen na kartě jiného odběratele.')
    expect(other.find('a[href="/clients/9"]').exists()).toBe(true)

    await wrapper.get('[data-test="advance-vs-bulk-confirm"]').trigger('click')
    await flushPromises()
    expect(api.apply).toHaveBeenCalledWith([1])
    expect(wrapper.emitted('applied')).toEqual([[[1]]])
    expect(wrapper.get('[data-test="advance-vs-bulk-row-1"]').text()).toContain('invoice.advance_vs_bulk.state.applied')
    expect(wrapper.find('[data-test="advance-vs-bulk-confirm"]').exists()).toBe(false)
  })

  it('bez připravené faktury potvrzení nepustí', async () => {
    api.preview.mockResolvedValue(result([row({ ready: false, reason: 'no_variable_symbol', advances: [] })]))
    const wrapper = mountModal()
    await flushPromises()
    expect(wrapper.get('[data-test="advance-vs-bulk-confirm"]').attributes('disabled')).toBeDefined()
  })

  it('velký výběr pošle po dávkách a ukáže důvod přeplatku bez povolení', async () => {
    const ids = Array.from({ length: 60 }, (_, i) => i + 1)
    api.preview.mockImplementation(async (chunk: number[]) => result(chunk.map(id => row({
      invoice_id: id, ...(id === 60 ? { ready: false, reason: 'refund_not_allowed', message: 'Přeplatek bez povolení.' } : {}),
    }))))
    api.apply.mockImplementation(async (chunk: number[]) => result(chunk.map(id => row({ invoice_id: id, applied: true }))))
    const wrapper = mount(AdvanceVsBulkModal, {
      props: { invoiceIds: ids },
      global: { stubs: { Modal: { template: '<div><slot /><slot name="footer" /></div>' }, RouterLink: { props: ['to'], template: '<a><slot /></a>' } } },
    })
    await flushPromises()
    expect(api.preview.mock.calls.map(c => (c[0] as number[]).length)).toEqual([50, 10])
    expect(wrapper.find('[data-test="advance-vs-bulk-refund"]').exists()).toBe(true)
    await wrapper.get('[data-test="advance-vs-bulk-confirm"]').trigger('click')
    await flushPromises()
    expect(api.apply.mock.calls.map(c => (c[0] as number[]).length)).toEqual([50, 9])
    expect((wrapper.emitted('applied')![0][0] as number[]).length).toBe(59)
  })
})
