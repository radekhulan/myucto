import type { AccountingPeriod } from '@/api/accounting'

/** Kalendářní rok z označení období. Druhé a další období téhož roku nese kód `rok * 10 + pořadí` (20262). */
export function fiscalPeriodYear(key: number): number {
  return key > 9999 ? Math.floor(key / 10) : key
}

/** Označení období pro uživatele: 2026, druhé období téhož roku 2026/2. */
export function fiscalPeriodLabel(key: number | string | null | undefined): string {
  if (key === null || key === undefined || key === '') return ''
  const value = Number(key)
  return value > 9999 ? `${Math.floor(value / 10)}/${value % 10}` : String(key)
}

/** Kryje se období s kalendářním rokem? Hospodářský rok ani zkrácené období ne. */
export function isCalendarPeriod(period: Pick<AccountingPeriod, 'starts_on' | 'ends_on'>): boolean {
  return period.starts_on.slice(4) === '-01-01' && period.ends_on === `${period.starts_on.slice(0, 4)}-12-31`
}

/** Období do výběru: 2026, hospodářský rok 2026/2027 (9/2026 - 8/2027), protože samotné 2026 zasahuje do dalšího roku. */
export function periodOptionLabel(period: Pick<AccountingPeriod, 'fiscal_year' | 'starts_on' | 'ends_on'>): string {
  if (isCalendarPeriod(period)) return fiscalPeriodLabel(period.fiscal_year)
  const month = (iso: string) => `${Number(iso.slice(5, 7))}/${iso.slice(0, 4)}`
  const [from, to] = [period.starts_on.slice(0, 4), period.ends_on.slice(0, 4)]
  const label = period.fiscal_year > 9999 || from === to ? fiscalPeriodLabel(period.fiscal_year) : `${from}/${to}`
  return `${label} (${month(period.starts_on)} - ${month(period.ends_on)})`
}

/** Pořadí označení v čase: 20262 patří mezi 2026 a 2027. */
export function compareFiscalPeriods(a: number, b: number): number {
  return (a > 9999 ? a : a * 10) - (b > 9999 ? b : b * 10)
}

/** Označení období, které v čase následuje (1) nebo předchází (-1); bez založeného období sousední rok. */
export function adjacentFiscalPeriod(periods: readonly AccountingPeriod[], key: number, step: 1 | -1): number {
  const keys = periods.map(p => p.fiscal_year).filter(k => compareFiscalPeriods(k, key) * step > 0)
    .sort((a, b) => compareFiscalPeriods(a, b) * step)
  return keys[0] ?? fiscalPeriodYear(key) + step
}

export function findAccountingPeriod(
  periods: readonly AccountingPeriod[],
  periodId: number | '',
): AccountingPeriod | undefined {
  if (periodId === '') return undefined
  return periods.find(period => period.id === Number(periodId))
}

const newest = (periods: readonly AccountingPeriod[]) => [...periods].sort((a, b) => b.starts_on.localeCompare(a.starts_on))[0]

/** Období, do kterého den spadá. */
export function runningPeriod(periods: readonly AccountingPeriod[], today: string): AccountingPeriod | undefined {
  return newest(periods.filter(period => period.starts_on <= today && period.ends_on >= today))
}

/** Poslední ukončené období. Starší zapomenuté otevřené období se tak nevybere nikdy. */
export function lastEndedPeriod(periods: readonly AccountingPeriod[], today: string): AccountingPeriod | undefined {
  return newest(periods.filter(period => period.ends_on < today))
}

/** Období pro případ, že poslední ukončené nejde použít: běžící, jinak poslední ukončené, jinak nejnovější. */
export function fallbackPeriod(periods: readonly AccountingPeriod[], today: string): AccountingPeriod | undefined {
  return runningPeriod(periods, today) ?? lastEndedPeriod(periods, today) ?? newest(periods)
}

/** Poslední den měsíce před dneškem. */
export function previousMonthEnd(today: string): string {
  const date = new Date(`${today.slice(0, 7)}-01T00:00:00Z`)
  date.setUTCDate(0)
  return date.toISOString().slice(0, 10)
}

/** `running` = sestava, `closing` = práce na uzávěrce, `corrections` = hromadné opravy dokladů. */
export type ReportPurpose = 'closing' | 'running' | 'corrections'

/** Kolik dní po konci roku se hromadné opravy dokladů otevírají ještě na něm. */
const CORRECTIONS_GRACE_DAYS = 31

/** Období navazující na poslední založené, pokud do něj spadá dnešek a ještě není založené. */
export function missingRunningPeriod(periods: readonly AccountingPeriod[], today: string): { fiscal_year: number; starts_on: string; ends_on: string } | undefined {
  const last = newest(periods)
  if (!last || last.ends_on >= today) return undefined
  const start = new Date(`${last.ends_on}T00:00:00Z`)
  start.setUTCDate(start.getUTCDate() + 1)
  const end = new Date(start)
  end.setUTCFullYear(end.getUTCFullYear() + 1)
  end.setUTCDate(end.getUTCDate() - 1)
  const next = { fiscal_year: start.getUTCFullYear(), starts_on: start.toISOString().slice(0, 10), ends_on: end.toISOString().slice(0, 10) }
  return next.ends_on >= today ? next : undefined
}

/**
 * Období, na kterém se stránka otevře. Sestava vždy na běžícím období bez ohledu na uzávěrku minulého
 * (ta může přijít až za půl roku). Práce na uzávěrce na posledním ukončeném, dokud není uzavřené,
 * hromadné opravy dokladů na něm jen první měsíc.
 */
export function defaultReportPeriod(periods: readonly AccountingPeriod[], today: string, purpose: ReportPurpose): AccountingPeriod | undefined {
  const ended = lastEndedPeriod(periods, today)
  if (purpose !== 'running' && ended && (ended.status === 'open' || ended.status === 'closing')) {
    const days = (Date.parse(today) - Date.parse(ended.ends_on)) / 86_400_000
    if (purpose === 'closing' || days <= CORRECTIONS_GRACE_DAYS) return ended
  }
  return fallbackPeriod(periods, today)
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

export interface ChangedPeriodEnd {
  ends_on: string
  /** Délka období před změnou v měsících. */
  months: number
  next_starts_on: string
  next_ends_on: string
}

/**
 * Možné konce období před změnou účetního roku: poslední dny měsíců do 23 měsíců od začátku kromě těch, po kterých by
 * účetní rok začínal stejným měsícem jako dosud. O platnosti rozhoduje server (AccountingYearChange).
 */
export function changedPeriodEnds(startsOn: string): ChangedPeriodEnd[] {
  const m = /^(\d{4})-(\d{2})-\d{2}$/.exec(startsOn)
  if (!m) return []
  const [year, month] = [Number(m[1]), Number(m[2]) - 1]
  return Array.from({ length: 23 }, (_, i) => i + 1).filter(months => months !== 12).map(months => ({
    ends_on: isoDay(year, month + months, 0),
    months,
    next_starts_on: isoDay(year, month + months, 1),
    next_ends_on: isoDay(year + 1, month + months, 0),
  }))
}

/**
 * Hranice účetního roku, do kterého den spadá: výchozí rozsah filtrů a sestav.
 *
 * Rozhoduje založené období, bez něj měsíc začátku účetního roku firmy. Období končící 31. 12. je kalendářní
 * režim (i zkrácené nebo prodloužené první období) a rozsahem zůstává kalendářní rok. Výjimkou je přechodné
 * období, kterým se firma vrátila z hospodářského roku: v jeho kalendářním roce končí i období předchozí.
 */
export function accountingYearRange(
  periods: readonly AccountingPeriod[],
  fiscalStartMonth: number,
  today: string,
): { from: string; to: string } {
  const year = today.slice(0, 4)
  const calendar = { from: `${year}-01-01`, to: `${year}-12-31` }
  const running = runningPeriod(periods, today)
  if (running) {
    const isCalendar = running.ends_on.endsWith('-12-31')
      && !periods.some(p => p.ends_on < running.starts_on && p.ends_on >= calendar.from)
    return isCalendar ? calendar : { from: running.starts_on, to: running.ends_on }
  }
  const regular = allowedFirstPeriodEnds(today, fiscalStartMonth, 0)[0]
  if (!regular || !(fiscalStartMonth > 1 && fiscalStartMonth <= 12)) return calendar
  return { from: `${regular.fiscal_year}-${String(fiscalStartMonth).padStart(2, '0')}-01`, to: regular.ends_on }
}
