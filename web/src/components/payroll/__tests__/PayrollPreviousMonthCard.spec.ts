import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PayrollPreviousMonthCard from '../PayrollPreviousMonthCard.vue'

const m = vi.hoisted(() => ({ monthGuide: vi.fn(), run: vi.fn() }))
vi.mock('@/api/payroll', () => ({ payrollApi: { monthGuide: m.monthGuide, run: m.run } }))
vi.mock('vue-i18n', async original => ({
  ...await original<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))

const step = (key: string, state = 'done', remaining = 0) => ({ key, state, remaining, action: null, facts: null })
const guide = (steps: unknown[], status = 'closed') => ({
  period: '2026-12', before_start: null, current_step: null, runs: [{ id: 5, status, office_id: null, approve_blocker_count: 0 }], steps,
})
const render = async (period = '2027-01') => {
  const wrapper = mount(PayrollPreviousMonthCard, {
    props: { period }, global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } },
  })
  await flushPromises()
  return wrapper
}

describe('PayrollPreviousMonthCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.run.mockResolvedValue({ id: 5, payment_date: '2027-01-08', result_snapshot: { person_count: 1, totals: { payable_after_enforcement_minor: 88600 } } })
  })

  it('v lednu ukáže uzavřený prosinec se součty a potvrzením', async () => {
    m.monthGuide.mockResolvedValue(guide([step('run'), step('submissions'), step('payments'), step('closure')]))
    const wrapper = await render()
    expect(m.monthGuide).toHaveBeenCalledWith('2026-12', 'production')
    expect(wrapper.get('[data-test="previous-month-verdict"]').text()).toBe('payroll.runs.previous_month.complete')
    expect(wrapper.get('[data-test="previous-month-totals"]').text()).toContain('886')
    expect(wrapper.get('[data-test="previous-month-runs"]').attributes('data-to')).toContain('2026-12')
  })

  it('nedokončený krok přizná a neříká, že je vše v pořádku', async () => {
    m.monthGuide.mockResolvedValue(guide([step('submissions', 'awaiting'), step('payments', 'todo', 2), step('closure')]))
    const wrapper = await render()
    expect(wrapper.get('[data-test="previous-month-verdict"]').text()).toContain('open_steps {"count":2}')
    expect(wrapper.get('[data-test="previous-month-step-payments"]').text()).toContain('"count":2')
  })

  it('za krok bez oprávnění neručí', async () => {
    m.monthGuide.mockResolvedValue(guide([step('run'), step('submissions', 'unavailable'), step('closure')]))
    const wrapper = await render()
    expect(wrapper.get('[data-test="previous-month-verdict"]').text()).toBe('payroll.runs.previous_month.complete_partial')
  })

  it('neuzavřený měsíc ani chybu načtení neukazuje', async () => {
    m.monthGuide.mockResolvedValue(guide([step('run')], 'approved'))
    expect((await render()).find('[data-test="payroll-previous-month"]').exists()).toBe(false)
    m.monthGuide.mockRejectedValue(new Error('offline'))
    expect((await render()).find('[data-test="payroll-previous-month"]').exists()).toBe(false)
    expect(m.run).not.toHaveBeenCalled()
  })
})
