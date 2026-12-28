import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

// Optimalizátor rodinu needituje. Rodná čísla v profilu chodí maskovaná a backend je
// převezme podle id řádku, které se každým uložením mění. Kdyby stránka rodinu
// posílala, druhé uložení bez znovunačtení by rodná čísla tiše smazalo.
const m = vi.hoisted(() => ({
  analysis: vi.fn(),
  projectEetOff: vi.fn(),
  saveProfile: vi.fn(),
  success: vi.fn(),
}))

vi.mock('@/api/tax', () => ({
  taxApi: { analysis: m.analysis, projectEetOff: m.projectEetOff, saveProfile: m.saveProfile },
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn() }) }))
vi.mock('@/composables/useTaxEngine', () => ({
  compare: () => null,
  predict: () => null,
  regular: () => ({ net: 0 }),
  pausalPeriods: () => [],
  pausalRateChange: () => null,
}))
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return { ...actual, useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key}:${JSON.stringify(params)}` : key, locale: { value: 'cs' } }) }
})

import TaxOptimizer from '@/pages/tax/TaxOptimizer.vue'
import TaxOptimizerEetOff from '@/components/tax/TaxOptimizerEetOff.vue'
import { formatMoney } from '@/composables/useFormat'

const child = {
  id: 11, first_name: 'Dítě', last_name: 'Testovací', birth_number: '******/1234', birth_date: '2020-01-01',
  months: [],
}
const spouse = { id: 21, first_name: 'Manžel', last_name: 'Testovací', birth_number: '******/5678', eligible_months: 12 }

describe('TaxOptimizer – uložení profilu', () => {
  it('neposílá děti ani manžela, aby opakované uložení nesmazalo rodná čísla', async () => {
    m.analysis.mockResolvedValue({
      year: 2025, mode: 'forecast', is_vat_payer: false, supplier_band: 'none', constants: {},
      available_years: [2025], ytd_income: 0, months_elapsed: 1, prev: null, last_month: null,
      profile: {
        activity_rate: 60, use_actual_expenses: false, actual_expenses: 0, flat_tax_band: 'none',
        is_secondary: false, spouse_credit: true, children_count: 1, mortgage_interest: 0,
        mortgage_pre_2021: false, mortgage_months: 12, pension_contrib: 0, life_insurance: 0,
        dip_contrib: 0, long_term_care: 0, disability_12_months: 0, disability_3_months: 0,
        ztpp_months: 0, donations: 0, activities: [], children: [child], spouse_claim: spouse, osvc_months: [],
      },
    })
    m.saveProfile.mockResolvedValue({})

    const wrapper = mount(TaxOptimizer)
    await flushPromises()
    expect(wrapper.findComponent(TaxOptimizerEetOff).exists()).toBe(false)
    const save = wrapper.findAll('button').find(b => b.text().includes('tax.save'))
    expect(save).toBeTruthy()
    await save!.trigger('click')
    await flushPromises()
    await save!.trigger('click')
    await flushPromises()

    expect(m.saveProfile).toHaveBeenCalledTimes(2)
    for (const [payload] of m.saveProfile.mock.calls) {
      expect(payload).not.toHaveProperty('children')
      expect(payload).not.toHaveProperty('spouse_claim')
      expect(payload).toMatchObject({ year: 2025, children_count: 1, spouse_credit: true })
    }
    // Hláška říká, pro který rok se profil uložil (profil je roční).
    expect(m.success).toHaveBeenLastCalledWith('tax.saved_for_year:{"year":2025}')
  })
})

describe('TaxOptimizer – neplatná hodnota profilu', () => {
  it('ukáže důvod serveru u pole a po opravě ho skryje', async () => {
    m.saveProfile.mockReset().mockRejectedValueOnce({ response: { data: { error: { message: 'Neuloženo', fields: { pension_contrib: ['Částku zadejte kladně'] } } } } }).mockResolvedValue({})
    const wrapper = mount(TaxOptimizer)
    await flushPromises()
    const save = wrapper.findAll('button').find(b => b.text().includes('tax.save'))!
    const pension = wrapper.findAll<HTMLInputElement>('input[type=number]').at(-1)!
    await pension.setValue('-5')
    await save.trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="amount-error"]').text()).toBe('Částku zadejte kladně')
    await pension.setValue('5')
    expect(wrapper.find('[data-testid="amount-error"]').exists()).toBe(false)
  })
})

describe('TaxOptimizer – EET OFF', () => {
  it('počítá přirážku až na vyžádání a jen pro zadané měsíce', async () => {
    m.saveProfile.mockClear()
    m.projectEetOff.mockResolvedValue({
      months: 4, monthly_base_advance: 9661, monthly_with_surcharge: 11061,
      monthly_surcharge: 1400, total_surcharge: 5600,
    })
    const wrapper = mount(TaxOptimizerEetOff, {
      props: { year: 2027, terms: { monthly_surcharge: 1400, prior_income_limit: 1000000 } },
    })
    const form = wrapper.get('form')
    const button = form.get<HTMLButtonElement>('button')
    const income = form.get<HTMLInputElement>('[data-test="tax-eet-off-prior-income"]')
    const months = form.get<HTMLInputElement>('[data-test="tax-eet-off-months"]')

    expect(wrapper.get<HTMLDetailsElement>('details').element.open).toBe(false)
    expect(button.element.disabled).toBe(true)
    await income.setValue('1000000.01')
    expect(button.element.disabled).toBe(true)
    expect(form.get('[role="status"]').text()).toContain('tax.eet_off_limit_exceeded')
    expect(m.projectEetOff).not.toHaveBeenCalled()

    await income.setValue('1000000')
    await months.setValue('4')
    expect(button.element.disabled).toBe(false)
    await form.trigger('submit')
    await flushPromises()

    expect(m.projectEetOff).toHaveBeenCalledExactlyOnceWith({ year: 2027, months: 4, prior_income: 1000000 })
    expect(m.saveProfile).not.toHaveBeenCalled()
    const result = wrapper.get('[data-test="tax-eet-off-result"]').text()
    for (const amount of [9661, 11061, 5600]) {
      expect(result).toContain(formatMoney(amount, 'CZK'))
    }

    await months.setValue('5')
    expect(wrapper.find('[data-test="tax-eet-off-result"]').exists()).toBe(false)
  })
})
