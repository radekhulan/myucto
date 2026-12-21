import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ report: vi.fn(), download: vi.fn() }))
vi.mock('@/api/stock', () => ({ stockApi: { reportCutoff: mocks.report } }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { id: 1 } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, locale: { value: 'cs' } }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: string) => value }))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: mocks.download }))

import StockCutoffPanel from '../StockCutoffPanel.vue'

const report = {
  as_of: '2024-12-31', starts_on: '2024-01-01', has_more: true, fingerprint: 'a'.repeat(64),
  page_size: 200, exceptions_page: 1, costs_page: 1, exceptions_count: 201, costs_count: 200,
  exceptions: [
    { kind: 'invoiced_without_issue', evidence: 'current_invoice', invoice_id: 7, invoice_line_id: 71, invoice_number: '20240007',
      invoice_date: '2024-12-29', sku: 'A', name: 'Karta A', quantity: '5.000', unit: 'ks' },
    { kind: 'missing_link', evidence: 'stock_and_journal', document_id: 9, stock_line_id: 2, doc_number: 'VYD-9',
      doc_date: '2024-12-31', sku: 'B', name: 'Karta B', quantity: '1.000', unit: 'ks' },
  ],
  costs: [{
    document_id: 9, doc_number: 'VYD-9', doc_type: 'issue', doc_date: '2024-12-31', journal_entry_id: 4, entry_date: '2024-12-31',
    account_code: '504', side: 'debit', amount: '100.00', dimensions: [], cost_kind: 'movement', related_documents: [],
  }],
}
const mountPanel = () => mount(StockCutoffPanel, {
  props: { date: '2024-12-31' }, global: { stubs: ['RouterLink', 'StockCutoffEvidencePanel'] },
})

describe('StockCutoffPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mocks.report.mockResolvedValue(report)
  })

  it('označí aktuální položky faktury a vyžádá úplný export s otiskem podkladů', async () => {
    const wrapper = mountPanel()
    await flushPromises()
    expect(wrapper.text()).toContain('stock.cutoff.evidence_note')
    const rows = wrapper.findAll('li')
    expect(rows[0]?.text()).toContain('stock.cutoff.current_invoice')
    expect(rows[1]?.text()).toContain('stock.cutoff.stock_and_journal')
    await wrapper.findAll('button').find(btn => btn.text().includes('stock.cutoff.export_csv'))!.trigger('click')

    expect(mocks.report).toHaveBeenCalledTimes(1)
    expect(mocks.download).toHaveBeenCalledExactlyOnceWith(
      `/stock/reports/cutoff?date=2024-12-31&format=csv&fingerprint=${report.fingerprint}&lang=cs`,
      'stock-cutoff-2024-12-31.csv',
    )
  })

  it('stránkuje výjimky nezávisle na nákladech a odmítne změněný výběr', async () => {
    const wrapper = mountPanel()
    await flushPromises()
    mocks.report.mockRejectedValueOnce({ response: { data: { error: { code: 'stock_cutoff_changed' } } } })
    await wrapper.findAll('button').find(btn => btn.text().includes('stock.cutoff.next'))!.trigger('click')
    await flushPromises()
    expect(mocks.report).toHaveBeenLastCalledWith('2024-12-31', { exceptions_page: 2, costs_page: 1, fingerprint: report.fingerprint })
    expect(wrapper.get('[role="alert"]').text()).toBe('stock.cutoff.changed')
    await wrapper.findAll('button').find(btn => btn.text().includes('stock.cutoff.refresh'))!.trigger('click')
    await flushPromises()
    expect(mocks.report).toHaveBeenLastCalledWith('2024-12-31', undefined)
  })
})
