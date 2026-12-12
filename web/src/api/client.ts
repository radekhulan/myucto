import axios from 'axios'
import { domainLoginContinuationQuery, domainLoginRequestContext } from '@/security/domainLoginContext'
import { readStorageQuotaHeaders } from '@/api/storageQuota'
import { isClientDomainAuthenticatedPath } from '@/security/clientRoutePolicy'
import { safeReturnPath } from '@/utils/returnPath'
import { getWindowSupplierScope, requestSupplierId } from '@/workspace/supplierContext'
import { postWindowFrameMessage } from '@/workspace/frameProtocol'
import { ssoRequiredLoginPath } from '@/security/oidc'
import { beginSsoRenewal } from '@/security/ssoRenewal'
import { forgetSharedResource, recordSharedResponse, takeSharedSeed } from '@/api/sharedSeed'
import { navigateFullPage } from '@/workspace/fullPageNavigation'

declare module 'axios' {
  interface AxiosRequestConfig {
    suppressLoginRedirect?: boolean
    /** GET už jednou zopakovaný po odpovědi 429. */
    rateLimitRetried?: boolean
  }
}

/** Výchozí prodleva před opakováním GET po 429, když server neposlal `Retry-After`. */
export const RATE_LIMIT_RETRY_MS = 1500
/** Strop prodlevy, aby obrazovka nečekala na opakování déle, než uživatel vydrží. */
const RATE_LIMIT_MAX_RETRY_MS = 10_000

let rateLimitMessage: () => string = () => 'Příliš mnoho požadavků, zkuste to za chvíli.'
/** Přeložený text hlášky pro 429; dodává ho aplikace, klient na i18n nesahá. */
export function setRateLimitMessage(provider: () => string) {
  rateLimitMessage = provider
}

export function rateLimitRetryDelay(retryAfter: unknown): number {
  const seconds = Number(retryAfter)
  if (Number.isFinite(seconds) && seconds > 0) return Math.min(seconds * 1000, RATE_LIMIT_MAX_RETRY_MS)
  const date = typeof retryAfter === 'string' ? Date.parse(retryAfter) : Number.NaN
  if (Number.isFinite(date)) return Math.min(Math.max(date - Date.now(), 0), RATE_LIMIT_MAX_RETRY_MS)
  return RATE_LIMIT_RETRY_MS
}

const SSO_LOGIN_ENDPOINTS = ['/auth/login', '/auth/webauthn/login/options', '/auth/webauthn/login/verify']

export const api = axios.create({
  baseURL: '/api',
  withCredentials: true,
  // Strop je 180 s, protože tolik dává `max_execution_time` na IIS — nejvyšší limit
  // celého stacku (Docker/Apache má 60 s, nginx `fastcgi_read_timeout` 120 s). Za tou
  // hranicí už žádný server v téhle sestavě odpovědět nemůže, takže dřív požadavek
  // vzdát by znamenalo zahodit odpověď, která ještě mohla přijít.
  //
  // Bez timeoutu axios čekal navěky: když serverová cesta vypršela, uživatel zůstal
  // u nekonečného spinneru a neměl jak poznat, že se nic nestane. Nejblíž tomu byly
  // uzávěrkové kontroly nad velkým deníkem.
  timeout: 180_000,
  headers: {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
  },
})

// CSRF token interceptor — token žije v Pinia auth store
let csrfToken: string | null = null
let domainSupplierLock: number | null = null
let forbiddenPermissionHandler: (() => void | Promise<void>) | null = null
export function setCsrfToken(token: string | null) {
  csrfToken = token
}
export function setDomainSupplierLock(supplierId: number | null) {
  domainSupplierLock = supplierId && supplierId > 0 ? supplierId : null
  if (domainSupplierLock !== null && !domainLoginRequestContext() && !getWindowSupplierScope()) localStorage.removeItem('myinvoice.current_supplier_id')
}
export function setForbiddenPermissionHandler(handler: () => void | Promise<void>) {
  forbiddenPermissionHandler = handler
}

api.interceptors.request.use((config) => {
  const flow = domainLoginRequestContext()
  // Veřejný bootstrap musí fungovat i po expiraci toku, aby šel zopakovat úklid.
  const publicDomainMetadata = ['/auth/setup-status', '/auth/domain-context'].includes(config.url ?? '')
  if (flow && !publicDomainMetadata) {
    config.headers.set('X-Domain-Login-Request', flow.requestToken)
    config.headers.set('X-Domain-Login-State', flow.state)
  }
  if (csrfToken && config.method && config.method.toUpperCase() !== 'GET'
      && !config.headers.has('X-CSRF-Token')) {
    config.headers.set('X-CSRF-Token', csrfToken)
  }
  // Pošli aktuální UI locale, aby backend hlášky chodily ve správném jazyce.
  // Auth middleware ji přepíše user.locale (pokud přihlášen).
  const locale = localStorage.getItem('locale') || 'cs'
  config.headers.set('Accept-Language', locale)

  // Okno pracovní plochy převezme zázemí, které hlavní stránka už načetla (`sharedSeed.ts`).
  if (getWindowSupplierScope() && (config.method ?? 'get').toLowerCase() === 'get' && !config.params) {
    const shared = takeSharedSeed(config.url)
    if (shared) {
      config.adapter = async request => ({ data: shared.data, status: 200, statusText: 'OK', headers: {}, config: request, request: null })
    }
  }

  // Multi-supplier — aktuální supplier z localStorage (Pinia persist).
  // Když chybí/neplatný, server použije výchozí firmu účtu (users.default_supplier_id).
  const windowScope = getWindowSupplierScope()
  if (flow || (domainSupplierLock !== null && !windowScope)) {
    config.headers.delete('X-Supplier-Id')
  } else {
    const sid = requestSupplierId()
    if (sid && (windowScope || !config.headers.has('X-Supplier-Id'))) {
      config.headers.set('X-Supplier-Id', sid)
    }
  }
  return config
})

/** Cesta hlavního okna aplikace, ve kterém běží okno pracovní plochy. */
function parentAppPath(): string | null {
  try {
    return `${window.parent.location.pathname}${window.parent.location.search}`
  } catch {
    return null
  }
}

/** Příznak pro přihlašovací stránku: relaci ukončilo novější přihlášení jinde. */
export const SESSION_SUPERSEDED_KEY = 'myucto:session-superseded'

// 401 → redirect na /login (kromě situace kdy už jsme na /login nebo /setup)
api.interceptors.response.use(
  (response) => {
    // H-10: stav diskové kvóty jede v hlavičkách každé odpovědi, ať se admin
    // o blížícím se zámku dozví dřív, než mu přestane jít uložit doklad.
    readStorageQuotaHeaders(response.headers)
    // Zapisující požadavek ohlásí změnu dat správci oken, který podle cesty pozná
    // dotčená okna (`workspace/dataDependencies.ts`). Okno v iframe mu ji pošle,
    // hlavní dokument ji vyvolá jako událost.
    const method = response.config.method?.toLowerCase() ?? 'get'
    if (method === 'get' && !response.config.params && response.request !== null && !getWindowSupplierScope()) {
      recordSharedResponse(response.config.url, Number(response.config.headers?.['X-Supplier-Id'] ?? 0) || 0, response.data)
    }
    if (!['get', 'head', 'options'].includes(method)) {
      const path = new URL(response.config.url ?? '', window.location.origin).pathname.replace(/^\/api\//, '/')
      if (method === 'post' && ['/dashboard-widgets/query', '/v1/dashboard-widgets/query'].includes(path)) {
        return response
      }
      const resource = path.split('/')[1]
      if (resource) forgetSharedResource(resource)
      if (resource && /^[a-z0-9-]+$/.test(resource)) {
        const scope = getWindowSupplierScope()
        if (scope) postWindowFrameMessage({ type: 'myucto-window-mutation', id: scope.windowId, resource, path })
        else window.dispatchEvent(new CustomEvent('myucto:data-mutation', { detail: { resource, path } }))
      }
    }
    return response
  },
  (error) => {
    const status = error.response?.status
    const code = error.response?.data?.error?.code
    // I odmítnutý zápis (507 storage_quota_exhausted) nese stav kvóty — právě
    // u něj je nejvíc potřeba, aby banner odpovídal skutečnosti.
    //
    // `trusted: false`: chybová odpověď smí stav NASTAVIT (hlavičky v ní jsou),
    // ale její mlčení neznamená „vše v pořádku" — 401 ani 500 o kvótě nevypovídá
    // nic, takže blokující stav kvůli nim nesmí zhasnout.
    if (error.response?.headers) readStorageQuotaHeaders(error.response.headers, { trusted: false })

    // 429: čtení se jednou zopakuje po `Retry-After`, zápis nikdy (mohl by se
    // provést dvakrát). Uživatel dostane srozumitelný toast místo syrové odpovědi.
    if (status === 429) {
      const config = error.config
      if (config && (config.method ?? 'get').toLowerCase() === 'get' && !config.rateLimitRetried && !config.signal?.aborted) {
        config.rateLimitRetried = true
        const delay = rateLimitRetryDelay(error.response?.headers?.['retry-after'])
        return new Promise(resolve => setTimeout(resolve, delay)).then(() => api.request(config))
      }
      const message = rateLimitMessage()
      error.response.data = { ...(error.response.data && typeof error.response.data === 'object' ? error.response.data : {}),
        error: { code: 'rate_limited', message } }
      window.dispatchEvent(new CustomEvent('myucto:rate-limited', { detail: { message } }))
      return Promise.reject(error)
    }

    if (status === 401 && [
      'unauthenticated',
      'session_expired',
      'invalid_token',
      'mfa_reauthentication_required',
      'session_superseded',
    ].includes(code)) {
      // Přihlašovací stránka pak řekne, proč relace skončila (limit relací podle licence).
      if (code === 'session_superseded') {
        try { sessionStorage.setItem(SESSION_SUPERSEDED_KEY, '1') } catch { /* soukromé okno */ }
      }
      const windowScope = getWindowSupplierScope()
      // Sezení z Entra ID vyprší po pevné době. Místo formuláře se aplikace tiše
      // přihlásí znovu u poskytovatele a vrátí uživatele na stejnou stránku
      // (security/ssoRenewal.ts). Neplatí pro zákaznickou doménu ani rozběhnuté
      // přihlášení vlastní domény, ani pro relaci ukončenou přihlášením jinde.
      if (code === 'unauthenticated' && domainSupplierLock === null && !domainLoginContinuationQuery()) {
        const appPath = windowScope ? parentAppPath() : `${window.location.pathname}${window.location.search}`
        if (appPath !== null && !appPath.startsWith('/login') && !appPath.startsWith('/setup')) {
          const renewal = beginSsoRenewal(appPath)
          if (renewal.action === 'wait') return Promise.reject(error)
          if (renewal.action === 'renew') {
            if (windowScope) {
              postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: renewal.url, mode: 'assign' })
            } else {
              window.location.href = renewal.url
            }
            return Promise.reject(error)
          }
        }
      }
      if (windowScope) {
        postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: '/login' })
        return Promise.reject(error)
      }
      if (error.config?.suppressLoginRedirect) return Promise.reject(error)
      const path = window.location.pathname
      if (!path.startsWith('/login') && !path.startsWith('/setup')) {
        /*
         * Adresa, na které relace vypršela, jde do přihlášení VŽDY, ne jen na
         * klientské doméně. Tudy odchází většina lidí, kteří se ocitnou na
         * přihlášení: nekliknou na odkaz bez relace, ale relace jim vyprší
         * pod rukama. Bez `return_to` je přihlášení vrátí na přehled a
         * rozdělanou obrazovku si musí najít znovu.
         *
         * Bezpečnost řeší `safeReturnPath` na straně přihlášení; tady se
         * hodnota jen předává.
         */
        const returnPath = `${window.location.pathname}${window.location.search}${window.location.hash}`
        /*
         * Na zamčené zákaznické doméně smí návratová adresa být JEN jedna
         * z auditovaných klientských rout — jinak by se přes `return_to`
         * rozšířila klientská plocha o cestu, která do ní nepatří. Mimo
         * ni stačí, že je to vlastní cesta v aplikaci.
         */
        const safe = domainSupplierLock !== null && isClientDomainAuthenticatedPath(returnPath)
          ? returnPath
          : (domainSupplierLock !== null ? '' : safeReturnPath(returnPath, ''))
        const continuation = domainLoginContinuationQuery()
        if (continuation) {
          window.location.href = `/login?${new URLSearchParams(continuation)}`
        } else {
          window.location.href = safe === ''
            ? '/login'
            : `/login?return_to=${encodeURIComponent(safe)}`
        }
      }
    }
    // Firma v ochranné lhůtě MyEET jen pro čtení: čtení běží dál, zápis skončil 402.
    // AppLayout podle události obnoví profil, aby se ukázalo upozornění s cestou k úhradě.
    if (status === 402 && code === 'myeet_license_readonly') {
      window.dispatchEvent(new CustomEvent('myinvoice:myeet-readonly'))
    }
    if (status === 402 && code === 'myeet_license_expired'
        && !['/auth/mobile/authorize', '/auth/myeet/renew'].includes(error.config?.url ?? '')
        && (getWindowSupplierScope() ? parentAppPath()?.split('?')[0] : window.location.pathname) !== '/profile/subscription') {
      navigateFullPage('/profile/subscription', 'replace')
    }
    if (status === 423 && code === 'session_locked') {
      const frame = getWindowSupplierScope()
      if (frame) postWindowFrameMessage({ type: 'myucto-window-locked', id: frame.windowId })
      window.dispatchEvent(new CustomEvent('myinvoice:session-locked'))
    }
    if (status === 423 && code === 'setup_required') {
      const windowScope = getWindowSupplierScope()
      if (windowScope) postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: '/setup' })
      else window.location.href = '/setup'
    }
    // 403 totp_setup_required = require_totp=true a uživatel nemá aktivní TOTP.
    // Backend takhle blokuje všechno mimo whitelist (/me, /logout, /totp/*).
    // Frontend má router guard, ale když 403 přijde z přímého API volání
    // (např. po HMR / bez navigation), interceptor zaručí redirect.
    // /login NEVYJÍMÁME — když máš stale session a otevřeš /login, redirect
    // na /setup-totp je správný.
    if (status === 403 && code === 'totp_setup_required') {
      const windowScope = getWindowSupplierScope()
      if (windowScope) {
        postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: '/setup-mfa?method=totp' })
      } else if (window.location.pathname !== '/setup-mfa') {
        window.location.href = '/setup-mfa?method=totp'
      }
    }
    // 403 sso_required = firma vyžaduje přihlášení přes účet organizace a tohle
    // sezení vzniklo heslem nebo passkey. Přihlašovací endpointy stejný kód
    // vrací formuláři, který ho zobrazí sám.
    if (status === 403 && code === 'sso_required' && !SSO_LOGIN_ENDPOINTS.includes(error.config?.url ?? '')) {
      const target = ssoRequiredLoginPath(
        error.response?.data?.error?.provider,
        `${window.location.pathname}${window.location.search}`,
      )
      const windowScope = getWindowSupplierScope()
      if (windowScope) {
        postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: target })
      } else if (!window.location.pathname.startsWith('/login')) {
        window.location.href = target
      }
    }
    if (status === 403 && code === 'mfa_setup_required') {
      const windowScope = getWindowSupplierScope()
      if (windowScope) {
        postWindowFrameMessage({ type: 'myucto-window-global', id: windowScope.windowId, to: '/setup-mfa' })
      } else if (window.location.pathname !== '/setup-mfa') {
        window.location.href = '/setup-mfa'
      }
    }

    // 403 forbidden_supplier (Epic F0) = v localStorage je stale supplier, ke kterému
    // uživatel ztratil membership (admin ho odebral). Bez zásahu by selhal i /auth/me
    // (interceptor hlavičku posílá vždy) a uživatel by se do aplikace vůbec nedostal.
    // Smaž stale výběr a reloadni — server bez hlavičky fallbackne na první přiřazenou
    // firmu. Reload jen když klíč existoval → žádná smyčka.
    if (status === 403 && code === 'forbidden_supplier' && !domainLoginRequestContext()) {
      const windowScope = getWindowSupplierScope()
      if (windowScope) {
        postWindowFrameMessage({ type: 'myucto-window-error', id: windowScope.windowId, code: 'access-revoked' })
      } else if (localStorage.getItem('myinvoice.current_supplier_id') !== null) {
        localStorage.removeItem('myinvoice.current_supplier_id')
        window.location.reload()
      }
    }
    if (status === 403 && code === 'forbidden_permission' && !domainLoginRequestContext()) {
      void forbiddenPermissionHandler?.()
    }

    // Demo režim odmítá mutace globálně (DemoReadOnlyMiddleware), takže hláška
    // patří sem, ne do jednotlivých formulářů. Dokud ji uměla jen hrstka
    // obrazovek přes `blockDemoMutation()`, zůstalo všude jinde tlačítko bez
    // odezvy — návštěvník nepoznal, jestli se uložilo, nebo aplikace spadla.
    //
    // Text se překládá až v AppLayoutu, stejně jako u `session-locked` níž:
    // `createI18n` běží při importu `@/i18n`, takže tahat ho sem znamená vtáhnout
    // ho do KAŽDÉHO testu, který se dotkne API klienta — a ty vue-i18n mockují
    // částečně, takže se rozbilo 36 testových souborů hned při načtení modulu.
    if (status === 403 && code === 'demo_read_only') {
      const scope = getWindowSupplierScope()
      if (scope) postWindowFrameMessage({ type: 'myucto-window-demo-read-only', id: scope.windowId })
      window.dispatchEvent(new CustomEvent('myinvoice:demo-read-only'))
    }

    // 503 config_missing / bootstrap_failed = backend není nakonfigurovaný
    // (chybí cfg.php nebo nelze do DB). Zobrazíme fullscreen overlay s návodem,
    // ať uživatel nedostane jen prázdný login form bez vysvětlení.
    if (status === 503 && (code === 'config_missing' || code === 'bootstrap_failed')) {
      showBootstrapErrorOverlay(
        code === 'config_missing'
          ? 'Backend není nakonfigurovaný (chybí cfg.php).'
          : 'Backend selhal při startu (typicky nedostupná databáze).',
        error.response?.data?.error?.message || '',
        error.response?.data?.error?.hint || '',
      )
    }

    return Promise.reject(error)
  },
)

function showBootstrapErrorOverlay(title: string, detail: string, hint: string): void {
  if (document.getElementById('bootstrap-error-overlay')) return  // už zobrazený
  const div = document.createElement('div')
  div.id = 'bootstrap-error-overlay'
  div.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(21,19,29,0.92);' +
    'display:flex;align-items:center;justify-content:center;font:14px/1.5 system-ui,sans-serif;'
  div.innerHTML = `
    <div style="background:#fff;max-width:560px;width:90%;padding:32px;border-radius:12px;
                box-shadow:0 8px 32px rgba(0,0,0,0.3);">
      <h2 style="margin:0 0 12px;color:#3B2D83;font-size:24px;">⚠ MyÚčto.cz</h2>
      <p style="margin:0 0 16px;color:#15131D;font-weight:600;">${escapeHtml(title)}</p>
      ${detail ? `<p style="margin:0 0 12px;color:#5A5470;font-family:monospace;
        background:#F4F2F8;padding:8px 12px;border-radius:6px;font-size:13px;">${escapeHtml(detail)}</p>` : ''}
      ${hint ? `<p style="margin:0 0 16px;color:#5A5470;">💡 ${escapeHtml(hint)}</p>` : ''}
      <p style="margin:0;color:#5A5470;font-size:13px;">
        Kontaktuj administrátora a pošli mu tuhle hlášku.
        Detail v <code>log/bootstrap-error.log</code>.
      </p>
    </div>`
  document.body.appendChild(div)
}

function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]!))
}

export type AppUrlConfigurationState =
  | 'missing'
  | 'invalid'
  | 'routing_only'
  | 'hostname_conflict'
  | 'webauthn_ready'

export type AppUrlConfigurationReason =
  | 'app_url_missing'
  | 'app_url_invalid_origin'
  | 'app_url_webauthn_incompatible'
  | 'app_url_hostname_conflict'
  | 'app_url_valid'

export interface AppUrlConfigurationStatus {
  state: AppUrlConfigurationState
  reason_code: AppUrlConfigurationReason
  routing_compatible: boolean
  webauthn_compatible: boolean
}

export interface HealthWarning {
  code: string
  message: string
  reason_code?: string
}

export interface HealthResponse {
  status: 'ok'
  version: string
  db: boolean
  redis: boolean
  configuration: { app_url: AppUrlConfigurationStatus }
  warnings?: HealthWarning[]
  time: string
}

export const systemApi = {
  health: (signal?: AbortSignal) =>
    api.get<HealthResponse>('/health', { signal }).then((r) => r.data),
}
