import { describe, expect, it } from 'vitest'
import type { AccountingPeriod } from '@/api/accounting'
import { defaultReportPeriod } from '../accountingPeriod'

const period = (year: number, status: string) =>
  ({ id: year, fiscal_year: year, starts_on: `${year}-01-01`, ends_on: `${year}-12-31`, status }) as AccountingPeriod
const pick = (periods: AccountingPeriod[], today: string) =>
  [defaultReportPeriod(periods, today, 'closing')?.id, defaultReportPeriod(periods, today, 'running')?.id]

describe('defaultReportPeriod', () => {
  const open = [period(2027, 'open'), period(2026, 'open'), period(2025, 'approved')]

  it('v lednu otevře všechny sestavy na neuzavřeném minulém roce', () => {
    expect(pick(open, '2027-01-01')).toEqual([2026, 2026])
    expect(pick(open, '2027-01-31')).toEqual([2026, 2026])
  })

  it('od února drží minulý rok jen podklady k uzávěrce', () => {
    expect(pick(open, '2027-02-01')).toEqual([2026, 2027])
    expect(pick([period(2027, 'open'), period(2026, 'closing')], '2027-06-10')).toEqual([2026, 2027])
  })

  it('po uzavření minulého roku otevře běžící rok hned', () => {
    expect(pick([period(2027, 'open'), period(2026, 'closed')], '2027-01-10')).toEqual([2027, 2027])
  })

  it('bez běžícího období zůstane na posledním ukončeném a zapomenutý starý rok nevybere', () => {
    expect(pick([period(2026, 'open')], '2027-05-01')).toEqual([2026, 2026])
    expect(pick([period(2027, 'open'), period(2026, 'closed'), period(2024, 'open')], '2027-05-01')).toEqual([2027, 2027])
    expect(pick([period(2026, 'closed')], '2027-05-01')).toEqual([2026, 2026])
    expect(pick([], '2027-05-01')).toEqual([undefined, undefined])
  })
})
