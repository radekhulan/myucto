import { i18n } from '@/i18n'
import { useToast } from '@/composables/useToast'
import { setRateLimitMessage } from '@/api/client'

/** Víc odmítnutých požadavků naráz ukáže jeden toast. */
const TOAST_THROTTLE_MS = 10_000

let lastToastAt = 0
let listener: (() => void) | null = null

/**
 * Hláška při 429 (`rate_limited`). API klient na i18n nesahá, proto text
 * i toast dodává aplikace (hlavní stránka i každé okno pracovní plochy).
 */
export function installRateLimitNotice(): void {
  if (listener) return
  setRateLimitMessage(() => i18n.global.t('common.rate_limited'))
  listener = () => {
    const now = Date.now()
    if (now - lastToastAt < TOAST_THROTTLE_MS) return
    lastToastAt = now
    useToast().warning(i18n.global.t('common.rate_limited'))
  }
  window.addEventListener('myucto:rate-limited', listener)
}

export function uninstallRateLimitNotice(): void {
  if (listener) window.removeEventListener('myucto:rate-limited', listener)
  listener = null
  lastToastAt = 0
}
