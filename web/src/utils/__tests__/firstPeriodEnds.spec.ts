import { describe, it, expect } from 'vitest'
import { allowedFirstPeriodEnds } from '@/utils/accountingPeriod'

// Zrcadlo FirstAccountingPeriodBounds::allowedEnds (api/tests/Unit/Accounting/ProlongedFirstPeriodTest.php).
describe('allowedFirstPeriodEnds', () => {
  it('kalendářní rok: prodloužení jen od 1. 10.', () => {
    expect(allowedFirstPeriodEnds('2096-11-10')).toEqual([
      { ends_on: '2096-12-31', fiscal_year: 2096, prolonged: false },
      { ends_on: '2097-12-31', fiscal_year: 2097, prolonged: true },
    ])
    expect(allowedFirstPeriodEnds('2096-10-01').map(e => e.ends_on)).toEqual(['2096-12-31', '2097-12-31'])
    expect(allowedFirstPeriodEnds('2096-09-30').map(e => e.ends_on)).toEqual(['2096-12-31'])
  })

  it('hospodářský rok od července: prodloužení od 1. 4.', () => {
    expect(allowedFirstPeriodEnds('2096-04-01', 7)).toEqual([
      { ends_on: '2096-06-30', fiscal_year: 2095, prolonged: false },
      { ends_on: '2097-06-30', fiscal_year: 2096, prolonged: true },
    ])
    expect(allowedFirstPeriodEnds('2096-03-31', 7).map(e => e.ends_on)).toEqual(['2096-06-30'])
    expect(allowedFirstPeriodEnds('2096-08-15', 7).map(e => e.ends_on)).toEqual(['2097-06-30'])
  })

  it('hospodářský rok od února: okno přes přelom roku', () => {
    expect(allowedFirstPeriodEnds('2096-01-15', 2).map(e => e.ends_on)).toEqual(['2096-01-31', '2097-01-31'])
    expect(allowedFirstPeriodEnds('2095-11-01', 2).map(e => e.ends_on)).toEqual(['2096-01-31', '2097-01-31'])
    expect(allowedFirstPeriodEnds('2095-10-31', 2).map(e => e.ends_on)).toEqual(['2096-01-31'])
  })

  it('neplatné datum nic nenabídne', () => {
    expect(allowedFirstPeriodEnds('')).toEqual([])
  })
})
