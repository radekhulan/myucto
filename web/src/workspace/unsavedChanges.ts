/**
 * Evidence rozepsané práce v jednom dokumentu (hlavní stránka nebo okno pracovní plochy v iframe).
 *
 * Why: zavření záložky, obnova okna nebo vytlačení nejstaršího okna odstraní iframe bez
 * `beforeunload`, takže by se neuložený formulář tiše ztratil. Editor (useUnsavedGuard) a modál
 * s rozepsaným formulářem (Modal `dirty`) se tu přihlásí a správce oken se před zavřením zeptá.
 * Rozsah (`scope`) odlišuje okna, která běží ve stejném dokumentu (okno bez iframe).
 */
interface UnsavedSource {
  dirty: () => boolean
  scope: unknown
}

const sources = new Set<UnsavedSource>()

export function registerUnsavedChanges(dirty: () => boolean, scope: unknown = null): () => void {
  const source: UnsavedSource = { dirty, scope }
  sources.add(source)
  return () => { sources.delete(source) }
}

/** Bez `scope` posoudí celý dokument, jinak jen zdroje daného okna. */
export function hasUnsavedChanges(scope?: unknown): boolean {
  for (const source of sources) {
    if (scope !== undefined && source.scope !== scope) continue
    try {
      if (source.dirty()) return true
    } catch {
      // Rozbitý zdroj nesmí zablokovat zavření okna; neuložené změny hlásí ostatní.
    }
  }
  return false
}

export const UNSAVED_QUERY = 'myucto-window-unsaved-query'
export const UNSAVED_REPLY = 'myucto-window-unsaved'

/**
 * Okno v iframe odpovídá hlavní stránce na dotaz, zda drží neuložené změny. Posluchač běží
 * od startu okna, aby odpověděl i okno, které se teprve načítá (nemá nic rozepsaného).
 */
export function installUnsavedResponder(frameId: string): () => void {
  const receive = (event: MessageEvent<unknown>) => {
    if (event.origin !== window.location.origin || event.source !== window.parent) return
    const data = event.data as Record<string, unknown> | null
    if (!data || typeof data !== 'object' || data.type !== UNSAVED_QUERY || data.id !== frameId) return
    if (!Number.isSafeInteger(data.request)) return
    window.parent.postMessage({ type: UNSAVED_REPLY, id: frameId, request: data.request, dirty: hasUnsavedChanges() }, window.location.origin)
  }
  window.addEventListener('message', receive)
  return () => window.removeEventListener('message', receive)
}
