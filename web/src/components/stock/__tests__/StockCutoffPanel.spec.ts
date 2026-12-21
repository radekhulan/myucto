import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({ report: vi.fn(), download: vi.fn() }))
vi.mock('@/api/stock', () => ({ stockApi: { reportCutoff: mocks.report } }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { id: 1 } }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (value: string) => value }))
vi.mock('@/utils/bulkJobCsv', async importOriginal => ({
  ...await importOriginal<typeof import('@/utils/bulkJobCsv')>(),
  downloadCsv: mocks.download,
}))

import StockCutoffPanel from '../StockCutoffPanel.vue'

describe('StockCutoffPanel', () => {
  it('označí aktuální položky faktury a exportuje stejný pohled včetně podkladu', async () => {
    mocks.report.mockResolvedValue({
      as_of: '2024-12-31', starts_on: '2024-01-01', has_more: true,
      exceptions: [
        { kind: 'invoiced_without_issue', evidence: 'current_invoice', invoice_id: 7, invoice_number: '=1+2',
          invoice_date: '2024-12-29', sku: 'A', name: 'Karta A', quantity: '5.000', unit: 'ks' },
        { kind: 'missing_link', evidence: 'stock_and_journal', document_id: 9, doc_number: 'VYD-9',
          doc_date: '2024-12-31', sku: 'B', name: 'Karta B', quantity: '1.000', unit: 'ks' },
      ],
      costs: [{
        document_id: 9, doc_number: 'VYD-9', doc_type: 'issue', doc_date: '2024-12-31', journal_entry_id: 4,
        account_code: '504', side: 'debit', amount: '100.00', dimensions: [],
      }],
    })
    const wrapper = mount(StockCutoffPanel, { props: { date: '2024-12-31' }, global: { stubs: ['RouterLink'] } })
    await flushPromises()
    expect(wrapper.text()).toContain('stock.cutoff.evidence_note')
    const rows = wrapper.findAll('li')
    expect(rows[0]?.text()).toContain('stock.cutoff.current_invoice')
    expect(rows[1]?.text()).toContain('stock.cutoff.stock_and_journal')
    await wrapper.get('button').trigger('click')

    expect(mocks.report).toHaveBeenCalledTimes(1)
    expect(mocks.download).toHaveBeenCalledOnce()
    const [filename, csv] = mocks.download.mock.calls[0]!
    expect(filename).toBe('prelom-obdobi-2024-12-31.csv')
    expect(csv).toContain("stock.cutoff.current_invoice;stock.cutoff.invoiced_without_issue;;;'=1+2")
    expect(csv).toContain('stock.cutoff.stock_and_journal;stock.cutoff.missing_link;VYD-9')
    expect(csv).toContain('stock.cutoff.journal;stock.cutoff.issue;VYD-9')
    expect(csv).toContain('stock.cutoff.truncated')
  })
})
