import type { AccountingPeriod } from '@/api/accounting'
import type { LegalOverview } from '@/api/nonprofitDppoTypes'

/** Právní profil i posouzení jde měnit jen v otevřeném nebo uzavíraném období. */
export function periodLocked(period: Pick<AccountingPeriod, 'status'>): boolean {
  return !['open', 'closing'].includes(period.status)
}

/** Den po konci období, ve kterém začíná bezprostředně následující období (i zkrácené). */
export function dayAfter(iso: string): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + 1)
  return date.toISOString().slice(0, 10)
}

const newest = (periods: AccountingPeriod[]) => [...periods].sort((a, b) => b.starts_on.localeCompare(a.starts_on))[0]

/** Poslední ukončené období. Starší zapomenuté otevřené období se tak nevybere nikdy. */
export function lastEndedPeriod(periods: AccountingPeriod[], today: string): AccountingPeriod | undefined {
  return newest(periods.filter(period => period.ends_on < today))
}

/** Období pro případ, že poslední ukončené nejde použít: běžící, jinak poslední ukončené, jinak nejnovější. */
export function fallbackPeriod(periods: AccountingPeriod[], today: string): AccountingPeriod | undefined {
  return newest(periods.filter(period => period.starts_on <= today && period.ends_on >= today)) ?? lastEndedPeriod(periods, today) ?? newest(periods)
}

/**
 * Smí se poslední ukončené období otevřít samo? Uzavřené jen s potvrzeným profilem (bez něj v něm nejde nic udělat),
 * období s jiným rámcem nebo mimo podporovaná pravidla nikdy.
 */
export function usableAsDefault(overview: LegalOverview): boolean {
  if (overview.capabilities.operations?.compute?.allowed === false) return false
  return !periodLocked(overview.period) || overview.latest !== null
}
