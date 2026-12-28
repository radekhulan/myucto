import { describe, expect, it } from 'vitest'
import type { AccountingPeriod } from '@/api/accounting'
import { adjacentFiscalPeriod, changedPeriodEnds, compareFiscalPeriods, fiscalPeriodLabel, fiscalPeriodYear } from '@/utils/accountingPeriod'

const periods = [2025, 2026, 20262, 2027].map(fiscal_year => ({ fiscal_year }) as AccountingPeriod)

describe('označení účetního období', () => {
  it('druhé období téhož roku se ukazuje jako 2026/2 a v čase leží mezi 2026 a 2027', () => {
    expect([2026, 20262, '20263', null, undefined, ''].map(fiscalPeriodLabel)).toEqual(['2026', '2026/2', '2026/3', '', '', ''])
    expect([2026, 20262].map(fiscalPeriodYear)).toEqual([2026, 2026])
    expect([2027, 20262, 2025, 20263, 2026].sort(compareFiscalPeriods)).toEqual([2025, 2026, 20262, 20263, 2027])
  })

  it('sousední období bere ze seznamu, bez něj sousední rok', () => {
    expect([2025, 2026, 20262, 2027].map(key => adjacentFiscalPeriod(periods, key, 1))).toEqual([2026, 20262, 2027, 2028])
    expect([2025, 2026, 20262, 2027].map(key => adjacentFiscalPeriod(periods, key, -1))).toEqual([2024, 2025, 2026, 20262])
    expect(adjacentFiscalPeriod([], 20262, 1)).toBe(2027)
  })
})

describe('konce období před změnou účetního roku', () => {
  it('nabídne poslední dny měsíců do 23 měsíců kromě řádného konce', () => {
    const ends = changedPeriodEnds('2027-01-01')
    expect(ends).toHaveLength(22)
    expect(ends[1]).toEqual({ ends_on: '2027-02-28', months: 2, next_starts_on: '2027-03-01', next_ends_on: '2028-02-29' })
    expect(ends.some(e => e.ends_on === '2027-12-31')).toBe(false)
    expect(ends.at(-1)).toEqual({ ends_on: '2028-11-30', months: 23, next_starts_on: '2028-12-01', next_ends_on: '2029-11-30' })
    expect(changedPeriodEnds('')).toEqual([])
  })
})
