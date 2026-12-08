/**
 * Sdílené zázemí oken pracovní plochy.
 *
 * Každé okno pracovní plochy je celá aplikace v iframe a při startu by znovu
 * načetlo uživatele, relaci, preference, filtry, oblíbené, verzi a počítadla.
 * Hlavní stránka (shell) tyto odpovědi už má, zapamatuje si je a předá je
 * novému oknu v úvodní zprávě protokolu rámců (`frameSurface.ts`). Okno každou
 * předanou odpověď použije jen jednou, místo prvního stejného GET. Když
 * protokol nic nedodá (stará nebo prošlá data, jiná firma), okno se zeptá API
 * samo jako dřív.
 */

/** Jak dlouho smí okno převzít odpověď hlavní stránky. */
export const SHARED_SEED_TTL_MS: Readonly<Record<string, number>> = {
  '/auth/setup-status': 120_000,
  '/auth/domain-context': 120_000,
  '/auth/me': 120_000,
  '/auth/session/status': 15_000,
  '/user/preferences': 300_000,
  '/user/filters': 300_000,
  '/user/favorites': 300_000,
  '/version': 300_000,
  '/settings/signing': 300_000,
  '/automation/counts': 120_000,
  '/purchase-invoice-approvals/count': 120_000,
}

interface SharedEntry {
  data: unknown
  supplierId: number
  at: number
}

const recorded = new Map<string, SharedEntry>()
const seeded = new Map<string, unknown>()

export function isSharedSeedUrl(url: string | undefined): url is string {
  return url !== undefined && Object.hasOwn(SHARED_SEED_TTL_MS, url)
}

/** Hlavní stránka si zapamatuje odpověď sdíleného GET bez parametrů. */
export function recordSharedResponse(url: string | undefined, supplierId: number, data: unknown, now = Date.now()): void {
  if (!isSharedSeedUrl(url) || data === undefined) return
  recorded.set(url, { data, supplierId, at: now })
}

/** Zápis do agendy zneplatní zapamatované odpovědi téže agendy (`/user/...`, `/auth/...`). */
export function forgetSharedResource(resource: string): void {
  for (const url of [...recorded.keys()]) {
    if (url.split('/')[1] === resource) recorded.delete(url)
  }
}

export function forgetSharedResponses(): void {
  recorded.clear()
}

/** Zázemí pro nové okno dané firmy; jen čerstvé odpovědi téže firmy. */
export function sharedSeedFor(supplierId: number, now = Date.now()): Record<string, unknown> | undefined {
  if (!Number.isSafeInteger(supplierId) || supplierId <= 0) return undefined
  const seed: Record<string, unknown> = {}
  for (const [url, entry] of recorded) {
    if (entry.supplierId !== supplierId || now - entry.at > SHARED_SEED_TTL_MS[url]!) continue
    seed[url] = entry.data
  }
  return Object.keys(seed).length ? seed : undefined
}

/** Okno převezme zázemí z úvodní zprávy; neznámé adresy ignoruje. */
export function primeSharedSeed(seed: unknown): void {
  seeded.clear()
  if (!seed || typeof seed !== 'object' || Array.isArray(seed)) return
  for (const [url, data] of Object.entries(seed as Record<string, unknown>)) {
    if (isSharedSeedUrl(url) && data !== undefined && data !== null) seeded.set(url, data)
  }
}

/** Jednorázově vydá předanou odpověď; další stejný GET jde na API. */
export function takeSharedSeed(url: string | undefined): { data: unknown } | null {
  if (!isSharedSeedUrl(url) || !seeded.has(url)) return null
  const data = seeded.get(url)
  seeded.delete(url)
  return { data }
}
