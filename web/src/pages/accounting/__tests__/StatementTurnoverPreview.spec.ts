import { beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'

const m = vi.hoisted(() => ({
  request: vi.fn(), category: vi.fn(), exportReport: vi.fn(), error: vi.fn(),
  canWrite: vi.fn(), replace: vi.fn(), query: {} as Record<string, string>,
}))
vi.mock('@/api/accounting', () => ({
  isStatement504: () => false,
  accountingApi: {
    listPeriods: async () => [1, 2].map(id => ({
      id, fiscal_year: 2100 - id, starts_on: (2100 - id) + '-01-01', ends_on: (2100 - id) + '-12-31', status: 'open',
    })),
    getBalanceSheet: m.request, getIncomeStatement: m.request, getIncomeStatementByFunction: m.request,
    getStatementFunctionMap: async () => ({ rows: [], unassigned: [] }),
    getEntityCategory: m.category, exportReport: m.exportReport,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))
vi.mock('@/composables/useDisplayPrefs', () => ({ initialStatementView: async () => 'statement', useDisplayDefault: () => ref('czk') }))
vi.mock('@/composables/useStatementLayout', () => ({ useStatementLayout: () => ({ layout: ref('side') }) }))
vi.mock('@/composables/useAccrualSpread', () => ({
  useAccrualSpread: () => ({ enabled: ref(true), restore: async () => {}, param: () => ({ accrual_spread: 1 }) }),
}))
vi.mock('@/composables/useInventoryValuation', () => ({
  useInventoryValuation: () => ({ enabled: ref(false), restore: async () => {}, param: () => ({ inventory_valuation: 0 }) }),
}))
vi.mock('vue-router', () => ({
  RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' },
  useRoute: () => ({ query: m.query }), useRouter: () => ({ replace: m.replace }),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, values: object = {}) => key + Object.values(values).join(' '), locale: ref('cs') }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: m.error }) }))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (n: number) => n + ' Kč' }))

import BalanceSheet from '../BalanceSheet.vue'
import IncomeStatement from '../IncomeStatement.vue'
import IncomeStatementByFunction from '../IncomeStatementByFunction.vue'

const global = { stubs: {
  ActivationBanner: true, DimensionReportFilters: true, DimensionReportLinks: true, DateInput: true,
  EmptyState: true, YearEndTaxEstimate: true, AccrualSpreadToggle: true, InventoryValuationToggle: true,
  ActionBar: { props: ['actions'], template: '<div><button v-for="a in actions" :key="a.key" :disabled="a.disabled" @click="a.run">{{ a.label }}</button></div>' },
} }
const report = {
  as_of: '2099-12-31', period: { id: 1 }, scope: 'full', entity: {}, assets: [], liabilities: [],
  rows: [{ row_code: '1', label: 'TEST', accounts: [] }], checks: { balanced: true, profit_matches: true, assets_net: 10, liabilities_total: 10 },
}
const conflict = {
  code: 'net_turnover_membership_conflict', mapping_fiscal_year: 2097, mapping_period_id: 3, difference: -21.01,
  accounts: [{ account_code: '662.911', name: 'TEST', nature_amount: null, purpose_amount: 21.01, issues: ['turnover_only_purpose'] }],
}
function failure(error: object, status = 422) { return { response: { status, data: { error } } } }
const notice = '[data-test="statement-turnover-preview"]'

beforeEach(() => {
  vi.resetAllMocks()
  m.query = {}
  m.request.mockResolvedValue(report)
  m.canWrite.mockReturnValue(true)
  m.category.mockResolvedValue({ category: 'micro' })
})

it.each([BalanceSheet, IncomeStatement, IncomeStatementByFunction])('offers full preview only until explicit scope is selected, page %#', async (page) => {
  m.request.mockRejectedValueOnce(failure(conflict))
  const w = mount(page, { global })
  await flushPromises()
  expect(m.request).toHaveBeenCalledTimes(2)
  expect(m.request.mock.calls[0]![0]).toMatchObject({ period_id: 1, scope: 'auto', accrual_spread: 1, inventory_valuation: 0 })
  expect(m.request.mock.calls[1]![0]).toEqual({ ...m.request.mock.calls[0]![0], scope: 'full' })
  expect(m.category).not.toHaveBeenCalled()
  expect(m.error).not.toHaveBeenCalled()
  const warning = w.get(notice)
  expect(warning.text()).toContain('2097')
  expect(warning.text()).toContain('-21.01 Kč')
  expect(warning.text()).toContain('662.911')
  expect(warning.text()).toContain('checks.issue.turnover_only_purpose')
  expect(warning.get('a').attributes('href')).toBe('/admin/settings?tab=accounting&turnover_period_id=3#net-turnover')
  const pdf = () => w.findAll('button').find(b => b.text().endsWith('export_pdf'))!
  expect(pdf().element.disabled).toBe(true)
  expect(m.exportReport).not.toHaveBeenCalled()
  await w.get('select[data-test="statement-scope"]').setValue('full')
  await flushPromises()
  expect(m.request).toHaveBeenCalledTimes(3)
  expect(m.request.mock.calls[2]![0].scope).toEqual('full')
  expect(w.find(notice).exists()).toBe(false)
  expect(pdf().element.disabled).toBe(false)
  m.exportReport.mockResolvedValue({ data: new Blob(['x']) })
  await pdf().trigger('click')
  await flushPromises()
  expect(m.exportReport).toHaveBeenCalledWith(expect.any(String), expect.objectContaining({ scope: 'full', format: 'pdf', period_id: 1 }))
  w.unmount()
})

it('preserves date, period, filters and auto in history and repeats category detection after a period change', async () => {
  m.query = { period_id: '1', from: '2099-01-01', to: '2099-10-19', dimension_value_id: '42', dimension_descendants: '0' }
  m.request.mockRejectedValueOnce(failure({ code: conflict.code }))
  m.canWrite.mockReturnValue(false)
  const w = mount(BalanceSheet, { global })
  await flushPromises()
  expect(w.get(notice).find('a').exists()).toBe(false)
  expect(m.request.mock.calls[1]![0]).toMatchObject({ as_of: '2099-10-19', period_id: 1, dimension_value_id: '42', dimension_descendants: 0, scope: 'full' })
  expect(m.replace.mock.calls[0]![0].query.scope).toBeUndefined()
  await w.get('select').setValue('2')
  await flushPromises()
  expect(w.find(notice).exists()).toBe(false)
  expect(m.request.mock.calls[2]![0]).toMatchObject({ period_id: 2, scope: 'auto' })
  expect(m.category).toHaveBeenCalledWith(2)
  w.unmount()
})

it.each([
  { status: 422, code: 'invalid_statement_scope', scope: 'auto' },
  { status: 422, code: conflict.code, scope: 'small' },
  { status: 403, code: conflict.code, scope: 'auto' },
])('does not retry unrelated errors or explicit scope $scope with $code ($status)', async ({ status, code, scope }) => {
  m.query = { scope }
  m.request.mockRejectedValueOnce(failure({ code, message: 'original error' }, status))
  const w = mount(BalanceSheet, { global })
  await flushPromises()
  expect(m.request).toHaveBeenCalledTimes(1)
  expect(m.error).toHaveBeenCalledWith('original error')
  expect(w.find(notice).exists()).toBe(false)
  w.unmount()
})

it('ignores a late response from an earlier period', async () => {
  let finish!: (value: object) => void
  m.request.mockRejectedValueOnce(failure(conflict)).mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
  const w = mount(BalanceSheet, { global })
  await flushPromises()
  expect(m.request).toHaveBeenCalledTimes(2)
  await w.get('select').setValue('2')
  await flushPromises()
  finish({ ...report, entity: { name: 'OLD' } })
  await flushPromises()
  expect(w.text()).not.toContain('OLD')
  expect(w.find(notice).exists()).toBe(false)
  expect(m.category).toHaveBeenCalledTimes(1)
  w.unmount()
})

it('keeps the original function map correction when the full view is unavailable', async () => {
  m.request.mockRejectedValueOnce(failure(conflict)).mockRejectedValueOnce(failure({ code: 'function_map_incomplete', message: 'MAP' }))
  const w = mount(IncomeStatementByFunction, { global })
  await flushPromises()
  expect(m.request).toHaveBeenCalledTimes(2)
  expect(w.text()).toContain('MAP')
  expect(w.find(notice).exists()).toBe(false)
  expect(m.error).not.toHaveBeenCalled()
  w.unmount()
})
