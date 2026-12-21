import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive, ref } from 'vue'

const m = vi.hoisted(() => ({
  reportStatus: vi.fn(),
  reportSales: vi.fn(),
  reportExportUrl: vi.fn(),
  accountingOptions: vi.fn(),
  listWarehouses: vi.fn(),
  listCategories: vi.fn(),
  listAttributes: vi.fn(),
  hidden: new Set<string>(),
  readable: new Set<string>(['eshop']),
}))

vi.mock('@/api/stock', () => ({
  stockApi: {
    reportStatus: m.reportStatus,
    reportSales: m.reportSales,
    reportExportUrl: m.reportExportUrl,
    accountingOptions: m.accountingOptions,
    listWarehouses: m.listWarehouses,
  },
}))
vi.mock('@/api/eshop', () => ({ eshopApi: { listCategories: m.listCategories, listAttributes: m.listAttributes } }))
vi.mock('@/api/catalogJobs', () => ({ catalogJobsApi: {} }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: (key: string) => m.readable.has(key), canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1, currentSupplier: { accounting_mode: 'double_entry' } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (value: number) => String(value), formatDate: (value: string) => value, formatNumber: (value: number) => String(value),
  formatPercent: (value: number) => `${value} %`,
}))
vi.mock('@/composables/useTablePrefs', () => ({
  useTablePrefs: (_key: string, columns: Array<{ key: string; defaultHidden?: boolean }>) => ({
    columns,
    isVisible: (key: string) => !m.hidden.has(key),
    densityClass: ref(''),
  }),
}))
vi.mock('@/components/ui/buttonStyles', () => ({ ICONS: new Proxy({}, { get: () => 'M0 0' }), btnOutline: () => '' }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
const route = reactive<{ query: Record<string, string> }>({ query: {} })
vi.mock('vue-router', () => ({
  useRouter: () => ({ replace: vi.fn() }), useRoute: () => route, RouterLink: { template: '<a><slot /></a>' },
}))

import Reports from '../Reports.vue'

const stubs = {
  ClientSearchSelect: true, PaginationBar: true, EmptyState: true, DateInput: true, CatalogJobProgress: true, ColumnPicker: true,
  RouterLink: { template: '<a><slot /></a>' },
  StockReconciliationPanel: { props: ['initialDate', 'initialSection'], template: '<p data-test="reconciliation-panel">{{ initialDate }} {{ initialSection }}</p>' },
}

function row(over: Record<string, unknown> = {}) {
  return {
    warehouse_id: 1, stock_item_id: 7, qty: '1.000', value_total: '10.00', avg_unit_cost: '10.000000', sku: 'A-1', name: 'Karta',
    unit: 'ks', item_type: 'goods', min_qty: null, is_active: true, warehouse_code: 'HL', warehouse_name: 'Hlavní', ...over,
  }
}

describe('Reports – stav zásob', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.hidden = new Set(['sale_price', 'note'])
    m.readable = new Set(['eshop'])
    m.listWarehouses.mockResolvedValue([])
    m.listCategories.mockResolvedValue([{ id: 12, name: 'Motocykly', path: '/12/', depth: 0, archived: false }])
    m.listAttributes.mockResolvedValue([{ id: 14, name: 'VIN', unit: null, data_type: 'text', archived: false }])
    m.reportStatus.mockResolvedValue({ items: [row()], totals: { value_total: '10.00', count: 1 } })
    m.reportExportUrl.mockReturnValue('/export')
    m.accountingOptions.mockResolvedValue({ supplier_id: 1, features: { settlements: true } })
    route.query = {}
  })

  it('keeps the default request without new parameters', async () => {
    mount(Reports, { global: { stubs } })
    await flushPromises()
    const params = m.reportStatus.mock.calls[0][0]
    expect(params.category_id).toBeUndefined()
    expect(params.columns).toBeUndefined()
    expect(params.attribute_id).toBeUndefined()
  })

  it('respektuje odkaz uzávěrky do již otevřené sestavy', async () => {
    m.readable.add('accounting')
    const wrapper = mount(Reports, { global: { stubs } })
    await flushPromises()
    expect(wrapper.find('[data-test="reconciliation-panel"]').exists()).toBe(false)
    route.query = { accounting_tab: 'reconciliation', reconciliation: '2098-12-31', reconciliation_section: 'sources' }
    await flushPromises()
    expect(wrapper.get('[data-test="reconciliation-panel"]').text()).toBe('2098-12-31 sources')
  })

  it('sends category, chosen columns and parameter to data and export', async () => {
    m.hidden = new Set(['avg_cost'])
    m.reportStatus.mockResolvedValue({
      items: [row({ sale_price: '459900.00', note: 'Vitrína', attribute_value: 'VIN-1' })],
      totals: { value_total: '10.00', count: 1 },
      columns: ['value_total', 'sale_price', 'note', 'attribute'],
      attribute: { id: 14, code: 'VIN', name: 'VIN', unit: null, data_type: 'text' },
    })
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const wrapper = mount(Reports, { global: { stubs } })
    await flushPromises()

    await wrapper.find('[data-test="status-category"]').setValue('12')
    await wrapper.find('[data-test="status-attribute"]').setValue('14')
    await flushPromises()

    const params = m.reportStatus.mock.calls.at(-1)![0]
    expect(params).toMatchObject({ category_id: 12, columns: 'value_total,sale_price,note', attribute_id: 14 })
    const text = wrapper.text()
    expect(text).toContain('459900')
    expect(text).toContain('Vitrína')
    expect(text).toContain('VIN-1')
    expect(text).not.toContain('stock.reports.col_avg_cost')

    await wrapper.findAll('button').find(b => b.text().includes('stock.reports.export_xlsx'))!.trigger('click')
    expect(m.reportExportUrl).toHaveBeenCalledWith('status', 'xlsx', expect.objectContaining({
      category_id: 12, columns: 'value_total,sale_price,note', attribute_id: 14,
    }))
    expect(open).toHaveBeenCalledWith('/export', '_blank', 'noopener')
    open.mockRestore()
  })

  it('does not call catalog codebooks without eshop read permission', async () => {
    m.readable = new Set()
    const wrapper = mount(Reports, { global: { stubs } })
    await flushPromises()
    expect(m.listCategories).not.toHaveBeenCalled()
    expect(m.listAttributes).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="status-category"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="status-attribute"]').exists()).toBe(false)
  })

  it('translates a yes/no parameter in the table', async () => {
    m.reportStatus.mockResolvedValue({
      items: [row({ attribute_value: 'true' }), row({ stock_item_id: 8, attribute_value: 'false' })],
      totals: { value_total: '20.00', count: 2 },
      columns: ['avg_unit_cost', 'value_total', 'attribute'],
      attribute: { id: 15, code: 'NOVY', name: 'Nový', unit: null, data_type: 'bool' },
    })
    const wrapper = mount(Reports, { global: { stubs } })
    await flushPromises()
    const cells = wrapper.findAll('tbody td').map(td => td.text())
    expect(cells).toContain('common.yes')
    expect(cells).toContain('common.no')
    expect(cells).not.toContain('true')
  })

  it('asks for no optional columns explicitly when all are hidden', async () => {
    m.hidden = new Set(['avg_cost', 'value', 'sale_price', 'note'])
    mount(Reports, { global: { stubs } })
    await flushPromises()
    expect(m.reportStatus.mock.calls[0][0].columns).toBe('none')
  })

  it('nabídne FIFO v prodejích, zobrazuje pouze doložený zisk a po vypnutí ho neposílá do exportu', async () => {
    m.readable = new Set(['eshop', 'invoices', 'accounting'])
    const item = { invoice_item_id: 1, invoice_id: 4, name: 'Skladová karta', qty: '1.000', unit: 'ks', unit_price: '20.00',
      total_without_vat: '20.00', currency: 'CZK', identifiers: [] }
    m.reportSales.mockImplementation(async ({ include_fifo }) => ({
      fifo_available: true,
      totals: { lines: 2, qty: '2.000', units: ['ks'], amounts: [{ currency: 'CZK', total_without_vat: '40.00' }] },
      pagination: { pages: 1 },
      groups: [],
      items: include_fifo ? [
        { ...item, fifo: { status: 'complete', allocated_qty: '1.000', cost_czk: '10.00', gross_profit_czk: '10.00', margin_percent: '50.00' } },
        { ...item, invoice_item_id: 2, fifo: { status: 'unavailable', allocated_qty: '0.000', cost_czk: null, gross_profit_czk: null } },
      ] : [item],
      fifo_summary: include_fifo
        ? { complete_lines: 1, unavailable_lines: 1, partial_lines: 0, cost_czk: '10.00', gross_profit_czk: '10.00', revenue_czk: '20.00', margin_percent: '50.00' }
        : undefined,
    }))
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const wrapper = mount(Reports, { global: { stubs } })
    await flushPromises()
    await wrapper.findAll('button').find(b => b.text() === 'stock.reports.tab_sales')!.trigger('click')
    await flushPromises()
    expect(m.reportSales).toHaveBeenLastCalledWith(expect.objectContaining({ include_fifo: true }))
    expect(wrapper.find('[data-test="fifo-summary"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="fifo-unavailable"]').exists()).toBe(true)
    expect(wrapper.get('#stock-sales-category').classes()).toContain('form-select')
    expect(wrapper.get('#stock-report-warehouse').classes()).toContain('form-select')
    await wrapper.get('[data-test="include-fifo"]').setValue(false)
    await flushPromises()
    expect(wrapper.find('[data-test="fifo-summary"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="fifo-line"]').exists()).toBe(false)
    await wrapper.findAll('button').find(b => b.text() === 'stock.reports.export_xlsx')!.trigger('click')
    expect(m.reportExportUrl).toHaveBeenCalledWith('sales', 'xlsx', expect.objectContaining({ include_fifo: undefined }))
    open.mockRestore()
  })
})
