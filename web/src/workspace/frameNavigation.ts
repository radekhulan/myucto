import { nextTick } from 'vue'
import type { Router, RouteLocationRaw } from 'vue-router'
import { internalRouteFromElement, prepareExternalAnchorNavigation } from './panelLinks'

export interface FrameHistoryState {
  canGoBack: () => boolean
  canGoForward: () => boolean
  restore: (fullPath: string) => Promise<void>
}

export function installFrameNavigation(router: Router, traverse: (direction: -1 | 1) => void, resetScroll: () => void): FrameHistoryState {
  const history = router.options.history
  const push = history.push.bind(history)
  const replace = history.replace.bind(history)
  const go = router.go.bind(router)
  const locations: string[] = []
  const position = () => Number(history.state.workspaceFramePosition ?? 0)
  history.replace = (to, data) => {
    const index = position()
    replace(to, { ...data, workspaceFramePosition: index })
    locations[index] = to
  }
  history.replace(history.location, history.state)
  history.push = (to, data) => {
    const next = position() + 1
    push(to, { ...data, workspaceFramePosition: next })
    locations.splice(next, locations.length - next, to)
  }
  router.go = delta => {
    if (delta === 0) return
    if (position() + delta >= 0 && position() + delta < locations.length) go(delta)
    else traverse(delta < 0 ? -1 : 1)
  }
  router.back = () => router.go(-1)
  router.forward = () => router.go(1)
  router.afterEach((to, from, failure) => {
    if (!failure && to.path !== from.path) void nextTick(resetScroll)
  })
  return {
    canGoBack: () => position() > 0,
    canGoForward: () => position() < locations.length - 1,
    async restore(fullPath) {
      if (router.currentRoute.value.fullPath === fullPath) return
      const current = position()
      const target = locations.reduce((closest, path, index) => path === fullPath
        && (closest === -1 || Math.abs(index - current) < Math.abs(closest - current)) ? index : closest, -1)
      if (target === -1 || target === current) { await router.replace(fullPath); return }
      await new Promise<void>((resolve, reject) => {
        const finish = (error?: unknown) => {
          stopAfter()
          stopError()
          if (error) reject(error)
          else resolve()
        }
        const stopAfter = router.afterEach(() => finish())
        const stopError = router.onError(finish)
        go(target - current)
      })
    },
  }
}

export function internalAnchorNavigation(
  router: Router,
  event: MouseEvent,
  canOpenRight: boolean,
  canOpenRightWithSplit = false,
): { to: RouteLocationRaw; newPane?: boolean; placement?: 'beside' | 'right' | 'tab' } | null {
  if (prepareExternalAnchorNavigation(event)) return null
  if (event.defaultPrevented || event.button !== 0 || event.altKey || event.metaKey) return null
  if (event.shiftKey && event.ctrlKey) return null
  // Ctrl+klik otevře panel napravo (a přidá ho, pokud chybí), Shift+klik novou záložku.
  if (event.ctrlKey && !canOpenRight && !canOpenRightWithSplit) return null
  const newPane = event.ctrlKey && canOpenRight
  const right = event.ctrlKey && !canOpenRight
  const to = event.target instanceof Element ? internalRouteFromElement(event.target) : null
  if (!to) return null
  try {
    // Odkaz z dialogu s rozepsanou prací (`data-workspace-open="tab"`) otevře novou záložku,
    // původní okno i s dialogem zůstane; „beside" otevře cíl vedle zdroje.
    const marked = !event.ctrlKey && !event.shiftKey && event.target instanceof Element
      ? event.target.closest('a[data-workspace-open]')?.getAttribute('data-workspace-open') : null
    const placement = event.shiftKey || marked === 'tab' ? 'tab' as const : right ? 'right' as const
      : marked === 'beside' ? 'beside' as const : undefined
    return router.resolve(to).matched.length
      ? { to, ...(newPane ? { newPane: true } : {}), ...(placement ? { placement } : {}) } : null
  } catch {
    return null
  }
}

export function installShiftClickNavigation(
  router: Router,
  canOpen: (event: MouseEvent) => boolean,
  open: (to: RouteLocationRaw, event: MouseEvent) => void,
  target: Document = document,
): () => void {
  const click = (event: MouseEvent) => {
    if (!event.shiftKey || !canOpen(event)) return
    const navigation = internalAnchorNavigation(router, event, false, false)
    if (navigation?.placement !== 'tab'
      || !router.resolve(navigation.to).matched.some(record => record.meta.requiresAuth)) return
    event.preventDefault()
    event.stopImmediatePropagation()
    open(navigation.to, event)
  }
  target.addEventListener('click', click, true)
  return () => target.removeEventListener('click', click, true)
}
