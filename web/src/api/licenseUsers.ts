import type { LicenseStatus, SubscriptionInfo } from './license'

/** Výchozí cílový počet uživatelů: na stropu o jednoho víc, při přečerpání skutečný počet. */
export function nextUserCount(status: Pick<LicenseStatus, 'users_active' | 'users_licensed'>): number {
  const { users_active: active, users_licensed: licensed } = status
  if (licensed <= 0 || active > licensed) return Math.max(active, 1)
  return licensed + 1
}

/**
 * Odpověď na nákup nese jen stav licence. Údaje o provozu a firmě doplňuje až
 * načtení stavu, a bez nich by obrazovka po zaplacení schovala své oddíly.
 */
export function mergeLicenseStatus(previous: LicenseStatus | null, next: LicenseStatus): LicenseStatus {
  if (!previous || previous.instance_id !== next.instance_id) return next
  const { instance, company, development } = previous
  return { ...(instance ? { instance } : {}), ...(company ? { company } : {}), ...(development === undefined ? {} : { development }), ...next }
}

/** Běžící předplatné bez uložené karty: zadá se při platbě změny a uloží se. */
export function needsNewCard(subscription: SubscriptionInfo | null | undefined): boolean {
  return subscription?.state === 'active' && subscription.comped !== true && subscription.card_on_file === false
}
