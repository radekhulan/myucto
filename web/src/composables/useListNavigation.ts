import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, watch } from 'vue'
import { useRouter, type RouteLocationRaw, type Router } from 'vue-router'
import { usePaneActivity } from '@/workspace/paneActivity'
import { internalRouteFromElement } from '@/workspace/panelLinks'

/**
 * Listování doklady z detailu (předchozí / další) v pořadí seznamu, ze kterého
 * uživatel přišel.
 *
 * Seznam při otevření detailu uloží do sessionStorage kontext: ID řádků v pořadí,
 * jak je zobrazuje, parametry dotazu (filtry, hledání, řazení) a kolik stránek už
 * načetl. sessionStorage sdílí hlavní okno i okna pracovní plochy (včetně iframe),
 * takže kontext najde i detail otevřený v jiném panelu. Detail ukáže šipky jen
 * tehdy, když ho seznam „označil“ (`openedId`) nebo když na něj už dřív listoval
 * (`currentId`, např. po obnovení stránky). Přímý odkaz kontext nemá a šipky
 * se neukážou.
 *
 * Na hranici načtených dat se další dávka načte stejným API se stejnými
 * parametry (`fetchPage`), celý seznam se nikdy nestahuje.
 *
 * Okno pracovní plochy zachytává kliknutí na odkazy a řádky s `data-workspace-route`
 * už ve fázi capture na dokumentu a naviguje samo, takže vlastní @click řádku se
 * nespustí. Seznam s `detailRoutes` proto otevření detailu pozná ještě před ním
 * (posluchač na window ve fázi capture) a navíc z navigace routeru.
 *
 * Odchod z detailu na adresu seznamu (odkaz Zpět na seznam, zpět v historii) označí
 * kontext `returning`; seznam si pak přes `takeReturnTarget()` dohledá a ukáže
 * doklad, na kterém uživatel skončil.
 */

export interface ListNavSnapshot {
  ids: number[]
  /** Poslední načtená stránka; seznam načítá stránky 1…page za sebou. */
  page: number
  pages: number
  params: Record<string, unknown>
}

export interface ListNavContext {
  ids: number[]
  firstPage: number
  lastPage: number
  pages: number
  params: Record<string, unknown>
  listPath: string
  scope: string
  openedId: number | null
  currentId: number | null
  /** Detail odchází zpět na `listPath`; seznam má ukázat řádek `currentId`. */
  returning?: boolean
}

export interface ListNavPage {
  ids: number[]
  pages: number
}

const STORAGE_PREFIX = 'myinvoice.list-nav.'
const DIALOG_SELECTOR = '[role="dialog"], [aria-modal="true"]'

export const LIST_NAV_KEYS = { previous: '[', next: ']' } as const

function storageKey(kind: string): string {
  return `${STORAGE_PREFIX}${kind}`
}

export function readListNavContext(kind: string): ListNavContext | null {
  try {
    const raw = sessionStorage.getItem(storageKey(kind))
    if (!raw) return null
    const parsed = JSON.parse(raw) as ListNavContext
    if (!parsed || !Array.isArray(parsed.ids)) return null
    return parsed
  } catch {
    return null
  }
}

export function writeListNavContext(kind: string, context: ListNavContext): void {
  try { sessionStorage.setItem(storageKey(kind), JSON.stringify(context)) } catch {}
}

function normalizeScope(scope: unknown): string {
  return scope === null || scope === undefined ? '' : String(scope)
}

export interface ListNavReturnTarget {
  id: number
  /** Pozice dokladu v pořadí seznamu. */
  index: number
  /** Poslední načtená stránka seznamu (včetně dočtených šipkami). */
  pages: number
}

export interface ListNavSourceOptions {
  /**
   * Jména rout detailu (a editoru) dokladu s parametrem `id`. Navigaci na ně ze
   * seznamu (klik na řádek nebo odkaz, i když ho zachytí okno pracovní plochy)
   * seznam označí sám, bez spoléhání na vlastní @click řádku.
   */
  detailRoutes?: readonly string[]
}

/**
 * Strana seznamu: `markOpen(id)` zavolej při otevření detailu z řádku.
 */
export function useListNavigationSource(
  kind: string,
  snapshot: () => ListNavSnapshot,
  listPath: () => string,
  scope: () => unknown = () => '',
  options: ListNavSourceOptions = {},
) {
  const router: Router | undefined = options.detailRoutes?.length ? useRouter() : undefined

  function markOpen(id: number): void {
    const current = snapshot()
    if (!current.ids.includes(id)) return
    writeListNavContext(kind, {
      ids: [...current.ids],
      firstPage: 1,
      lastPage: Math.max(1, current.page),
      pages: Math.max(1, current.pages),
      params: JSON.parse(JSON.stringify(current.params ?? {})),
      listPath: listPath(),
      scope: normalizeScope(scope()),
      openedId: id,
      currentId: null,
    })
  }

  function detailIdOf(to: RouteLocationRaw): number | null {
    const names = options.detailRoutes
    if (!router || !names?.length) return null
    try {
      const resolved = router.resolve(to)
      if (typeof resolved.name !== 'string' || !names.includes(resolved.name)) return null
      const id = Number(resolved.params.id)
      return Number.isInteger(id) && id > 0 ? id : null
    } catch {
      return null
    }
  }

  function markRoute(to: RouteLocationRaw): void {
    const id = detailIdOf(to)
    if (id !== null) markOpen(id)
  }

  /**
   * Kam se má seznam po návratu z detailu posunout: doklad, na kterém uživatel skončil,
   * jeho pozice v pořadí seznamu (pro případ, že doklad mezitím z filtru vypadl, např.
   * koncept po přijetí) a kolik stránek měl uživatel načteno. Vrací jen jednou a jen
   * pro stejnou firmu; jinak null.
   */
  function takeReturnTarget(): ListNavReturnTarget | null {
    const stored = readListNavContext(kind)
    if (!stored?.returning) return null
    stored.returning = false
    writeListNavContext(kind, stored)
    if (stored.scope !== normalizeScope(scope())) return null
    const id = stored.currentId ?? stored.openedId
    if (id === null) return null
    // Kontext mohl začít až na pozdější stránce (listování zpět); index je od jeho začátku.
    return { id, index: Math.max(0, stored.ids.indexOf(id)), pages: Math.max(1, stored.lastPage) }
  }

  if (options.detailRoutes?.length) {
    const onClick = (event: MouseEvent) => {
      if (event.button !== 0 && event.button !== 1) return
      if (!(event.target instanceof Element)) return
      const to = internalRouteFromElement(event.target)
      if (to) markRoute(to)
    }
    let listening = false
    let removeGuard: (() => void) | null = null
    const listen = () => {
      if (listening) return
      window.addEventListener('click', onClick, true)
      window.addEventListener('auxclick', onClick, true)
      removeGuard = typeof router?.beforeEach === 'function' ? router.beforeEach(to => { markRoute(to) }) : null
      listening = true
    }
    const unlisten = () => {
      if (!listening) return
      window.removeEventListener('click', onClick, true)
      window.removeEventListener('auxclick', onClick, true)
      removeGuard?.()
      removeGuard = null
      listening = false
    }
    onMounted(listen)
    onActivated(listen)
    onDeactivated(unlisten)
    onBeforeUnmount(unlisten)
  }

  return { markOpen, takeReturnTarget }
}

export interface ListNavigationOptions {
  kind: string
  currentId: () => number
  detailRoute: (id: number) => RouteLocationRaw
  fetchPage: (params: Record<string, unknown>, page: number) => Promise<ListNavPage>
  scope?: () => unknown
  /** Vypne klávesové zkratky (např. při otevřeném formuláři mimo modál). */
  hotkeysEnabled?: () => boolean
}

function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false
  if (target.isContentEditable) return true
  return !!target.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]')
}

export function listNavDirection(event: KeyboardEvent): -1 | 1 | 0 {
  if (event.defaultPrevented) return 0
  const altGraph = event.getModifierState?.('AltGraph') === true
  if (!altGraph && (event.ctrlKey || event.metaKey || event.altKey)) return 0
  if (event.key === LIST_NAV_KEYS.previous || (!altGraph && !event.shiftKey && event.code === 'BracketLeft')) return -1
  if (event.key === LIST_NAV_KEYS.next || (!altGraph && !event.shiftKey && event.code === 'BracketRight')) return 1
  return 0
}

/**
 * Strana detailu: stav šipek, přechod na sousední doklad a klávesové zkratky.
 */
export function useListNavigation(options: ListNavigationOptions) {
  const router = useRouter()
  const paneActive = usePaneActivity()
  const context = ref<ListNavContext | null>(null)
  const busy = ref(false)
  let pendingTarget: number | null = null
  let listening = false

  const scope = () => normalizeScope(options.scope?.())

  function sync(): void {
    const id = options.currentId()
    const latest = readListNavContext(options.kind)
    storedListPath.value = latest && latest.scope === scope() ? latest.listPath : null
    if (!id) { context.value = null; return }
    const local = context.value
    if (local && local.scope === scope() && local.ids.includes(id) && (local.currentId === id || pendingTarget === id)) {
      pendingTarget = null
      if (local.currentId !== id) {
        local.currentId = id
        writeListNavContext(options.kind, local)
      }
      return
    }
    pendingTarget = null
    const stored = readListNavContext(options.kind)
    if (stored && stored.scope === scope() && stored.ids.includes(id)
      && (stored.openedId === id || stored.currentId === id)) {
      stored.openedId = null
      stored.currentId = id
      writeListNavContext(options.kind, stored)
      context.value = stored
      return
    }
    context.value = null
  }

  const index = computed(() => {
    const ctx = context.value
    return ctx ? ctx.ids.indexOf(options.currentId()) : -1
  })
  const active = computed(() => !!context.value && index.value >= 0)
  const hasPrevious = computed(() => {
    const ctx = context.value
    return !!ctx && index.value >= 0 && (index.value > 0 || ctx.firstPage > 1)
  })
  const hasNext = computed(() => {
    const ctx = context.value
    return !!ctx && index.value >= 0 && (index.value < ctx.ids.length - 1 || ctx.lastPage < ctx.pages)
  })
  // Doklad otevřený odjinud (bez šipek) vede zpět aspoň na poslední seznam téže firmy.
  const storedListPath = ref<string | null>(null)
  const listPath = computed(() => context.value?.listPath ?? storedListPath.value)

  async function loadAdjacentPage(direction: -1 | 1): Promise<number | null> {
    const ctx = context.value
    if (!ctx) return null
    const page = direction > 0 ? ctx.lastPage + 1 : ctx.firstPage - 1
    if (page < 1 || page > ctx.pages) return null
    const result = await options.fetchPage(ctx.params, page)
    if (context.value !== ctx) return null
    const known = new Set(ctx.ids)
    const fresh = result.ids.filter(id => !known.has(id))
    ctx.pages = Math.max(1, result.pages)
    if (direction > 0) {
      ctx.lastPage = page
      ctx.ids.push(...fresh)
      if (!fresh.length && ctx.lastPage >= ctx.pages) ctx.pages = ctx.lastPage
    } else {
      ctx.firstPage = page
      ctx.ids.unshift(...fresh)
    }
    writeListNavContext(options.kind, ctx)
    if (!fresh.length) return null
    return direction > 0 ? fresh[0] : fresh[fresh.length - 1]
  }

  /**
   * Přejde na sousední doklad; vrací, zda navigace proběhla. `routeFor` určí cíl jinak
   * než `detailRoute` (např. editor pro koncept).
   */
  async function go(
    direction: -1 | 1,
    routeFor: (id: number) => RouteLocationRaw | Promise<RouteLocationRaw> = options.detailRoute,
  ): Promise<boolean> {
    const ctx = context.value
    if (!ctx || busy.value) return false
    const i = index.value
    if (i < 0) return false
    let target: number | null = ctx.ids[i + direction] ?? null
    if (target === null) {
      busy.value = true
      try {
        target = await loadAdjacentPage(direction)
      } catch {
        target = null
      } finally {
        busy.value = false
      }
    }
    if (target === null || context.value !== ctx) return false
    let to: RouteLocationRaw
    try {
      to = await routeFor(target)
    } catch {
      to = options.detailRoute(target)
    }
    if (context.value !== ctx) return false
    pendingTarget = target
    ctx.openedId = target
    writeListNavContext(options.kind, ctx)
    const failure = await router.replace(to)
    return !failure
  }

  const previous = (routeFor?: (id: number) => RouteLocationRaw | Promise<RouteLocationRaw>) => go(-1, routeFor)
  const next = (routeFor?: (id: number) => RouteLocationRaw | Promise<RouteLocationRaw>) => go(1, routeFor)

  function onKey(event: KeyboardEvent): void {
    if (!paneActive.value || !active.value) return
    if (options.hotkeysEnabled && !options.hotkeysEnabled()) return
    const direction = listNavDirection(event)
    if (!direction) return
    if (isEditableTarget(event.target) || isEditableTarget(document.activeElement)) return
    if (document.querySelector(DIALOG_SELECTOR)) return
    if (direction < 0 ? !hasPrevious.value : !hasNext.value) return
    event.preventDefault()
    void go(direction)
  }

  function listen(): void {
    if (listening) return
    window.addEventListener('keydown', onKey)
    listening = true
  }
  function unlisten(): void {
    if (!listening) return
    window.removeEventListener('keydown', onKey)
    listening = false
  }

  /** Odchod na adresu seznamu = návrat; seznam pak ukáže doklad, na kterém uživatel skončil. */
  function markReturn(to: { fullPath: string }): void {
    const ctx = context.value
    if (!ctx || index.value < 0) return
    let target: string
    try { target = router.resolve(ctx.listPath).fullPath } catch { return }
    if (to.fullPath !== target) return
    ctx.returning = true
    writeListNavContext(options.kind, ctx)
  }
  let removeGuard: (() => void) | null = null
  function guard(): void {
    if (typeof router?.beforeEach === 'function') removeGuard ??= router.beforeEach(to => { markReturn(to) })
  }
  function unguard(): void {
    removeGuard?.()
    removeGuard = null
  }

  watch(() => [options.currentId(), scope()], sync, { immediate: true })
  onMounted(() => { listen(); guard() })
  onActivated(() => { sync(); listen(); guard() })
  onDeactivated(() => { unlisten(); unguard() })
  onBeforeUnmount(() => { unlisten(); unguard() })

  return { active, hasPrevious, hasNext, busy, listPath, previous, next, context }
}
