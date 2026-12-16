import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import BankAdvancesFromPaymentsModal from '../BankAdvancesFromPaymentsModal.vue'
import { chunkRows, countByTab, mergeRows, rowState, summarizeRows } from '../advancesFromPayments'
import type { AdvanceFromPaymentRow } from '@/api/bank'

const m = vi.hoisted(() => ({ preview: vi.fn(), execute: vi.fn(), success: vi.fn(), warning: vi.fn() }))
vi.mock('@/api/bank', () => ({
  bankApi: { advancesFromPaymentsPreview: m.preview, advancesFromPaymentsExecute: m.execute },
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) => (params && 'detail' in params ? `${key}:${String(params.detail)}` : key),
    te: (key: string) => key.startsWith('bank.advances_from_payments.reason.'),
  }),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 7 }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, warning: m.warning, error: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatMoney: (v: number, currency: string) => `${v} ${currency}` }))

const stubs = { Modal: { template: '<section><slot /><slot name="footer" /></section>' }, RouterLink: { template: '<a><slot /></a>' } }

function row(over: Partial<AdvanceFromPaymentRow>): AdvanceFromPaymentRow {
  return {
    transaction_id: 1, posted_at: '2026-11-12', amount: 1500, currency: 'CZK', variable_symbol: '260289',
    counterparty_name: 'Plátce', client_id: 5, client_name: 'Odběratel A', candidates: [], existing_proforma: null,
    item: { description: 'Záloha', vat_rate_id: 1, vat_rate: 21, prices_include_vat: true, unit: '', source: 'template' },
    tax_document: true, ready: true, reason: null, detail: null, ...over,
  }
}

const ready = row({ transaction_id: 11 })
const ready2 = row({ transaction_id: 12, amount: 900 })
const unknown = row({ transaction_id: 13, client_id: null, client_name: null, item: null, ready: false, reason: 'unknown_customer' })
const filed = row({ transaction_id: 14, ready: false, item: null, reason: 'vat_period_filed', detail: 'přiznání k DPH za 11/2026' })

beforeEach(() => {
  vi.resetAllMocks()
  m.preview.mockResolvedValue({
    rows: [ready, ready2, unknown, filed],
    summary: { incoming: 4, ready: 2, skipped: 2, outgoing: 1, ready_amount: 2400, tax_documents: 2 },
    execute_limit: 1,
  })
})

describe('BankAdvancesFromPaymentsModal', () => {
  it('previews payments by tab, creates nothing before confirmation and then processes ready payments in chunks', async () => {
    m.execute
      .mockResolvedValueOnce({ rows: [{ ...ready, created: true, proforma_id: 101, proforma_varsymbol: 'ZF1', tax_document_id: 102, tax_document_varsymbol: 'DD1' }], summary: {} })
      .mockResolvedValueOnce({ rows: [{ ...ready2, ready: false, reason: 'step_failed', detail: 'Uzavřené období', created: false }], summary: {} })
    const wrapper = mount(BankAdvancesFromPaymentsModal, { props: { statementId: 3 }, global: { stubs } })
    await flushPromises()

    expect(m.preview).toHaveBeenCalledWith(3)
    expect(m.execute).not.toHaveBeenCalled()
    expect(wrapper.find('[data-active]').attributes('data-testid')).toBe('advances-tab-ready')
    expect(wrapper.find('[data-test="advances-row-13"]').exists()).toBe(false)

    await wrapper.get('[data-testid="advances-tab-skipped"]').trigger('click')
    expect(wrapper.get('[data-test="advances-row-13"]').text()).toContain('bank.advances_from_payments.reason.unknown_customer')
    expect(wrapper.get('[data-test="advances-row-14"]').text()).toContain('přiznání k DPH za 11/2026')

    await wrapper.get('[data-test="advances-confirm"]').trigger('click')
    await flushPromises()

    expect(m.execute).toHaveBeenNthCalledWith(1, 3, [{ transaction_id: 11, client_id: 5 }])
    expect(m.execute).toHaveBeenNthCalledWith(2, 3, [{ transaction_id: 12, client_id: 5 }])
    expect(wrapper.emitted('done')?.[0]).toEqual([1])
    expect(m.warning).toHaveBeenCalled()
    expect(wrapper.find('[data-active]').attributes('data-testid')).toBe('advances-tab-created')
    expect(wrapper.get('[data-test="advances-row-11"]').text()).toContain('ZF1')
    expect(wrapper.get('[data-test="advances-row-11"]').text()).toContain('DD1')
  })

  it('offers no confirmation when nothing is ready', async () => {
    m.preview.mockResolvedValue({ rows: [unknown], summary: { incoming: 1, ready: 0, skipped: 1, outgoing: 0, ready_amount: 0, tax_documents: 0 }, execute_limit: 25 })
    const wrapper = mount(BankAdvancesFromPaymentsModal, { props: { statementId: 3 }, global: { stubs } })
    await flushPromises()
    expect(wrapper.get('[data-test="advances-confirm"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-active]').attributes('data-testid')).toBe('advances-tab-all')
  })
})

describe('advancesFromPayments helpers', () => {
  it('chunks, merges results in order and keeps unprocessed ready rows out of the ready tab after finishing', () => {
    expect(chunkRows([1, 2, 3], 2)).toEqual([[1, 2], [3]])
    const merged = mergeRows([ready, unknown], [{ ...ready, created: true }])
    expect(merged.map(r => r.transaction_id)).toEqual([11, 13])
    expect(rowState(merged[0]!)).toBe('created')
    expect(rowState(ready2, true)).toBe('skipped')
    expect(countByTab([ready, unknown], false)).toEqual({ ready: 1, created: 0, skipped: 1, all: 2 })
    expect(summarizeRows([ready, ready2, unknown], 2)).toMatchObject({ incoming: 3, ready: 2, ready_amount: 2400, tax_documents: 2, outgoing: 2 })
  })
})
