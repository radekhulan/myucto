import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('vue-router', () => ({
  RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' },
}))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string | null) => value ?? '' }))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key }),
}))

import StatementChecksNote from '../StatementChecksNote.vue'

const format = (value: number) => String(value)

describe('StatementChecksNote', () => {
  it('ukáže pozdější zápisy a nabídne výkaz ke konci období', async () => {
    const wrapper = mount(StatementChecksNote, {
      props: {
        checks: {
          profit_matches: true,
          unmapped_accounts: [],
          later_entries: { entries: 1, profit_entries: 1, last_date: '2099-12-31', profit_effect: 123456, period_ends_on: '2099-12-31' },
        },
        asOf: '2099-12-07', periodId: 6, statementType: 'income_statement', format,
      },
    })

    const note = wrapper.get('[data-test="statement-later-entries"]')
    expect(note.text()).toContain('"effect":"123456"')
    expect(wrapper.find('[data-test="statement-unmapped"]').exists()).toBe(false)
    await wrapper.get('[data-test="statement-later-entries-show"]').trigger('click')
    expect(wrapper.emitted('show-period-end')).toEqual([['2099-12-31']])
  })

  it('vypíše účty mimo výkaz a nesouhlas VH s odkazem na zařazení účtů', () => {
    const wrapper = mount(StatementChecksNote, {
      props: {
        checks: {
          profit_matches: false,
          unmapped_accounts: [{ account_id: 11, account_code: '662.200', name: 'Úroky ze zápůjčky B', balance: -700 }],
          later_entries: null,
        },
        asOf: '2099-12-31', periodId: 6, statementType: 'income_statement', format,
      },
    })

    expect(wrapper.find('[data-test="statement-later-entries"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="statement-unmapped"]').text()).toContain('662.200')
    expect(wrapper.find('[data-test="statement-profit-mismatch"]').exists()).toBe(true)
    const link = JSON.parse(wrapper.get('[data-test="statement-unmapped-fix"]').attributes('data-to') ?? '{}')
    expect(link).toEqual({ name: 'accounting-statement-mapping', query: { period_id: '6', statement_type: 'income_statement' } })
  })

  it('bez nálezu nic neukazuje', () => {
    const wrapper = mount(StatementChecksNote, {
      props: { checks: { profit_matches: true, unmapped_accounts: [], later_entries: null }, asOf: '2099-12-31', periodId: 6, statementType: 'balance_sheet', format },
    })
    expect(wrapper.html()).not.toContain('data-test')
  })
})
