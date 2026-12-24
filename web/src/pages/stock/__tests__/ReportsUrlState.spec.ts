import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { reactive, ref } from 'vue'

// Záložka a filtry sestav žijí v adrese: návrat z dokladu nebo karty otevře stejnou sestavu.

const m = vi.hoisted(() => ({
  reportStatus: vi.fn(), reportSales: vi.fn(), getItem: vi.fn(), createValuation: vi.fn(), createValueTrend: vi.fn(),
  replace: vi.fn(), route: undefined as any, readable: new Set<string>(),
}))
vi.mock('@/api/stock', () => ({ stockApi: {
  accountingOptions: vi.fn().mockResolvedValue({ supplier_id: 1, features: { tax: true } }),
  reportStatus: m.reportStatus, reportSales: m.reportSales, getItem: m.getItem, listWarehouses: vi.fn().mockResolvedValue([{ id: 3, name: 'Hlavní' }]),
} }))
vi.mock('@/api/eshop', () => ({ eshopApi: {
  listCategories: vi.fn().mockResolvedValue([{ id: 12, name: 'Motocykly', path: '/12/', depth: 0, archived: false }]),
  listAttributes: vi.fn().mockResolvedValue([{ id: 14, name: 'Umístění', unit: null, data_type: 'text', archived: false }]),
} }))
vi.mock('@/components/stock/StockTaxPanel.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/api/catalogJobs', () => ({ catalogJobsApi: { createValuation: m.createValuation, createValueTrend: m.createValueTrend } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: (key: string) => m.readable.has(key), canWrite: () => true }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 1, currentSupplier: { accounting_mode: 'double_entry' } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), warning: vi.fn() }) }))
vi.mock('@/composables/useFormat', () => ({
  formatMoney: (value: number, currency = 'CZK') => `${value} ${currency}`, formatDate: (value: string) => value,
  formatDateTime: (value: string) => value, formatNumber: (value: number) => String(value), formatPercent: (value: number) => `${value} %`,
}))
vi.mock('@/composables/useTablePrefs', () => ({ useTablePrefs: () => ({ isVisible: () => true, densityClass: ref('') }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ replace: m.replace }), useRoute: () => m.route, RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
}))

import Reports from '../Reports.vue'

const stubs = { StockTaxPanel: true, ClientSearchSelect: true, PaginationBar: true, EmptyState: true, DateInput: true, CatalogJobProgress: true, ColumnPicker: true }
const open = async () => { const wrapper = mount(Reports, { global: { stubs } }); await flushPromises(); return wrapper }
const click = async (wrapper: Awaited<ReturnType<typeof open>>, text: string) => {
  await wrapper.findAll('button').find(b => b.text() === text)!.trigger('click')
  await flushPromises()
}
const salesRow = {
  invoice_item_id: 1, invoice_id: 4, invoice_number: 'F-4', invoice_type: 'invoice', tax_date: '2099-03-05', client_id: 9, client_name: 'Odběratel',
  stock_item_id: 7, sku: 'A-1', name: 'Karta', qty: '2.000', unit: 'ks', unit_price: '100.00', total_without_vat: '200.00', currency: 'EUR', total_czk: '5000.00', identifiers: [],
}
const salesReport = (over: Record<string, unknown> = {}) => ({
  fifo_available: false, items: [salesRow], pagination: { pages: 1 },
  groups: [{ id: 7, label: 'Karta', code: 'A-1', lines: 2, documents: 2, qty: '3.000', total_czk: '7400.00',
    amounts: [{ currency: 'CZK', total_without_vat: '2400.00' }, { currency: 'EUR', total_without_vat: '200.00' }] }],
  totals: { lines: 2, qty: '3.000', units: ['ks'], total_czk: '7400.00', amounts: [{ currency: 'CZK', total_without_vat: '2400.00' }, { currency: 'EUR', total_without_vat: '200.00' }] },
  ...over,
})

beforeEach(() => {
  vi.clearAllMocks()
  m.readable = new Set(['eshop', 'invoices'])
  m.route = reactive({ path: '/stock/reports', query: {} as Record<string, string> })
  m.replace.mockImplementation(async ({ query }) => { m.route.query = JSON.parse(JSON.stringify(query)) })
  m.reportStatus.mockResolvedValue({
    items: [{ warehouse_id: 3, stock_item_id: 7, sku: 'A-1', name: 'Karta', qty: '1.000', min_qty: null, warehouse_name: 'Hlavní', avg_unit_cost: '10', value_total: '10' }],
    totals: { value_total: '10.00', count: 1 },
  })
  m.reportSales.mockResolvedValue(salesReport())
  m.getItem.mockResolvedValue({ id: 7, sku: 'A-1' })
})

describe('Reports: stav sestavy v adrese', () => {
  it('záložku a zobrazení po kartách zapíše do adresy a po návratu je obnoví', async () => {
    const first = await open()
    expect(m.replace).not.toHaveBeenCalled()
    await click(first, 'stock.reports.tab_sales')
    await click(first, 'stock.reports.sales.group_item')
    expect(m.route.query).toEqual({ tab: 'sales', group_by: 'item' })
    first.unmount()

    vi.clearAllMocks()
    await open()
    expect(m.reportSales).toHaveBeenLastCalledWith(expect.objectContaining({ group_by: 'item' }))
    expect(m.reportStatus).not.toHaveBeenCalled()
  })

  it('obnoví období, odběratele, kartu, hledání i stránku a neplatné hodnoty ignoruje', async () => {
    m.route.query = { tab: 'sales', date_from: '2098-01-01', date_to: 'včera', client_id: '9', stock_item_id: '7', category_id: '-1', warehouse_id: '3', q: 'VIN', page: '2', imported: '1' }
    await open()
    expect(m.reportSales).toHaveBeenLastCalledWith(expect.objectContaining({
      date_from: '2098-01-01', client_id: 9, stock_item_id: 7, category_id: undefined, warehouse_id: 3, q: 'VIN', page: 2, include_imported: true,
    }))
    expect(m.reportSales.mock.calls.at(-1)![0].date_to).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  })

  it('stav zásob obnoví s kategorií a parametrem, na jiné stránce adresu nemění', async () => {
    const wrapper = await open()
    await wrapper.get('[data-test="status-category"]').setValue('12')
    await wrapper.get('[data-test="status-attribute"]').setValue('14')
    await flushPromises()
    expect(m.route.query).toEqual({ category_id: '12', attribute_id: '14' })
    m.replace.mockClear()
    m.reportStatus.mockClear()
    m.route.path = '/stock/items/7'
    m.route.query = {}
    await flushPromises()
    expect(m.replace).not.toHaveBeenCalled()
    expect(m.reportStatus).not.toHaveBeenCalled()
  })

  it('odkaz Sestavy z nabídky vrátí výchozí stav zásob', async () => {
    m.route.query = { tab: 'sales', group_by: 'item' }
    await open()
    m.route.query = {}
    await flushPromises()
    expect(m.reportStatus).toHaveBeenCalledTimes(1)
    expect(m.route.query).toEqual({})
  })

  it('návrat z účetní záložky na čistý odkaz otevře stav zásob', async () => {
    m.readable.add('accounting')
    m.route.query = { accounting_tab: 'tax' }
    const wrapper = await open()
    expect(wrapper.get('[data-test="tab-tax"]').attributes('aria-selected')).toBe('true')
    m.route.query = {}
    await flushPromises()
    expect(wrapper.get('[data-test="tab-status"]').attributes('aria-selected')).toBe('true')
  })

  it('vývoj hodnoty po návratu sám nepočítá', async () => {
    m.route.query = { tab: 'trend', trend_from: '2098-12-31' }
    const wrapper = await open()
    expect(m.createValueTrend).not.toHaveBeenCalled()
    expect(m.reportStatus).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="trend-hint"]').exists()).toBe(true)
  })
})

describe('Reports: obsah sestav', () => {
  it('stav zásob vede na kartu a vyprodané karty ukáže až na přání', async () => {
    const wrapper = await open()
    expect(m.reportStatus.mock.calls[0][0].hide_empty).toBe(1)
    expect(wrapper.get('tbody a').attributes('href')).toBe('/stock/items/7')
    await wrapper.get('[data-test="status-show-empty"]').setValue(true)
    await flushPromises()
    expect(m.reportStatus.mock.calls.at(-1)![0].hide_empty).toBeUndefined()
    expect(m.route.query).toEqual({ empty: '1' })
  })

  it('u prodejů v cizí měně ukáže jeden součet v Kč', async () => {
    m.route.query = { tab: 'sales', group_by: 'item' }
    const wrapper = await open()
    expect(wrapper.get('[data-test="sales-total-czk"]').text()).toContain('7400 CZK')
    expect(wrapper.get('[data-test="group-total-czk"]').text()).toBe('7400 CZK')
    await click(wrapper, 'stock.reports.sales.group_none')
    expect(wrapper.get('[data-test="row-total-czk"]').text()).toBe('5000 CZK')
  })

  it('bez kurzu dokladu součet v Kč nepředstírá a u samých korun ho neopakuje', async () => {
    m.route.query = { tab: 'sales' }
    m.reportSales.mockResolvedValueOnce(salesReport({ totals: { lines: 1, qty: '1', units: ['ks'], total_czk: null, amounts: [{ currency: 'EUR', total_without_vat: '200.00' }] } }))
    const missing = await open()
    expect(missing.get('[data-test="sales-total-czk"]').text()).toContain('stock.reports.sales.czk_missing_rate')
    missing.unmount()
    m.reportSales.mockResolvedValueOnce(salesReport({ totals: { lines: 1, qty: '1', units: ['ks'], total_czk: '10.00', amounts: [{ currency: 'CZK', total_without_vat: '10.00' }] } }))
    expect((await open()).find('[data-test="sales-total-czk"]').exists()).toBe(false)
  })
})
