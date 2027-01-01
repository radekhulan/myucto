import { describe, expect, it } from 'vitest'
import type { AccountingPeriod } from '@/api/accounting'
import { defaultReportPeriod, missingRunningPeriod, periodOptionLabel, previousMonthEnd } from '../accountingPeriod'

const period = (year: number, status: string) =>
  ({ id: year, fiscal_year: year, starts_on: `${year}-01-01`, ends_on: `${year}-12-31`, status }) as AccountingPeriod
const pick = (periods: AccountingPeriod[], today: string) =>
  (['running', 'closing', 'corrections'] as const).map(purpose => defaultReportPeriod(periods, today, purpose)?.id)

describe('defaultReportPeriod', () => {
  const open = [period(2027, 'open'), period(2026, 'open'), period(2025, 'approved')]

  it('sestavu otevře na běžícím roce, i když minulý rok není uzavřený', () => {
    expect(pick(open, '2027-01-01')).toEqual([2027, 2026, 2026])
    expect(pick(open, '2027-06-10')).toEqual([2027, 2026, 2027])
  })

  it('po uzavření minulého roku otevře běžící rok všude', () => {
    expect(pick([period(2027, 'open'), period(2026, 'closed')], '2027-01-10')).toEqual([2027, 2027, 2027])
  })

  it('bez běžícího období zůstane na posledním ukončeném', () => {
    expect(pick([period(2026, 'open')], '2027-05-01')).toEqual([2026, 2026, 2026])
    expect(pick([period(2026, 'closed'), period(2024, 'open')], '2027-05-01')).toEqual([2026, 2026, 2026])
    expect(pick([], '2027-05-01')).toEqual([undefined, undefined, undefined])
  })
})

const range = (starts_on: string, ends_on: string, fiscal_year = Number(starts_on.slice(0, 4))) => ({ fiscal_year, starts_on, ends_on })

describe('periodOptionLabel', () => {
  it('kalendářní rok ukáže číslem, ostatní období i s měsíci', () => {
    expect(periodOptionLabel(range('2026-01-01', '2026-12-31'))).toBe('2026')
    expect(periodOptionLabel(range('2026-09-01', '2027-08-31'))).toBe('2026/2027 (9/2026 - 8/2027)')
    expect(periodOptionLabel(range('2026-03-01', '2026-12-31'))).toBe('2026 (3/2026 - 12/2026)')
    expect(periodOptionLabel(range('2026-07-01', '2027-06-30', 20262))).toBe('2026/2 (7/2026 - 6/2027)')
  })
})

describe('missingRunningPeriod', () => {
  const last = (starts_on: string, ends_on: string) => [{ ...range(starts_on, ends_on), id: 1, status: 'open' } as AccountingPeriod]
  it('navrhne rok navazující na poslední období, jen když do něj patří dnešek', () => {
    expect(missingRunningPeriod(last('2026-01-01', '2026-12-31'), '2027-01-01')).toEqual(range('2027-01-01', '2027-12-31'))
    expect(missingRunningPeriod(last('2026-03-01', '2027-02-28'), '2027-03-05')).toEqual(range('2027-03-01', '2028-02-29'))
    expect(missingRunningPeriod(last('2026-09-01', '2027-08-31'), '2027-01-01')).toBeUndefined()
    expect(missingRunningPeriod(last('2026-01-01', '2026-12-31'), '2029-06-01')).toBeUndefined()
    expect(missingRunningPeriod([], '2027-01-01')).toBeUndefined()
  })
})

describe('previousMonthEnd', () => {
  it('vrátí konec minulého měsíce i přes přelom roku', () => {
    expect(['2027-01-01', '2028-03-31', '2026-07-15'].map(previousMonthEnd)).toEqual(['2026-12-31', '2028-02-29', '2026-06-30'])
  })
})
