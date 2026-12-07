import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const m = vi.hoisted(() => ({ get: vi.fn(), update: vi.fn(), success: vi.fn(), error: vi.fn() }))

vi.mock('@/api/closing', () => ({ averageEmployeesApi: { get: m.get, update: m.update } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: m.error }) }))
vi.mock('@/composables/useFormat', () => ({
  formatDate: (d: string) => d,
  formatMonth: (m: string) => m,
  formatPeriodNumeric: (m: string) => m,
  formatNumber: (v: number) => String(v),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import AverageEmployeesPanel from '@/components/accounting/AverageEmployeesPanel.vue'

const suggestion = {
  from: '2030-01-01', to: '2030-12-31', months: 12, value: 5.2, exact: '5.2473', rounded: 5,
  monthly: [{ month: '2030-01', days: 31, source: 'takeover', reference_month: null, fte: 7.5, headcount: 8 }],
  employments: [{ id: 7, code: 'ZAM-7', relation_type: 'employment', counted: true, average: 0, months: {}, notes: ['takeover_parental_leave'] }],
  notes: [],
}

function payload(overrides: Record<string, unknown> = {}) {
  return { period_id: 3, starts_on: '2030-01-01', ends_on: '2030-12-31', value: 0, source: 'supplier', period_value: null, supplier_value: 0, suggestion, mismatch: true, warning: 'x', ...overrides }
}

const periods = [
  { id: 2, fiscal_year: 2029, starts_on: '2029-01-01', ends_on: '2029-12-31' },
  { id: 3, fiscal_year: 2030, starts_on: '2030-01-01', ends_on: '2030-12-31' },
]

describe('AverageEmployeesPanel', () => {
  beforeEach(() => vi.clearAllMocks())

  it('načte nejnovější období, ukáže rozpor a rozpis návrhu', async () => {
    m.get.mockResolvedValue(payload())
    const wrapper = mount(AverageEmployeesPanel, { props: { periods, canWrite: true } })
    await flushPromises()
    expect(m.get).toHaveBeenCalledWith(3)
    expect(wrapper.find('[data-test="average-employees-warning"]').text()).toBe('accounting.closing.settings.avg_employees_period.warning_mismatch')
    await wrapper.find('[data-test="average-employees-breakdown-toggle"]').trigger('click')
    const breakdown = wrapper.find('[data-test="average-employees-breakdown"]')
    expect(breakdown.text()).toContain('ZAM-7')
    expect(breakdown.text()).toContain('accounting.closing.settings.avg_employees_period.note.takeover_parental_leave')
  })

  it('Použít návrh uloží návrh k období jedním klikem', async () => {
    m.get.mockResolvedValue(payload())
    m.update.mockResolvedValue(payload({ value: 5.2, source: 'period', period_value: 5.2, mismatch: false, warning: null }))
    const wrapper = mount(AverageEmployeesPanel, { props: { periods, canWrite: true } })
    await flushPromises()
    await wrapper.find('[data-test="average-employees-use"]').trigger('click')
    await flushPromises()
    expect(m.update).toHaveBeenCalledWith(3, 5.2)
    expect(wrapper.find('[data-test="average-employees-warning"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="average-employees-use"]').exists()).toBe(false)
    expect((wrapper.find('[data-test="average-employees-input"]').element as HTMLInputElement).value).toBe('5.2')
  })

  it('bez přístupu ke mzdám ukáže jen měsíční souhrn', async () => {
    m.get.mockResolvedValue(payload({ suggestion: { ...suggestion, employments: [], employments_hidden: true } }))
    const wrapper = mount(AverageEmployeesPanel, { props: { periods, canWrite: false } })
    await flushPromises()
    await wrapper.find('[data-test="average-employees-breakdown-toggle"]').trigger('click')
    expect(wrapper.find('[data-test="average-employees-employments-hidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="average-employees-use"]').exists()).toBe(false)
  })

  it('bez mzdové evidence nabídne jen ruční údaj a bez práva zápisu nic neukládá', async () => {
    m.get.mockResolvedValue(payload({ suggestion: null, mismatch: false, warning: null, source: 'none', value: null }))
    const wrapper = mount(AverageEmployeesPanel, { props: { periods, canWrite: false, initialPeriodId: 2 } })
    await flushPromises()
    expect(m.get).toHaveBeenCalledWith(2)
    expect(wrapper.find('[data-test="average-employees-no-payroll"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="average-employees-save"]').exists()).toBe(false)
  })
})
