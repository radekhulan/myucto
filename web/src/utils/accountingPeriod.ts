import type { AccountingPeriod } from '@/api/accounting'

export function findAccountingPeriod(
  periods: readonly AccountingPeriod[],
  periodId: number | '',
): AccountingPeriod | undefined {
  if (periodId === '') return undefined
  return periods.find(period => period.id === Number(periodId))
}

export function calendarYearRange(date: string | null | undefined): { from?: string; to?: string } {
  const year = date?.match(/^(\d{4})-/)?.[1]
  return year ? { from: `${year}-01-01`, to: `${year}-12-31` } : {}
}

export function allAccountingPeriodsRange(
  periods: readonly AccountingPeriod[],
): { from?: string; to?: string } {
  if (periods.length === 0) return {}
  return {
    from: periods.reduce((min, period) => period.starts_on < min ? period.starts_on : min, periods[0]!.starts_on),
    to: periods.reduce((max, period) => period.ends_on > max ? period.ends_on : max, periods[0]!.ends_on),
  }
}

/** Třída odznaku stavu účetního období (seznam období i uzávěrka). */
export function accountingPeriodStatusClass(status: string): string {
  if (status === 'open') return 'bg-success-50 text-success-600'
  if (status === 'closing') return 'bg-warning-50 text-warning-600'
  if (status === 'reviewed') return 'bg-primary-50 text-primary-700'
  if (status === 'approved') return 'bg-purple-50 text-purple-700'
  return 'bg-neutral-100 text-neutral-500'
}

export interface FirstPeriodEnd {
  ends_on: string
  /** Label období s tímto koncem (rok konce). */
  fiscal_year: number
  prolonged: boolean
}

export interface FirstPeriodBoundsOptions {
  fiscal_start_month: number
  prolong_last_months: number
  ends: FirstPeriodEnd[]
}

function isoDay(y: number, monthIndex: number, day: number): string {
  return new Date(Date.UTC(y, monthIndex, day)).toISOString().slice(0, 10)
}

/**
 * Povolené konce prvního účetního období pro daný začátek (§ 3 odst. 2 ZoÚ): řádný konec
 * účetního roku začátku a, leží-li začátek v posledních `prolongLastMonths` měsících roku,
 * i konec následujícího roku (prodloužené první období). Zrcadlí serverové
 * FirstAccountingPeriodBounds::allowedEnds, aby formulář nabídl konce i pro nově zadaný
 * začátek; o platnosti rozhoduje server.
 */
export function allowedFirstPeriodEnds(startsOn: string, fiscalStartMonth = 1, prolongLastMonths = 3): FirstPeriodEnd[] {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(startsOn)
  if (!m) return []
  const startMonth = fiscalStartMonth >= 1 && fiscalStartMonth <= 12 ? fiscalStartMonth : 1
  const year = Number(m[1])
  const label = startMonth > 1 && Number(m[2]) < startMonth ? year - 1 : year
  const endOf = (fy: number) => isoDay(fy + 1, startMonth - 1, 0)
  const ends: FirstPeriodEnd[] = [{ ends_on: endOf(label), fiscal_year: label, prolonged: false }]
  if (startsOn >= isoDay(label + 1, startMonth - 1 - prolongLastMonths, 1)) {
    ends.push({ ends_on: endOf(label + 1), fiscal_year: label + 1, prolonged: true })
  }
  return ends
}
