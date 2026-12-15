import type { RouteLocationRaw } from 'vue-router'
import type { PaneId } from '@/stores/workspace'
import type { ShortcutAction } from '@/composables/useKeyboardShortcuts'
import { readStorageQuotaHeaders } from '@/api/storageQuota'
import { isWorkspaceWindowId, type WorkspaceMenuItem, type WorkspaceOpenTab } from './newTabData'
import { UNSAVED_QUERY, UNSAVED_REPLY } from './unsavedChanges'

/** Okno, které na dotaz neodpoví (zamrzlé), se bere jako rozepsané: zeptat se je bezpečnější než ztratit práci. */
export const UNSAVED_QUERY_TIMEOUT_MS = 400

export interface FrameKeyboardEvent {
  key: string
  code: string
  altKey: boolean
  ctrlKey: boolean
  metaKey: boolean
  shiftKey: boolean
  repeat?: boolean
  isComposing?: boolean
  editable?: boolean
}

export interface FrameAppearance {
  active: boolean
  theme: 'dark' | 'light'
  locale: string
  globalShortcuts: string[]
  editableShortcuts?: string[]
  paneId?: PaneId | null
  canOpenRight?: boolean
  canOpenRightWithSplit?: boolean
  shortcutActions?: ShortcutAction[]
  csrfToken?: string
  accent?: string
  singlePanel?: boolean
  /** Jen pro okno nové záložky, které v menu vyhledává. */
  menuItems?: WorkspaceMenuItem[]
  openTabs?: WorkspaceOpenTab[]
}

export interface FrameMutation {
  resource: string
  /** Cesta API bez dotazu, podle ní `dataDependencies.ts` pozná dotčené agendy. */
  path: string
}

interface FrameSurfaceOptions {
  id: string
  supplierId: number
  to: RouteLocationRaw
  root: HTMLElement
  appearance: () => FrameAppearance
  route: (fullPath: string, title: string, subtitle: string | null, history?: { back: boolean, forward: boolean }) => void
  navigate: (to: RouteLocationRaw, newPane: boolean, placement?: 'beside' | 'right' | 'tab') => void
  activate: () => void
  /** Nová záložka vybrala jiné okno z přehledu otevřených záložek. */
  selectWindow?: (windowId: string) => void
  history?: (direction: -1 | 1) => void
  keyboard: (event: FrameKeyboardEvent) => void
  globalNavigate: (to: RouteLocationRaw, mode?: 'assign' | 'replace') => void
  error: (error: unknown) => void
  accessRevoked: () => void
  switchCompany: (id: number, to?: RouteLocationRaw) => void
  mutation?: (change: FrameMutation) => void
  /** Zázemí sdílené všemi okny firmy, které okno nemusí načítat znovu. */
  seed?: () => Record<string, unknown> | undefined
}

export function createFrameSurface(options: FrameSurfaceOptions, purchaseCapture?: File) {
  const iframe = document.createElement('iframe')
  iframe.className = 'block h-full w-full border-0 bg-neutral-50'
  iframe.title = options.id
  iframe.setAttribute('allow', 'clipboard-write; publickey-credentials-get; publickey-credentials-create')
  const url = new URL('/', window.location.origin)
  url.searchParams.set('__myucto_window', options.id)
  url.searchParams.set('__myucto_supplier', String(options.supplierId))
  let destroyed = false
  let initialized = false
  let restoreSequence = 0
  let restore: { request: number; finish: (fullPath?: string) => void } | undefined
  let unsavedSequence = 0
  const unsavedRequests = new Map<number, (dirty: boolean) => void>()
  function send(type: string, extra: Record<string, unknown> = {}): void {
    iframe.contentWindow?.postMessage({ type, id: options.id, ...options.appearance(), ...extra }, window.location.origin)
  }
  function onMessage(event: MessageEvent): void {
    if (destroyed || event.origin !== window.location.origin || event.source !== iframe.contentWindow) return
    const data = event.data
    if (!data || typeof data !== 'object' || data.id !== options.id) return
    if (data.type === UNSAVED_REPLY) {
      const finish = Number.isSafeInteger(data.request) ? unsavedRequests.get(data.request) : undefined
      finish?.(data.dirty === true)
      return
    }
    if (data.type === 'myucto-window-ready') {
      initialized = true
      const seed = options.seed?.()
      send('myucto-window-init', { to: options.to, ...(purchaseCapture ? { purchaseCapture } : {}), ...(seed ? { seed } : {}) })
      purchaseCapture = undefined
    } else if (data.type === 'myucto-window-route' && typeof data.fullPath === 'string' && data.fullPath.startsWith('/') && !data.fullPath.startsWith('//')) {
      options.route(data.fullPath, typeof data.title === 'string' ? data.title : data.fullPath, typeof data.subtitle === 'string' ? data.subtitle : null,
        { back: data.canGoBack === true, forward: data.canGoForward === true })
    } else if (data.type === 'myucto-window-restored' && restore && data.request === restore.request
      && typeof data.fullPath === 'string' && data.fullPath.startsWith('/') && !data.fullPath.startsWith('//')) {
      restore.finish(data.fullPath)
      restore = undefined
    } else if (data.type === 'myucto-window-navigate' && (typeof data.to === 'string' || typeof data.to === 'object' && data.to !== null)) {
      if (data.placement === 'beside' || data.placement === 'right' || data.placement === 'tab') options.navigate(data.to, data.newPane === true, data.placement)
      else options.navigate(data.to, data.newPane === true)
    } else if (data.type === 'myucto-window-activate') options.activate()
    else if (data.type === 'myucto-window-select' && isWorkspaceWindowId(data.windowId)) options.selectWindow?.(data.windowId)
    else if (data.type === 'myucto-window-history' && (data.direction === -1 || data.direction === 1)) options.history?.(data.direction)
    else if (data.type === 'myucto-window-activity') window.dispatchEvent(new CustomEvent('myucto:window-activity'))
    else if (data.type === 'myucto-window-demo-read-only') window.dispatchEvent(new CustomEvent('myinvoice:demo-read-only'))
    else if (data.type === 'myucto-window-quota' && data.headers && typeof data.headers === 'object' && typeof data.trusted === 'boolean') readStorageQuotaHeaders(data.headers, { trusted: data.trusted })
    else if (data.type === 'myucto-window-mutation' && typeof data.resource === 'string' && /^[a-z0-9-]+$/.test(data.resource)) options.mutation?.({ resource: data.resource, path: typeof data.path === 'string' && data.path.startsWith('/') ? data.path : `/${data.resource}` })
    else if (data.type === 'myucto-window-key' && data.event && typeof data.event.key === 'string' && typeof data.event.code === 'string') {
      const keyboard = data.event
      options.keyboard({ key: keyboard.key, code: keyboard.code, altKey: keyboard.altKey === true, ctrlKey: keyboard.ctrlKey === true,
        metaKey: keyboard.metaKey === true, shiftKey: keyboard.shiftKey === true, repeat: keyboard.repeat === true, isComposing: keyboard.isComposing === true, editable: keyboard.editable === true })
    } else if (data.type === 'myucto-window-global' && (typeof data.to === 'string' || typeof data.to === 'object' && data.to !== null)) options.globalNavigate(data.to, data.mode === 'assign' || data.mode === 'replace' ? data.mode : undefined)
    else if (data.type === 'myucto-window-company' && Number.isSafeInteger(data.supplierId) && data.supplierId > 0) options.switchCompany(data.supplierId, data.to)
    else if (data.type === 'myucto-window-locked') window.dispatchEvent(new CustomEvent('myinvoice:session-locked'))
    else if (data.type === 'myucto-window-shortcuts-changed') window.dispatchEvent(new CustomEvent('myucto:shortcuts-changed'))
    else if (data.type === 'myucto-window-access-revoked' || data.type === 'myucto-window-error' && data.code === 'access-revoked') options.accessRevoked()
    else if (data.type === 'myucto-window-error') options.error(new Error(String(data.message ?? data.type)))
  }
  window.addEventListener('message', onMessage)
  iframe.src = url.toString()
  options.root.append(iframe)
  return {
    iframe,
    update: (refreshAuth = false) => { if (initialized) send('myucto-window-state', { refreshAuth }) },
    invalidate: (supplierId: number, resource: string, self = false) => { if (initialized) send('myucto-window-state', { invalidation: { supplierId, resource, ...(self ? { self } : {}) } }) },
    history: (direction: -1 | 1) => { if (initialized) send('myucto-window-state', { history: direction }) },
    /** Navigace uvnitř připraveného okna; `false`, když okno ještě neodpovědělo. */
    navigate: (fullPath: string): boolean => {
      if (!initialized) return false
      send('myucto-window-state', { navigateTo: fullPath })
      return true
    },
    restore: (fullPath: string): Promise<string | undefined> => {
      if (!initialized) return Promise.resolve(undefined)
      restore?.finish()
      return new Promise(finish => {
        const request = ++restoreSequence
        restore = { request, finish }
        send('myucto-window-state', { navigateTo: fullPath, restoreRequest: request })
      })
    },
    /** Drží okno neuložené změny? Okno, které se ještě nepřihlásilo, nic rozepsaného nemá. */
    unsaved: (timeoutMs = UNSAVED_QUERY_TIMEOUT_MS): Promise<boolean> => {
      const target = iframe.contentWindow
      if (!initialized || destroyed || !target) return Promise.resolve(false)
      return new Promise(resolve => {
        const request = ++unsavedSequence
        const timer = setTimeout(() => finish(true), timeoutMs)
        function finish(dirty: boolean): void {
          clearTimeout(timer)
          unsavedRequests.delete(request)
          resolve(dirty)
        }
        unsavedRequests.set(request, finish)
        target.postMessage({ type: UNSAVED_QUERY, id: options.id, request }, window.location.origin)
      })
    },
    focus: () => iframe.contentWindow?.focus(),
    destroy: () => {
      destroyed = true
      for (const finish of [...unsavedRequests.values()]) finish(false)
      restore?.finish()
      restore = undefined
      window.removeEventListener('message', onMessage)
      iframe.remove()
    },
  }
}
