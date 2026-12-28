import { describe, expect, it } from 'vitest'
import type { AccountingPeriod } from '@/api/accounting'
import { accountingYearRange } from '../accountingPeriod'

const period = (starts_on: string, ends_on: string) => ({ starts_on, ends_on }) as AccountingPeriod
const calendar2026 = { from: '2026-01-01', to: '2026-12-31' }

describe('accountingYearRange', () => {
  it('kalendářní rok zůstává kalendářním, i zkrácené a prodloužené první období', () => {
    expect(accountingYearRange([], 1, '2026-03-15')).toEqual(calendar2026)
    expect(accountingYearRange([period('2026-01-01', '2026-12-31')], 1, '2026-03-15')).toEqual(calendar2026)
    expect(accountingYearRange([period('2026-05-10', '2026-12-31')], 1, '2026-06-15')).toEqual(calendar2026)
    expect(accountingYearRange([period('2025-11-10', '2026-12-31')], 1, '2026-06-15')).toEqual(calendar2026)
    // Nový rok ještě nemá založené období.
    expect(accountingYearRange([period('2025-01-01', '2025-12-31')], 1, '2026-01-02')).toEqual(calendar2026)
  })

  it('hospodářský rok má hranice období, na přelomu přejde na další', () => {
    const list = [period('2026-07-01', '2027-06-30'), period('2025-07-01', '2026-06-30')]
    expect(accountingYearRange(list, 7, '2026-06-30')).toEqual({ from: '2025-07-01', to: '2026-06-30' })
    expect(accountingYearRange(list, 7, '2026-07-01')).toEqual({ from: '2026-07-01', to: '2027-06-30' })
  })

  it('bez založeného období počítá z měsíce začátku účetního roku', () => {
    expect(accountingYearRange([], 7, '2026-06-30')).toEqual({ from: '2025-07-01', to: '2026-06-30' })
    expect(accountingYearRange([], 7, '2026-07-01')).toEqual({ from: '2026-07-01', to: '2027-06-30' })
    expect(accountingYearRange([], 3, '2027-12-31')).toEqual({ from: '2027-03-01', to: '2028-02-29' })
  })

  it('přechodná období drží skutečné hranice v obou směrech', () => {
    const toFiscal = [period('2026-01-01', '2026-06-30'), period('2025-01-01', '2025-12-31')]
    expect(accountingYearRange(toFiscal, 7, '2026-03-15')).toEqual({ from: '2026-01-01', to: '2026-06-30' })
    const toCalendar = [period('2026-07-01', '2026-12-31'), period('2025-07-01', '2026-06-30')]
    expect(accountingYearRange(toCalendar, 1, '2026-09-15')).toEqual({ from: '2026-07-01', to: '2026-12-31' })
  })
})
