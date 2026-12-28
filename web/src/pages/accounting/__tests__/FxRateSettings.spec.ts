import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ get: vi.fn(), setAnnual: vi.fn(), upsert: vi.fn(), prefill: vi.fn(), error: vi.fn(), success: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: {
  getFxRateSettings: m.get, setFxRateMode: vi.fn(), setFxAnnualPeriod: m.setAnnual, upsertFixedRate: m.upsert, cnbPrefillRate: m.prefill, deleteFixedRate: vi.fn(),
} }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: m.error, success: m.success }) }))
vi.mock('@/utils/date', async original => ({ ...await original<typeof import('@/utils/date')>(), appIsoDate: () => '2026-09-01' }))
vi.mock('vue-i18n', async original => ({ ...await original<typeof import('vue-i18n')>(), useI18n: () => ({ locale: { value: 'cs' }, t: (key: string, p?: object) => p ? `${key} ${JSON.stringify(p)}` : key }) }))

import FxRateSettings from '@/pages/accounting/FxRateSettings.vue'

const periods = [
  { fiscal_year: 20262, label: '2026/2', starts_on: '2026-07-01', ends_on: '2027-06-30' },
  { fiscal_year: 2026, label: '2026', starts_on: '2026-01-01', ends_on: '2026-06-30' },
]
const settings = (extra: object) => ({ mode: 'fixed_annual', rates: [{ id: 1, currency_code: 'EUR', fiscal_year: 20262, month: 0, rate: 25, source: 'manual', updated_at: '2026-07-01' }],
  annual_period_from: null, annual_period_undecided: false, periods, ...extra })

async function open(extra = {}) {
  m.get.mockResolvedValue(settings(extra))
  const wrapper = mount(FxRateSettings, { props: { embedded: true } })
  await flushPromises()
  return wrapper
}

describe('FxRateSettings: roční kurz podle účetního období', () => {
  beforeEach(() => vi.clearAllMocks())

  it('roční kurz se zadává k období, předvolené je běžící', async () => {
    const wrapper = await open()
    expect((wrapper.get('[data-test="fx-annual-period"]').element as HTMLSelectElement).value).toBe('20262')
    expect(wrapper.find('[data-test="fx-annual-choice"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('accounting.fx_rates.annual_label {"year":"2026/2"}')
    m.prefill.mockResolvedValue({ rate: 24.5, rate_date: '2026-07-01' })
    await wrapper.findAll('button').find(b => b.attributes('title') === 'accounting.fx_rates.prefill')!.trigger('click')
    await flushPromises()
    expect(m.prefill).toHaveBeenCalledWith('EUR', 20262, 0)
    m.upsert.mockResolvedValue([])
    await wrapper.findAll('button').find(b => b.text() === 'accounting.fx_rates.add')!.trigger('click')
    await flushPromises()
    expect(m.upsert).toHaveBeenCalledWith({ currency: 'EUR', fiscal_year: 20262, month: 0, rate: 24.5 })
  })

  it('měsíční kurz dál patří ke kalendářnímu roku a měsíci', async () => {
    const wrapper = await open({ mode: 'fixed_monthly', annual_period_undecided: true })
    expect(wrapper.find('[data-test="fx-annual-period"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="fx-annual-choice"]').exists()).toBe(false)
  })

  it('firma se staršími ročními kurzy zvolí, od kterého období platí po celé období', async () => {
    const wrapper = await open({ annual_period_undecided: true })
    const save = wrapper.get('[data-test="fx-annual-choice-save"]')
    expect(save.attributes('disabled')).toBeDefined()
    await wrapper.get('[data-test="fx-annual-choice-period"]').setValue('20262')
    m.setAnnual.mockResolvedValue({ annual_period_from: '2026-07-01', annual_period_undecided: false, periods })
    await save.trigger('click')
    await flushPromises()
    expect(m.setAnnual).toHaveBeenCalledWith(20262)
    expect(wrapper.find('[data-test="fx-annual-choice"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="fx-annual-since"]').exists()).toBe(true)
    // Kurz platný po celé období se v přehledu ukáže s jeho hranicemi, ne jako kalendářní rok.
    const row = wrapper.get('tbody tr').text()
    expect(row).toContain('accounting.fx_rates.period_option')
    expect(row).not.toContain('annual_label')
  })
})
