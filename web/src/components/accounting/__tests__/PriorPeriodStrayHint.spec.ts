import { describe, it, expect, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('vue-router', () => ({
  RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))

vi.mock('@/composables/useFormat', () => ({ formatDate: (d: string) => d }))

import PriorPeriodStrayHint from '@/components/accounting/PriorPeriodStrayHint.vue'

function stray(entryCount: number, deletable: boolean) {
  return {
    fiscal_year: 2016,
    status: 'open',
    before_accounting_start: {
      period_id: 93,
      starts_on: '2016-01-01',
      ends_on: '2016-12-31',
      accounting_starts_on: '2026-01-01',
      entry_count: entryCount,
      deletable,
    },
    count: entryCount,
    findings: [],
  }
}

describe('PriorPeriodStrayHint', () => {
  it('u běžného otevřeného loňského roku nic neukazuje', () => {
    const wrapper = mount(PriorPeriodStrayHint, { props: { value: { fiscal_year: 2025, status: 'open' } } })
    expect(wrapper.find('[data-test="prior-period-stray"]').exists()).toBe(false)
  })

  it('u období se zápisy vede krok za krokem a odkazuje na období', () => {
    const wrapper = mount(PriorPeriodStrayHint, { props: { value: stray(1, false) } })
    const box = wrapper.get('[data-test="prior-period-stray"]')
    expect(box.text()).toContain('accounting.closing.prior_stray.explain')
    expect(box.text()).toContain('"start":"2026-01-01"')
    const steps = wrapper.get('[data-test="prior-period-stray-steps"]').findAll('li')
    expect(steps.map(s => s.text().split(' ')[0])).toEqual([
      'accounting.closing.prior_stray.step_unpost',
      'accounting.closing.prior_stray.step_redate',
      'accounting.closing.prior_stray.step_delete',
    ])
    const link = wrapper.get('[data-test="prior-period-stray-periods"]')
    expect(link.text()).toBe('accounting.closing.prior_stray.periods_link')
    expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'accounting-periods', query: { fiscal_year: 2016 } })
  })

  it('prázdné smazatelné období nabídne rovnou smazání', () => {
    const wrapper = mount(PriorPeriodStrayHint, { props: { value: stray(0, true) } })
    expect(wrapper.find('[data-test="prior-period-stray-steps"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('accounting.closing.prior_stray.empty')
    expect(wrapper.get('[data-test="prior-period-stray-periods"]').text()).toContain('accounting.closing.prior_stray.delete_link')
  })
})
