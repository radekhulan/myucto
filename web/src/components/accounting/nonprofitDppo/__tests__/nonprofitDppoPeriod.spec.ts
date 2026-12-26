import { describe, expect, it } from 'vitest'
import type { AccountingPeriod } from '@/api/accounting'
import type { LegalOverview } from '@/api/nonprofitDppoTypes'
import { dayAfter, fallbackPeriod, lastEndedPeriod, periodLocked, usableAsDefault } from '../nonprofitDppoPeriod'

const period = (id: number, starts_on: string, ends_on: string, status = 'open') => ({ id, starts_on, ends_on, status, fiscal_year: Number(ends_on.slice(0, 4)) }) as AccountingPeriod
const y = (year: number, status = 'open') => period(year, `${year}-01-01`, `${year}-12-31`, status)
const overview = (p: AccountingPeriod, latest: object | null, compute = true) => ({ period: p, latest, capabilities: { operations: { compute: { allowed: compute, code: null, message: null } } } }) as unknown as LegalOverview

describe('výchozí období DPPO', () => {
  it('bere poslední ukončené, zapomenutý starší otevřený rok ani založený budoucí ne', () => {
    expect(lastEndedPeriod([y(2027), y(2026), y(2025, 'closed'), y(2023)], '2026-12-24')?.id).toBe(2025)
  })
  it('období končící dneškem ještě běží', () => {
    const list = [y(2026), y(2025)]
    expect(lastEndedPeriod(list, '2026-12-31')?.id).toBe(2025)
    expect(lastEndedPeriod(list, '2027-01-01')?.id).toBe(2026)
  })
  it('hospodářský rok se řídí koncem období', () => {
    const list = [period(2, '2026-04-01', '2027-03-31'), period(1, '2025-04-01', '2026-03-31')]
    expect(lastEndedPeriod(list, '2026-12-24')?.id).toBe(1)
    expect(fallbackPeriod(list, '2026-12-24')?.id).toBe(2)
  })
  it('bez použitelného ukončeného období vybere běžící, ne budoucí; v prvním roce organizace také', () => {
    expect(fallbackPeriod([y(2027), y(2026), y(2025, 'closed')], '2026-12-24')?.id).toBe(2026)
    expect(lastEndedPeriod([y(2026)], '2026-12-24')).toBeUndefined()
    expect(fallbackPeriod([y(2026)], '2026-12-24')?.id).toBe(2026)
  })
  it('bez běžícího období spadne na poslední ukončené, jinak na nejnovější', () => {
    expect(fallbackPeriod([y(2024), y(2023)], '2026-12-24')?.id).toBe(2024)
    expect(fallbackPeriod([y(2028), y(2027)], '2026-12-24')?.id).toBe(2028)
    expect(fallbackPeriod([], '2026-12-24')).toBeUndefined()
  })
  it.each(['closed', 'reviewed', 'approved'])('uzavřené období (%s) jen s potvrzeným profilem', status => {
    expect(usableAsDefault(overview(y(2025, status), null))).toBe(false)
    expect(usableAsDefault(overview(y(2025, status), { id: 1 }))).toBe(true)
    expect(periodLocked(y(2025, status))).toBe(true)
  })
  it.each(['open', 'closing'])('neuzavřené období (%s) i bez profilu', status => {
    expect(usableAsDefault(overview(y(2025, status), null))).toBe(true)
  })
  it('jiný rámec nebo nepodporovaný rok se přeskočí', () => {
    expect(usableAsDefault(overview(y(2025), { id: 1 }, false))).toBe(false)
  })
  it('den po konci období přes přestupný únor i konec roku', () => {
    expect(dayAfter('2024-02-28')).toBe('2024-02-29')
    expect(dayAfter('2025-12-31')).toBe('2026-01-01')
  })
})
