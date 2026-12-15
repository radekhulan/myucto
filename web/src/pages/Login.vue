<script setup lang="ts">
import { ref, computed, markRaw, onMounted, onUnmounted, nextTick } from 'vue'
import { isMyeetCheckoutReturn, isPosReturn, safeReturnPath } from '@/utils/returnPath'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { clearLoginBounces, loginRedirectLoopDetected } from '@/router'

const { t } = useI18n()
import { BTN_BASE, FILLED, ICONS, OUTLINE } from '@/components/ui/buttonStyles'
import { isPortalLoggedOut } from '@/security/portalLogout'
import AppShell from '@/components/layout/AppShell.vue'
import MaintenanceNoticeBanner from '@/components/layout/MaintenanceNoticeBanner.vue'
import { useAuthStore } from '@/stores/auth'
import { useTurnstile } from '@/composables/useTurnstile'
import { authApi, type DomainLoginConfirmation } from '@/api/auth'
import { SESSION_SUPERSEDED_KEY } from '@/api/client'
import {
  cancelActiveWebAuthnCeremony,
  getCredential,
  isWebAuthnAvailable,
  webAuthnErrorKey,
} from '@/security/webauthn'
import {
  authorizePendingDomainLogin,
  beginDomainLogin,
  captureCanonicalDomainLogin,
  cancelPendingDomainLogin,
  confirmPendingDomainLogin,
  hasPendingCanonicalDomainLogin,
  hasPendingCanonicalDomainLoginCleanup,
  isDomainLoginConfirmationRequired,
  needsCanonicalDomainLoginConfirmation,
  pendingCanonicalDomainLoginHandoff,
  previewPendingDomainLogin,
  recordCanonicalDomainLoginSession,
  canonicalDomainLoginSessionCsrf,
} from '@/security/domainLogin'
import {
  clientDomainCanonicalHandoffPath,
  isClientDomainAuthenticatedPath,
} from '@/security/clientRoutePolicy'
import {
  captureSsoLoginTicket,
  mobileLoginTarget,
  ssoErrorCode,
  ssoLoginUrl,
  takeSsoLoginTicket,
  type SsoLoginTicket,
} from '@/security/oidc'
import { navigateFullPage } from '@/workspace/fullPageNavigation'
import { ssoEnforcedProvider } from '@/composables/useSsoEnforcement'
import SsoProviderLogo from '@/components/security/SsoProviderLogo.vue'
import { ssoButtonClass } from '@/components/security/ssoProviderStyles'

const router = useRouter()
const route = useRoute()
const auth = useAuthStore()
const posLogin = computed(() => !auth.domainContext?.locked
  && isPosReturn(route.query.return_to))
const loginTitle = computed(() => t(posLogin.value ? 'pos.login_title' : 'auth.login_title'))

// Přihlášení přes účet organizace (OpenID Connect). `sso_required` přichází
// z odmítnutého hesla nebo z interceptoru, když firma vyžaduje přihlášení přes
// poskytovatele; `sso_error` z neúspěšného návratu od poskytovatele.
const ssoProviders = computed(() => auth.setupStatus?.sso_providers ?? [])
const ssoRequiredFromQuery = typeof route.query.sso_required === 'string' && route.query.sso_required !== ''
const ssoRequired = ref<string | null>(ssoRequiredFromQuery ? String(route.query.sso_required) : null)
const ssoErrorMessage = computed(() => typeof route.query.sso_error === 'string' && route.query.sso_error !== ''
  ? t(`sso.errors.${ssoErrorCode(route.query.sso_error)}`)
  : '')
// Instalace vynucuje poskytovatele všem: nabídne se jen jeho tlačítko. Heslo,
// passkey ani záložní kód se nepoužívají pro nikoho, ani pro správce instance.
const globalSso = computed(() => ssoEnforcedProvider(auth.setupStatus?.sso_required_provider))
const passwordLoginVisible = computed(() => globalSso.value === null)
const ssoButtons = computed(() => {
  if (globalSso.value !== null) return ssoProviders.value.filter(p => p.id === globalSso.value)
  return ssoRequired.value === null
    ? ssoProviders.value
    : [...ssoProviders.value].sort((a, b) => Number(b.id === ssoRequired.value) - Number(a.id === ssoRequired.value))
})

function startSsoLogin(provider: string) {
  navigateFullPage(ssoLoginUrl(provider, requestedReturnPath('/')))
}

// Návrat od poskytovatele, který je jen prvním faktorem (Google, Apple, Seznam):
// lístek ve fragmentu nahrazuje e-mail a heslo, druhý faktor běží stejně jako
// po hesle. main.ts fragment čte už před startem routeru, tady je pojistka.
captureSsoLoginTicket(window.location, window.history)
const ssoTicket = ref<SsoLoginTicket | null>(takeSsoLoginTicket())
const ssoTicketLabel = computed(() => {
  const ticket = ssoTicket.value
  if (ticket === null) return ''
  return ssoProviders.value.find(p => p.id === ticket.provider)?.label ?? ticket.provider
})

function loginReturnPath(fallback: string): string {
  return ssoTicket.value?.returnTo ?? requestedReturnPath(fallback)
}

function resetSecondFactor() {
  cancelActiveWebAuthnCeremony()
  passkeyFlow.value = null
  mfaMethods.value = []
  totpRequired.value = false
  recoveryRequired.value = false
  emailOtpRequired.value = false
  totp.value = ''
  recoveryCode.value = ''
  emailOtp.value = ''
  otpInfo.value = ''
}

function cancelSsoTicket() {
  ssoTicket.value = null
  resetSecondFactor()
  error.value = ''
}

// Štítek pro „zapamatovat zařízení". Odpovídá cfg.auth.email_otp.trusted_device_days
// (default 30) — čistě informativní, vlastní platnost řídí backend.
const REMEMBER_DAYS = 30

const email = ref('')
const password = ref('')
const totp = ref('')
const totpRequired = ref(false)
const passkeyFlow = ref<{ flowToken: string; publicKey: Record<string, any>; methods: string[] } | null>(null)
// Nabídnuté faktory přežívají jednorázovou ceremony. Passkey flow se po selhání
// (i po pouhém zrušení systémového dialogu) zahazuje, ale možnost přepnout na
// TOTP musí zůstat vidět — jinak by uživatel musel naslepo znovu odeslat heslo.
const mfaMethods = ref<string[]>([])
const canUseTotpFallback = computed(() => !totpRequired.value && mfaMethods.value.includes('totp'))
// Záložní kód nabízíme jen tomu, kdo nějaký nepoužitý má — server to říká
// v `methods`. Bez toho by uživatel se ztraceným klíčem viděl jen výzvu
// k ceremonii, kterou nemá čím dokončit.
const recoveryCode = ref('')
const recoveryRequired = ref(false)
const canUseRecovery = computed(() => !recoveryRequired.value && mfaMethods.value.includes('recovery'))
const totpInput = ref<HTMLInputElement | null>(null)
const recoveryInput = ref<HTMLInputElement | null>(null)
const passkeyBusy = ref(false)
const passwordlessBusy = ref(false)
const passkeySupported = isWebAuthnAvailable()
const error = ref<string>('')
const domainLoginBusy = ref(false)
const domainCleanupPending = ref(false)
// Dodatečné potvrzení cíle odděleného klientského přihlášení.
const domainConfirmation = ref<DomainLoginConfirmation | null>(null)
const domainConfirmationLoading = ref(false)
const portalLoggedOut = ref(isPortalLoggedOut())
const captchaRequired = ref(false)
const captchaSiteKey = ref('')
const captchaScriptUrl = ref('')

// E-mailové OTP (2. faktor pro uživatele bez TOTP — jen když je zapnuté v configu)
const emailOtp = ref('')
const emailOtpRequired = ref(false)
const rememberDevice = ref(false)
const otpEmailMasked = ref('')
const otpResendCooldown = ref(0)
const otpInfo = ref<string>('')
let cooldownTimer: ReturnType<typeof setInterval> | null = null

// Heslo už prošlo a běží druhý faktor. Tlačítko „přihlásit se passkey" je
// alternativa k HESLU (discoverable login), ne druhý faktor — vedle pole na kód
// vypadá jako nabídnutá volba, kterou uživatel bez passkey nemá čím splnit.
const secondFactorPending = computed(
  () => totpRequired.value || recoveryRequired.value || emailOtpRequired.value || passkeyFlow.value !== null,
)

async function focusField(field: typeof totpInput) {
  await nextTick()
  field.value?.focus()
}

function startCooldown(seconds: number) {
  otpResendCooldown.value = Math.max(0, Math.floor(seconds))
  if (cooldownTimer) clearInterval(cooldownTimer)
  if (otpResendCooldown.value <= 0) return
  cooldownTimer = setInterval(() => {
    otpResendCooldown.value -= 1
    if (otpResendCooldown.value <= 0 && cooldownTimer) {
      clearInterval(cooldownTimer)
      cooldownTimer = null
    }
  }, 1000)
}

onUnmounted(() => {
  if (cooldownTimer) clearInterval(cooldownTimer)
})

const turnstile = useTurnstile()
const turnstileEl = ref<HTMLElement | null>(null)

const sessionSuperseded = ref(false)

onMounted(async () => {
  try {
    sessionSuperseded.value = sessionStorage.getItem(SESSION_SUPERSEDED_KEY) === '1'
    sessionStorage.removeItem(SESSION_SUPERSEDED_KEY)
  } catch { /* soukromé okno */ }
  if (auth.setupStatus === null || (auth.domainContext === null && !auth.needsSetup)) {
    await auth.fetchSetupStatus()
  }
  if (auth.needsSetup) {
    router.replace('/setup')
    return
  }
  const demo = auth.setupStatus?.demo
  if (demo?.enabled && !hasPendingCanonicalDomainLogin()) {
    email.value = demo.email
    password.value = demo.password
  }
  // Stale session detection: pokud uživatel přijde na /login s platnou cookie,
  // hodíme ho rovnou kam patří (`/` nebo `/setup-totp`). Bez toho by submit
  // formuláře probíhal v rozjetém stavu a UX by byl matoucí.
  //
  // Když nás sem guard v krátkém sledu odrazil několikrát, je server nekonzistentní
  // (typicky cizí service worker cachující /api/) a další automatický návrat na `/`
  // by smyčku jen protočil. Zůstaneme na formuláři a řekneme proč — v nainstalované
  // PWA je to jediná cesta ven, okno tam nemá adresní řádek.
  if (loginRedirectLoopDetected()) {
    error.value = t('auth.redirect_loop_detected')
    return
  }
  if (auth.domainContext?.mode === 'canonical') {
    captureCanonicalDomainLogin(
      route.query.domain_login_request,
      route.query.state,
      route.query.domain_login_handoff,
    )
    if (hasPendingCanonicalDomainLoginCleanup()) {
      await completeCanonicalDomainLogin()
      return
    }
  }
  const domainHandoff = requestedDomainHandoffPath()
  if (auth.domainContext?.locked && domainHandoff !== null && !portalLoggedOut.value) {
    await startPortalLogin()
    return
  }
  // Rozhoduje `isAuthenticated`, NE návratová hodnota refresh() — router guard
  // (router/index.ts) čte taky stav storu, a jakýkoli rozjezd těch dvou podmínek
  // je nekonečná smyčka `/` ↔ `/login`: guard by nás poslal sem, my zpátky na `/`.
  const freshDomainLogin = hasPendingCanonicalDomainLogin() && !canonicalDomainLoginSessionCsrf()
  if (!freshDomainLogin) await auth.refresh({ reuseDomainContext: true })
  // Sezení z hesla, které firma s vynuceným přihlášením přes organizaci odmítla,
  // je platné, ale nepoužitelné: automatický návrat by skončil ve smyčce.
  // Rozdělané přihlášení přes poskytovatele má přednost před starým sezením.
  if (!freshDomainLogin && auth.isAuthenticated && !ssoRequiredFromQuery && ssoTicket.value === null) {
    if (await finishDomainLoginIfNeeded()) return
    router.replace(postLoginTarget(auth.domainContext?.locked
      ? requestedDomainReturnPath()
      : requestedReturnPath('/')))
    return
  }
  if (auth.domainContext?.locked) {
    ssoTicket.value = null
    if (!portalLoggedOut.value) await startPortalLogin()
    return
  }
  if (ssoTicket.value === null && !hasPendingCanonicalDomainLogin() && demo?.auto_login && demo.email && demo.password && demoLoginCanRun()) {
    try {
      await auth.login(demo.email, demo.password)
      if (await finishDomainLoginIfNeeded()) return
      // I demo musí doručit na adresu, na kterou člověk klikl — jinak je
      // odkaz do dema k ničemu právě tam, kde se ukazuje konkrétní obrazovka.
      router.replace(postLoginTarget(requestedReturnPath('/')))
      return
    } catch {
      error.value = t('auth.demo_login_failed')
    }
  }
  if (auth.setupStatus?.captcha.provider === 'turnstile') {
    captchaSiteKey.value = auth.setupStatus.captcha.site_key
    captchaScriptUrl.value = auth.setupStatus.captcha.script_url
    captchaRequired.value = true
    // Render hned po mountu — captcha vždy aktivní, Cloudflare sám rozhodne.
    await nextTick()
    if (turnstileEl.value) {
      // Přiřaď DOM element do composable a render widget
      turnstile.containerRef.value = turnstileEl.value
      await turnstile.render(captchaSiteKey.value, captchaScriptUrl.value, 'login')
    }
  }
  if (ssoTicket.value !== null) await submit()
})

/**
 * Kam po úspěšném přihlášení. Vynucené MFA má přednost před vším ostatním.
 *
 * Dobrovolná nabídka (`should_offer_mfa`) se ukáže jen na canonical doméně: na
 * vlastní klientské doméně vede /setup-mfa přes handoff zpět na canonical login
 * (WebAuthn ceremony nesmí běžet na cizím originu), a to je na pouhou nabídku
 * nepřiměřené. Nabídka nezmizí — server ji drží, dokud ji uživatel neodmítne.
 * Přihlášení z mobilní aplikace nabídku přeskočí a vrátí se do aplikace.
 */
function postLoginTarget(fallback: string): string {
  const mobile = mobileLoginTarget(fallback, auth.mustSetupMfa || auth.mustSetupTotp)
  if (mobile !== null) return mobile
  if (!auth.domainContext?.locked && !auth.isInstanceAdmin && isMyeetCheckoutReturn(fallback)) {
    return auth.mustSetupMfa || auth.mustSetupTotp
      ? `/setup-mfa?${new URLSearchParams({ return_to: fallback })}`
      : fallback
  }
  if (!auth.domainContext?.locked && !auth.isInstanceAdmin && isPosReturn(fallback)) {
    return auth.mustSetupMfa || auth.mustSetupTotp || auth.shouldOfferMfa
      ? `/setup-mfa?${new URLSearchParams({ return_to: fallback })}`
      : fallback
  }
  if (auth.isInstanceAdmin && !auth.mustSetupMfa && !auth.mustSetupTotp && !auth.shouldOfferMfa) return '/instance-admin'
  if (auth.mustSetupMfa || auth.mustSetupTotp) return '/setup-mfa'
  if (auth.domainContext?.locked) return fallback
  return auth.shouldOfferMfa ? '/setup-mfa' : fallback
}

async function startPortalLogin(): Promise<void> {
  if (domainLoginBusy.value) return
  domainLoginBusy.value = true
  error.value = ''
  try {
    await beginDomainLogin(requestedDomainReturnPath(), requestedDomainHandoffPath() ?? undefined)
  } catch (e: any) {
    error.value = e?.response?.data?.error?.message || t('domain_login.start_failed')
  } finally {
    domainLoginBusy.value = false
  }
}

function requestedDomainReturnPath(): string {
  const candidate = route.query.return_to
  return isClientDomainAuthenticatedPath(candidate) ? candidate : '/portal'
}

/**
 * Kam se vrátit po přihlášení.
 *
 * Na zamčené zákaznické doméně rozhoduje auditovaný seznam klientských rout,
 * ne obecná kontrola cesty: `return_to` nesmí být cesta, kterou klientská
 * plocha neobsahuje.
 */
function requestedReturnPath(fallback: string): string {
  return auth.domainContext?.locked
    ? requestedDomainReturnPath()
    : safeReturnPath(route.query.return_to, fallback)
}

function requestedDomainHandoffPath(): string | null {
  const candidate = route.query.domain_handoff
  return typeof candidate === 'string' && clientDomainCanonicalHandoffPath(candidate) !== null
    ? candidate
    : null
}

function demoLoginCanRun(): boolean {
  const key = 'myinvoice.demo_auto_login_attempted'
  if (sessionStorage.getItem(key) === '1') return false
  sessionStorage.setItem(key, '1')
  return auth.setupStatus?.captcha.provider === 'none'
}

async function finishDomainLoginIfNeeded(): Promise<boolean> {
  if (!hasPendingCanonicalDomainLogin()) return false
  const handoffPath = pendingCanonicalDomainLoginHandoff()
  if (auth.mustSetupMfa || auth.mustSetupTotp) {
    await router.replace(handoffPath?.startsWith('/setup-mfa') ? handoffPath : '/setup-mfa')
    return true
  }
  // Přihlášení, které tu existovalo už dřív, se vlastní doméně předá až po
  // kliknutí. Přihlášení v rámci tohoto toku je potvrzením samo o sobě.
  if (needsCanonicalDomainLoginConfirmation()) {
    await showDomainConfirmation()
    return true
  }
  if (auth.shouldOfferMfa && handoffPath === '/profile/password?tab=totp') {
    await router.replace('/setup-mfa?method=totp')
    return true
  }
  if (handoffPath !== null && !handoffPath.startsWith('/setup-mfa')) {
    await router.replace(handoffPath)
    return true
  }
  await completeCanonicalDomainLogin()
  return true
}

async function completeCanonicalDomainLogin(): Promise<void> {
  if (domainLoginBusy.value) return
  domainLoginBusy.value = true
  domainCleanupPending.value = hasPendingCanonicalDomainLoginCleanup()
  error.value = ''
  let confirmationRequired = false
  try {
    await authorizePendingDomainLogin()
  } catch (e: any) {
    confirmationRequired = isDomainLoginConfirmationRequired(e)
    domainCleanupPending.value = hasPendingCanonicalDomainLoginCleanup()
    if (!confirmationRequired) {
      error.value = domainCleanupPending.value
        ? t('domain_login.cleanup_failed')
        : e?.response?.data?.error?.message || t('domain_login.authorize_failed')
    }
  } finally {
    domainLoginBusy.value = false
  }
  // Server může potvrzení vyžádat i u session z tohoto toku, je-li starší
  // než požadavek (obnovený požadavek z portálu).
  if (confirmationRequired) await showDomainConfirmation()
}

async function showDomainConfirmation(): Promise<void> {
  if (domainLoginBusy.value) return
  domainLoginBusy.value = true
  domainConfirmationLoading.value = true
  error.value = ''
  try {
    domainConfirmation.value = await previewPendingDomainLogin()
  } catch (e: any) {
    domainConfirmation.value = null
    error.value = e?.response?.data?.error?.message || t('domain_login.authorize_failed')
  } finally {
    domainLoginBusy.value = false
    domainConfirmationLoading.value = false
  }
}

async function confirmDomainLogin(): Promise<void> {
  if (domainLoginBusy.value) return
  confirmPendingDomainLogin()
  domainConfirmation.value = null
  await finishDomainLoginIfNeeded()
}

async function cancelDomainLogin(): Promise<void> {
  if (domainLoginBusy.value) return
  domainLoginBusy.value = true
  error.value = ''
  try {
    await cancelPendingDomainLogin()
    domainConfirmation.value = null
    await router.replace('/')
  } catch {
    error.value = t('domain_login.cleanup_failed')
  } finally {
    domainLoginBusy.value = false
  }
}

async function submit() {
  if (passwordlessBusy.value) return
  // Guard: pokud captcha vyžadovaná a token chybí, nepouštět request.
  // (button má `:disabled` ale Enter v inputu submitne form i s disabled buttonem
  //  → bez tohoto guardu by 1. pokus šel s prázdným tokenem → 400 captcha_failed.)
  const ticket = ssoTicket.value?.ticket
  if (!ticket && captchaRequired.value && !turnstile.token.value) {
    error.value = t('auth.captcha_loading')
    return
  }
  error.value = ''
  otpInfo.value = ''
  mfaMethods.value = []
  try {
    await auth.login(
      ticket ? '' : email.value.trim(),
      ticket ? '' : password.value,
      ticket ? undefined : turnstile.token.value || undefined,
      totp.value || undefined,
      {
        emailOtp: emailOtp.value || undefined,
        recoveryCode: recoveryCode.value || undefined,
        rememberDevice: rememberDevice.value,
        ssoTicket: ticket,
      },
    )
    // Ruční přihlášení uspělo — počítadlo odrazů už nemá co hlídat.
    clearLoginBounces()
    if (await finishDomainLoginIfNeeded()) return
    router.push(postLoginTarget(loginReturnPath(auth.isClientRole ? '/portal' : '/')))
  } catch (e: any) {
    const code = e?.response?.data?.error?.code
    const msg  = e?.response?.data?.error?.message
    const data = e?.response?.data?.error
    if (code === 'totp_required') {
      // Seznam metod diktuje server podle uloženého stavu účtu. Passkey v něm
      // není: kdyby ji uživatel měl, dorazilo by `mfa_required`. Jediná metoda
      // = žádný mezikrok s výběrem, rovnou pole na kód.
      mfaMethods.value = Array.isArray(data?.methods) ? data.methods : ['totp']
      passkeyFlow.value = null
      totpRequired.value = true
      error.value = ''
      // Token byl spotřebovaný 1. pokusem (heslo OK, čekáme na TOTP).
      // Reset → fresh token pro další pokus s TOTP kódem (jinak by 2. submit
      // šel s already-consumed tokenem → captcha_failed → user musí submit 2x).
      turnstile.reset()
      focusField(totpInput)
    } else if (code === 'mfa_required') {
      mfaMethods.value = Array.isArray(data.methods) ? data.methods : ['passkey']
      passkeyFlow.value = {
        flowToken: data.flow_token,
        // markRaw: options nesmí být reaktivní Proxy — neklonují se mezi světy
        // a správci hesel na tom padají (viz plainJson v security/webauthn).
        publicKey: markRaw(data.public_key),
        methods: mfaMethods.value,
      }
      totpRequired.value = false
      error.value = ''
      // Turnstile se tu ZÁMĚRNĚ neresetuje: passkey verify captcha token nepoužívá
      // a re-render widgetu přebírá fokus dokumentu. Prohlížeč pak nad nezaostřenou
      // stránkou nevykreslí WebAuthn dialog a credentials.get() visí. Nový token
      // si vyžádá až cesta, která ho reálně potřebuje (TOTP fallback / další submit).
    } else if (code === 'email_otp_required') {
      // Heslo OK, user nemá TOTP → backend poslal kód na e-mail.
      emailOtpRequired.value = true
      error.value = ''
      otpEmailMasked.value = data?.email_masked || ''
      startCooldown(data?.cooldown_remaining ?? 0)
      turnstile.reset()
    } else if (code === 'invalid_email_otp') {
      emailOtp.value = ''
      error.value = msg || t('auth.email_otp_invalid')
      turnstile.reset()
    } else if (code === 'invalid_totp') {
      mfaMethods.value = Array.isArray(data?.methods) ? data.methods : ['totp']
      totp.value = ''
      error.value = msg || t('auth.totp_invalid')
      turnstile.reset()  // taky reset — token z předchozího pokusu už invalid
      focusField(totpInput)
    } else if (code === 'captcha_required') {
      captchaRequired.value = true
      error.value = t('auth.captcha_required')
    } else if (code === 'captcha_failed') {
      turnstile.reset()
      error.value = t('auth.captcha_failed')
    } else if (code === 'too_many_attempts') {
      error.value = msg || t('auth.too_many_attempts')
    } else if (code === 'sso_required') {
      if (ticket) cancelSsoTicket()
      ssoRequired.value = typeof data?.provider === 'string' && data.provider !== '' ? data.provider : 'entra'
      error.value = ''
      password.value = ''
      turnstile.reset()
    } else if (code === 'sso_flow_invalid' && ticket) {
      // Lístek vypršel nebo patří jinému prohlížeči: zpět na běžný formulář.
      cancelSsoTicket()
      error.value = t('sso.errors.sso_flow_invalid')
      turnstile.reset()
    } else {
      error.value = msg || t('auth.login_failed')
      turnstile.reset()
    }
  }
}

async function loginWithPasskey() {
  if (!passkeySupported || !auth.setupStatus?.passwordless_login_enabled || !passwordLoginVisible.value) return
  if (captchaRequired.value && !turnstile.token.value) {
    error.value = t('auth.captcha_loading')
    return
  }

  passwordlessBusy.value = true
  error.value = ''
  try {
    const flow = await authApi.passkeyLoginOptions(turnstile.token.value || undefined)
    const credential = await getCredential(flow.public_key)
    const result = await authApi.passkeyLoginVerify(flow.flow_token, credential)
    recordCanonicalDomainLoginSession(result.csrf_token)
    await auth.refresh()
    if (await finishDomainLoginIfNeeded()) return
    router.push(postLoginTarget(requestedReturnPath('/')))
  } catch (e: any) {
    const code = e?.response?.data?.error?.code
    if (code === 'captcha_failed') {
      error.value = t('auth.captcha_failed')
    } else if (code === 'too_many_attempts') {
      error.value = e?.response?.data?.error?.message || t('auth.too_many_attempts')
    } else if (code === 'sso_required') {
      const provider = e?.response?.data?.error?.provider
      ssoRequired.value = typeof provider === 'string' && provider !== '' ? provider : 'entra'
    } else {
      const ceremonyError = webAuthnErrorKey(e)
      error.value = ceremonyError !== null ? t(ceremonyError) : t('auth.passwordless_passkey_failed')
    }
  } finally {
    turnstile.reset()
    passwordlessBusy.value = false
  }
}

async function verifyPasskey() {
  if (!passkeyFlow.value || !passkeySupported) return
  const flow = passkeyFlow.value
  passkeyBusy.value = true
  error.value = ''
  try {
    const credential = await getCredential(flow.publicKey)
    const ticket = ssoTicket.value?.ticket
    const result = ticket
      ? await authApi.passkeyLoginVerify(flow.flowToken, credential, ticket)
      : await authApi.passkeyLoginVerify(flow.flowToken, credential)
    recordCanonicalDomainLoginSession(result.csrf_token)
    await auth.refresh()
    if (await finishDomainLoginIfNeeded()) return
    router.push(postLoginTarget(loginReturnPath('/')))
  } catch (e: any) {
    // Verify endpoint spotřebuje flow už při prvním pokusu. Po browser cancelu
    // jej také zahodíme, protože klient bezpečně nepozná, zda request odešel.
    // Další submit hesla proto vždy získá novou ceremony.
    passkeyFlow.value = null
    turnstile.reset()
    const ceremonyError = webAuthnErrorKey(e)
    error.value = ceremonyError !== null
      ? t(ceremonyError)
      : e?.response?.data?.error?.message || t('auth.passkey_failed')
  } finally {
    passkeyBusy.value = false
  }
}

function useRecoveryFallback() {
  // Stejně jako u TOTP: rozpracovaná ceremony nesmí držet submit disabled.
  cancelActiveWebAuthnCeremony()
  passkeyFlow.value = null
  totpRequired.value = false
  recoveryRequired.value = true
  error.value = ''
  turnstile.reset()
  focusField(recoveryInput)
}

function useTotpFallback() {
  // TOTP dokončuje původní heslový login request. Aktivní passkey flow nesmí
  // držet submit disabled; nevyužitá ceremony pouze krátce expiruje na serveru.
  cancelActiveWebAuthnCeremony()
  passkeyFlow.value = null
  totpRequired.value = true
  error.value = ''
  // Teprve tady je nový captcha token potřeba — další submit půjde s heslem.
  turnstile.reset()
  focusField(totpInput)
}

// Poslat e-mailový kód znovu. Re-submitne heslo s resend_otp=1; backend pošle
// nový kód (s cooldownem) a vrátí znovu email_otp_required.
async function resendCode() {
  if (otpResendCooldown.value > 0) return
  error.value = ''
  otpInfo.value = ''
  const ticket = ssoTicket.value?.ticket
  try {
    await auth.login(
      ticket ? '' : email.value.trim(),
      ticket ? '' : password.value,
      ticket ? undefined : turnstile.token.value || undefined,
      undefined,
      { resendOtp: true, ssoTicket: ticket },
    )
    // Úspěch by tu být neměl (kód je vyžadovaný), ale pro jistotu:
    router.push(postLoginTarget(loginReturnPath('/')))
  } catch (e: any) {
    const data = e?.response?.data?.error
    if (data?.code === 'email_otp_required') {
      startCooldown(data?.cooldown_remaining ?? 0)
      if (data?.otp_sent) otpInfo.value = t('auth.email_otp_sent')
      turnstile.reset()
    } else {
      error.value = data?.message || t('auth.login_failed')
      turnstile.reset()
    }
  }
}
</script>

<template>
  <AppShell :title="loginTitle">
    <div class="w-full max-w-sm">
      <MaintenanceNoticeBanner />
      <div class="bg-surface border border-neutral-200 rounded-lg shadow-sm p-6">
        <h2 class="text-xl font-semibold mb-1">{{ loginTitle }}</h2>
        <p class="text-sm text-neutral-500 mb-6">{{ t(posLogin ? 'pos.login_subtitle' : 'auth.login_subtitle') }}</p>

        <div v-if="sessionSuperseded" role="status" class="mb-5 rounded-md border border-warning-500/40 bg-warning-50 px-3 py-2 text-sm text-warning-700">
          {{ t('auth.session_superseded') }}
        </div>

        <div v-if="auth.isDemo" class="mb-5 rounded-md border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-800">
          {{ t('auth.demo_login_hint') }}
        </div>

        <div v-if="auth.domainContext?.locked" class="space-y-4">
          <p v-if="portalLoggedOut" role="status" class="text-sm text-neutral-600">{{ t('domain_login.logged_out') }}</p>
          <div v-if="error" role="alert" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ error }}</div>
          <div class="flex flex-wrap">
            <button type="button" :class="[BTN_BASE, FILLED.primary]" :disabled="domainLoginBusy" @click="startPortalLogin">
              <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" /></svg>
              {{ t('auth.login') }}
            </button>
          </div>
        </div>
        <p v-else-if="domainConfirmationLoading" role="status" class="text-sm text-neutral-600">{{ t('domain_login.confirm_loading') }}</p>
        <div v-else-if="domainConfirmation" class="space-y-4" data-testid="domain-login-confirmation">
          <h3 class="text-base font-semibold">{{ t('domain_login.confirm_title') }}</h3>
          <p class="text-sm text-neutral-700">{{ t('domain_login.confirm_intro') }}</p>
          <dl class="rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm space-y-2">
            <div>
              <dt class="text-xs text-neutral-500">{{ t('domain_login.confirm_hostname') }}</dt>
              <dd class="font-mono font-semibold break-all" data-testid="domain-login-hostname">{{ domainConfirmation.target_hostname }}</dd>
            </div>
            <div v-if="domainConfirmation.supplier_name">
              <dt class="text-xs text-neutral-500">{{ t('domain_login.confirm_company') }}</dt>
              <dd class="font-semibold break-words" data-testid="domain-login-company">{{ domainConfirmation.supplier_name }}</dd>
            </div>
          </dl>
          <p class="text-sm text-warning-700">{{ t('domain_login.confirm_warning') }}</p>
          <div v-if="error" role="alert" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">{{ error }}</div>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="[BTN_BASE, FILLED.primary]" :disabled="domainLoginBusy" data-testid="domain-login-continue" @click="confirmDomainLogin">
              <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" /></svg>
              {{ t('domain_login.confirm_continue') }}
            </button>
            <button type="button" :class="[BTN_BASE, OUTLINE.neutral]" :disabled="domainLoginBusy" data-testid="domain-login-cancel" @click="cancelDomainLogin">
              {{ t('domain_login.confirm_cancel') }}
            </button>
          </div>
        </div>
        <div v-else-if="domainCleanupPending" class="space-y-4">
          <p role="alert" class="text-sm text-danger-600">{{ error }}</p>
          <div class="flex flex-wrap">
            <button type="button" :class="[BTN_BASE, FILLED.primary]" :disabled="domainLoginBusy" @click="completeCanonicalDomainLogin">
              <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
              {{ t('common.retry') }}
            </button>
          </div>
        </div>
        <form v-else @submit.prevent="submit" class="space-y-4">
          <div v-if="ssoRequired" role="status" data-testid="sso-required"
               class="rounded-md border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-800">
            {{ t('sso.required_notice') }}
          </div>
          <div v-if="ssoErrorMessage" role="alert" data-testid="sso-error"
               class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
            {{ ssoErrorMessage }}
          </div>
          <div v-if="ssoTicket" role="status" data-testid="sso-ticket"
               class="rounded-md border border-primary-200 bg-primary-50 px-3 py-2 text-sm text-primary-800 flex flex-wrap items-center justify-between gap-2">
            <span class="inline-flex items-center gap-2">
              <SsoProviderLogo :provider="ssoTicket.provider" />
              {{ t('sso.ticket_notice', { provider: ssoTicketLabel }) }}
            </span>
            <button type="button" :class="[BTN_BASE, OUTLINE.neutral]" data-testid="sso-ticket-cancel"
                    :disabled="auth.loading || passkeyBusy" @click="cancelSsoTicket">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x" /></svg>
              {{ t('sso.ticket_cancel') }}
            </button>
          </div>
          <div v-if="ssoButtons.length > 0 && !secondFactorPending && !ssoTicket" class="flex flex-col gap-3" data-testid="sso-login">
            <button v-for="provider in ssoButtons" :key="provider.id" type="button"
                    :class="ssoButtonClass(provider.id, provider.id === ssoRequired)"
                    :data-testid="`sso-login-${provider.id}`"
                    @click="startSsoLogin(provider.id)">
              <SsoProviderLogo :provider="provider.id" />
              {{ t('sso.login_with', { provider: provider.label }) }}
            </button>
            <div v-if="!auth.setupStatus?.passwordless_login_enabled && passwordLoginVisible" class="flex items-center gap-3" aria-hidden="true">
              <span class="h-px flex-1 bg-neutral-200"></span>
              <span class="text-xs text-neutral-500">{{ t('auth.or_password_login') }}</span>
              <span class="h-px flex-1 bg-neutral-200"></span>
            </div>
          </div>
          <div v-if="auth.setupStatus?.passwordless_login_enabled && passwordLoginVisible && !secondFactorPending && !ssoTicket" class="space-y-3">
            <button
              v-if="passkeySupported"
              type="button"
              :disabled="passwordlessBusy || auth.loading || (captchaRequired && !turnstile.token.value)"
              autofocus
              class="w-full h-10 bg-primary-600 hover:bg-primary-700 active:bg-primary-800 disabled:bg-neutral-300 disabled:cursor-not-allowed text-white font-medium rounded-md transition"
              :class="{ 'min-h-12': posLogin }"
              @click="loginWithPasskey"
            >
              {{ passwordlessBusy ? t('auth.passkey_verifying') : t('auth.passwordless_passkey_login') }}
            </button>
            <p v-if="passkeySupported" class="text-xs text-neutral-500 text-center">
              {{ t('auth.passwordless_passkey_hint') }}
            </p>
            <p v-else class="text-sm text-warning-700">
              {{ t('auth.passwordless_passkey_unsupported') }}
            </p>
            <div class="flex items-center gap-3" aria-hidden="true">
              <span class="h-px flex-1 bg-neutral-200"></span>
              <span class="text-xs text-neutral-500">{{ t('auth.or_password_login') }}</span>
              <span class="h-px flex-1 bg-neutral-200"></span>
            </div>
          </div>

          <template v-if="!ssoTicket && passwordLoginVisible">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('auth.email') }}</label>
            <input
              v-model="email"
              type="email"
              :autocomplete="posLogin ? 'username' : 'email'"
              :class="{ 'min-h-12': posLogin }"
              required
              :autofocus="!auth.setupStatus?.passwordless_login_enabled"
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"
            />
          </div>

          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('auth.password') }}</label>
            <input
              v-model="password"
              type="password"
              autocomplete="current-password"
              :class="{ 'min-h-12': posLogin }"
              required
              class="w-full h-10 px-3 border border-neutral-300 rounded-md focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"
            />
          </div>
          </template>

          <div v-if="totpRequired">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('auth.totp_code') }}</label>
            <input
              ref="totpInput"
              v-model="totp"
              type="text"
              inputmode="numeric"
              autocomplete="one-time-code"
              maxlength="6"
              pattern="\d{6}"
              placeholder="000000"
              autofocus
              class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-lg tracking-widest text-center focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"
            />
            <p class="text-xs text-neutral-500 mt-1">{{ t('auth.totp_hint') }}</p>
          </div>

          <div v-if="recoveryRequired">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('auth.recovery_code') }}</label>
            <input
              ref="recoveryInput"
              v-model="recoveryCode"
              type="text"
              autocomplete="one-time-code"
              maxlength="16"
              placeholder="XXXXX-XXXXX"
              autofocus
              class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono tracking-widest text-center focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"
            />
            <p class="text-xs text-neutral-500 mt-1">{{ t('auth.recovery_hint') }}</p>
          </div>

          <div v-if="passkeyFlow || canUseTotpFallback || canUseRecovery"
               class="rounded-md border border-primary-500/40 bg-primary-50 p-3 space-y-2">
            <template v-if="passkeyFlow">
              <button v-if="passkeySupported" type="button" @click="verifyPasskey" :disabled="passkeyBusy"
                      class="w-full h-10 bg-primary-600 hover:bg-primary-700 disabled:bg-neutral-300 text-white font-medium rounded-md">
                {{ passkeyBusy ? t('auth.passkey_verifying') : t('auth.passkey_login') }}
              </button>
              <p v-else class="text-sm text-warning-700">
                {{ t('auth.passkey_unsupported_recovery') }}
              </p>
            </template>
            <button v-if="canUseTotpFallback" type="button" @click="useTotpFallback"
                    class="w-full text-sm text-primary-700 hover:underline">
              {{ t('auth.use_totp_instead') }}
            </button>
            <button v-if="canUseRecovery" type="button" @click="useRecoveryFallback"
                    class="w-full text-sm text-primary-700 hover:underline">
              {{ t('auth.use_recovery_instead') }}
            </button>
          </div>

          <div v-if="emailOtpRequired">
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('auth.email_otp_code') }}</label>
            <input
              v-model="emailOtp"
              type="text"
              inputmode="numeric"
              autocomplete="one-time-code"
              maxlength="6"
              pattern="\d{6}"
              placeholder="000000"
              autofocus
              class="w-full h-10 px-3 border border-neutral-300 rounded-md font-mono text-lg tracking-widest text-center focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500 outline-none"
            />
            <p class="text-xs text-neutral-500 mt-1">{{ t('auth.email_otp_hint', { email: otpEmailMasked }) }}</p>

            <label class="flex items-center gap-2 mt-3 text-sm text-neutral-700 cursor-pointer select-none">
              <input v-model="rememberDevice" type="checkbox" class="rounded border-neutral-300 text-primary-600 focus:ring-primary-500/20" />
              {{ t('auth.remember_device', { days: REMEMBER_DAYS }) }}
            </label>

            <div class="mt-2">
              <button
                type="button"
                :disabled="otpResendCooldown > 0"
                @click="resendCode"
                class="text-sm text-primary-600 hover:underline disabled:text-neutral-400 disabled:no-underline disabled:cursor-not-allowed"
              >
                {{ otpResendCooldown > 0 ? t('auth.resend_in', { s: otpResendCooldown }) : t('auth.resend_code') }}
              </button>
            </div>

            <p v-if="otpInfo" class="text-xs text-success-600 mt-1">{{ otpInfo }}</p>
          </div>

          <!-- Turnstile container — vždy v DOM. Lokální template ref + watch
               v setup, který přiřadí do composable a vyrenderuje widget. -->
          <div v-show="captchaRequired && !ssoTicket && passwordLoginVisible" class="flex justify-center py-2">
            <div ref="turnstileEl"></div>
          </div>

          <div v-if="error" class="rounded-md bg-danger-50 border border-danger-500/40 px-3 py-2 text-sm text-danger-500">
            {{ error }}
          </div>

          <button
            v-if="passwordLoginVisible || ssoTicket"
            type="submit"
            :disabled="auth.loading || passwordlessBusy || !!passkeyFlow || (!ssoTicket && captchaRequired && !turnstile.token.value)"
            :class="{ 'min-h-12': posLogin }"
            class="w-full h-10 bg-primary-600 hover:bg-primary-700 active:bg-primary-800 disabled:bg-neutral-300 disabled:cursor-not-allowed text-white font-medium rounded-md transition"
          >
            {{ auth.loading ? '…' : t('auth.login') }}
          </button>

          <div v-if="!auth.isDemo && passwordLoginVisible" class="text-center pt-2">
            <router-link to="/forgot" class="text-sm text-primary-600 hover:underline">
              {{ t('auth.forgot') }}
            </router-link>
          </div>
        </form>
      </div>
    </div>
  </AppShell>
</template>
