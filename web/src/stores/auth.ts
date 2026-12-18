import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { authApi, type User, type SetupStatus, type SessionState, type DomainContext, type MyeetRenewalCompany } from '@/api/auth'
import { licenseApi, type LicenseSummary } from '@/api/license'
import { setCsrfToken, setDomainSupplierLock } from '@/api/client'
import { domainLoginRequestContext, setDomainLoginCanonicalOrigin } from '@/security/domainLoginContext'
import { markPortalLoggedOut } from '@/security/portalLogout'
import { clearTargetDomainLogin, recordCanonicalDomainLoginSession } from '@/security/domainLogin'
import { broadcastSessionEvent } from '@/security/sessionChannel'
import { rememberTotpEnrollment } from '@/security/totpEnrollment'
import { setOverdueIncludesToday } from '@/utils/invoiceOverdue'
import { getWindowSupplierScope } from '@/workspace/supplierContext'
import { clearVatReportPeriodSession } from '@/utils/vatReportPeriodSession'
import { clearPayrollPeriodSession } from '@/utils/payrollPeriodSession'
import { useSupplierStore } from './supplier'
import { accessLevelValue, type AccessLevel, type PermissionKey, type PermissionValue } from '@/security/permissions'
import { ssoEnforcementPolicy } from '@/security/oidc'
import { forgetSsoSession, rememberSsoSession, setSsoRenewalPolicy } from '@/security/ssoRenewal'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const csrfToken = ref<string>('')
  const setupStatus = ref<SetupStatus | null>(null)
  const allowedMfaMethods = ref<Array<'passkey' | 'totp'>>([])
  const requireMfa = ref(false)
  const loading = ref(false)
  const permissions = ref<Partial<Record<PermissionKey, PermissionValue>>>({})
  const permissionCatalogVersion = ref('')
  const permissionsLoading = ref(false)
  const license = ref<LicenseSummary | null>(null)
  // Fail-closed: dokud server výslovně nepotvrdí vývojovou instalaci, podává se
  // jen do produkce a výběr testovacího prostředí se nenabízí.
  const submissionTestEnvironmentAllowed = ref(false)
  // Web faktura je výchozí funkce; skrývá se jen na výslovné false ze serveru.
  const invoicePublicLinksEnabled = ref(true)
  const saveAndPostEnabled = ref(false)
  const scheduledPohodaExportEnabled = ref(false)
  const myeetCompanyBlocked = ref(false)
  const myeetRenewalCompanies = ref<MyeetRenewalCompany[]>([])
  const profilePayrollModuleDisabled = ref(false)
  const stockModuleDisabled = ref(false)
  const crossSupplierCopyDisabled = ref(false)
  const lockedSession = ref<SessionState | null>(null)
  const profileHydrated = ref(false)
  const domainContext = ref<DomainContext | null>(null)
  let logoutRetryCsrfToken = ''
  let logoutPromise: Promise<void> | null = null
  let refreshGeneration = 0
  let activeDomainLoginRequest: string | null = null

  function prepareDomainLogin() {
    const context = domainLoginRequestContext()
    const request = context ? `${context.requestToken}:${context.state}` : null
    if (request === activeDomainLoginRequest) return false
    activeDomainLoginRequest = request
    clearPrivateState()
    return true
  }

  const isAuthenticated = computed(() => user.value !== null)
  const needsSetup = computed(() => setupStatus.value?.needs_setup === true)
  const isDemo = computed(() => setupStatus.value?.demo?.enabled === true)
  // Spravovaná instalace (H-02). Fail-open na `false` je tu správně: zámek drží
  // backend a UI podle tohohle příznaku jen VYSVĚTLUJE, proč akce není. Kdyby
  // se fail-closed tvářilo jako spravované, self-hosted instalace by přišla
  // o tlačítko Aktualizovat vždycky, když setup-status ještě nedorazil.
  const isManagedInstallation = computed(() => setupStatus.value?.managed === true)
  // Vynucený silný poskytovatel řídí druhý faktor sám: místní MFA se pak
  // nezřizuje, ani povinně, ani nabídkou.
  const localMfaApplies = computed(() => !ssoEnforcementPolicy(setupStatus.value).strong)
  const mustSetupTotp = computed(() => localMfaApplies.value && user.value?.must_setup_totp === true)
  const mustSetupMfa = computed(() => localMfaApplies.value && user.value?.must_setup_mfa === true)
  // Dobrovolná nabídka MFA. Na rozdíl od `mustSetupMfa` NIC neblokuje — router
  // podle ní jen otevře /setup-mfa tomu, kdo tam přijde po přihlášení. Fail-closed
  // na `false`: dokud server nabídku nepotvrdí, nikoho nikam neposíláme.
  const shouldOfferMfa = computed(() => localMfaApplies.value && user.value?.should_offer_mfa === true)
  // Session ze záložního kódu, ve které si uživatel ještě nezřídil nový faktor.
  // Banner po přihlášení podle ní vede k obnově a nedá se pro tuto session zavřít.
  const recoveryLoginPending = computed(() => localMfaApplies.value
    && user.value?.recovery_login != null
    && user.value.recovery_login.factor_restored !== true)
  // Účet s MFA má nejvýš tři nepoužité záložní kódy (včetně žádného).
  const recoveryCodesLow = computed(() => localMfaApplies.value && user.value?.recovery_codes_low === true)
  const hasCommercialFeatures = computed(() => license.value?.commercial_features !== false)
  const payrollModuleDisabled = computed(() =>
    setupStatus.value?.payroll_module_available === false || profilePayrollModuleDisabled.value)
  const hasPayrollFeatures = computed(() => !payrollModuleDisabled.value && license.value?.payroll_features === true)
  // ⚠️ Odemyká placené moduly TARIF? Bez toho obrazovka nerozliší „licence
  // propadla, zaplaťte" od „tenhle tarif to nikdy neměl" — a bezplatnému
  // tarifu nabízí zaplatit něco, co má zaplacené. Fail-open na `true` je
  // tady správně: starší token pole nenese a všechny takové licence jsou placené.
  const tierUnlocksCommercial = computed(() => license.value?.tier_commercial !== false)
  /** Proč nejde přidat dalšího zapisujícího uživatele. `null` = jde to. */
  const newUserBlocked = computed(() => license.value?.new_user_blocked ?? null)

  // Vlastní domény jsou opt-in v cfg.php. Než dorazí domain-context, tváříme
  // se jako vypnuté — plocha se raději objeví pozdě než nabídne to, co
  // backend stejně odmítne 404.
  const domainsFeatureEnabled = computed(() => domainContext.value?.feature_enabled === true)

  const isInstanceAdmin = computed(() => user.value?.is_instance_admin === true
    || user.value?.role?.type === 'instance_admin' || user.value?.role?.system_key === 'instance_admin')
  const isSuperadmin = computed(() => user.value?.is_superadmin === true)
  const isAdminPlusRole = computed(() => user.value?.is_superadmin !== true && (
    user.value?.can_create_supplier === true
    || (user.value?.can_create_supplier === undefined && user.value?.role?.system_key === 'admin_plus')
  ))
  const isCompanyAdminRole = computed(() => isSuperadmin.value
    || ['admin', 'admin_plus'].includes(user.value?.role?.system_key ?? ''))
  const isClientRole = computed(() => user.value?.role?.type === 'client')
  // Systémová role „účetní" — mění jen výchozí pořadí sekcí v menu, ne oprávnění.
  const isAccountantRole = computed(() => user.value?.role?.system_key === 'accountant')

  function can(permission: PermissionKey, level: AccessLevel = 'read'): boolean {
    if (permissionsLoading.value && !profileHydrated.value) return false
    if (payrollModuleDisabled.value && (permission === 'payroll' || permission.startsWith('payroll.'))) return false
    if (isSuperadmin.value) return true
    return (permissions.value[permission] ?? 0) >= accessLevelValue[level]
  }
  function canRead(permission: PermissionKey): boolean { return can(permission, 'read') }
  function canWrite(permission: PermissionKey): boolean { return can(permission, 'write') }
  const canManageWebhooks = computed(() => isCompanyAdminRole.value && canWrite('settings.company.write'))
  function clearPermissions(): void {
    permissions.value = {}
    permissionCatalogVersion.value = ''
  }

  async function loadSetupStatus() {
    setupStatus.value = await authApi.setupStatus()
    setOverdueIncludesToday(setupStatus.value.overdue_includes_today === true)
    setSsoRenewalPolicy(setupStatus.value)
    return setupStatus.value
  }

  async function fetchSetupStatus() {
    const status = await loadSetupStatus()
    // Na úplně čerstvé instalaci ještě nemusí existovat tabulka domén a setup
    // záměr schválně povoluje přístup i z LAN hostname odlišného od app.url.
    // Tenant kontext proto načítáme až po dokončení prvotního setupu.
    if (!status.needs_setup) {
      await fetchDomainContext()
    } else {
      domainContext.value = null
      setDomainSupplierLock(null)
    }
    return status
  }

  async function bootstrapWorkspace() {
    await Promise.allSettled([loadSetupStatus(), refresh()])
  }

  async function fetchDomainContext() {
    const context = await authApi.domainContext()
    applyDomainContext(context)
    return context
  }

  function applyDomainContext(context: DomainContext) {
    setDomainLoginCanonicalOrigin(context.mode === 'canonical')
    domainContext.value = context
    setDomainSupplierLock(context.locked ? context.supplier_id : null)
  }

  function setSessionCsrfToken(token: string) {
    csrfToken.value = token
    setCsrfToken(token || null)
    if (token) logoutRetryCsrfToken = ''
  }

  function setMfaPolicy(required: boolean, methods: Array<'passkey' | 'totp'>) {
    requireMfa.value = required
    allowedMfaMethods.value = methods
  }

  async function refreshManagedLicense(signal: AbortSignal) {
    const generation = refreshGeneration
    const previous = license.value
    const summary = await licenseApi.managedSummary(signal)
    if (!signal.aborted && !permissionsLoading.value && generation === refreshGeneration && previous === license.value) {
      license.value = summary
    }
  }

  async function refresh({ reuseDomainContext = false, suppressLoginRedirect = false } = {}) {
    const generation = ++refreshGeneration
    permissionsLoading.value = true
    try {
      const context = (reuseDomainContext && domainContext.value) || await authApi.domainContext()
      if (generation !== refreshGeneration) return false
      applyDomainContext(context)
      const data = await authApi.me(suppressLoginRedirect)
      if (generation !== refreshGeneration) return false
      user.value = data.user
      setSessionCsrfToken(data.csrf_token)
      setMfaPolicy(data.require_mfa, data.allowed_mfa_methods)
      permissions.value = data.permissions || {}
      permissionCatalogVersion.value = data.permission_catalog_version || ''
      license.value = data.license || null
      rememberSsoSession(data.sso_session, data.server_time)
      submissionTestEnvironmentAllowed.value = data.submission_test_environment_allowed === true
      invoicePublicLinksEnabled.value = data.invoice_public_links_enabled !== false
      saveAndPostEnabled.value = data.save_and_post_enabled === true
      scheduledPohodaExportEnabled.value = data.scheduled_pohoda_export_enabled === true
      myeetCompanyBlocked.value = data.myeet_company_blocked === true
      myeetRenewalCompanies.value = data.myeet_renewal_companies ?? []
      profilePayrollModuleDisabled.value = data.payroll_module_available === false
      stockModuleDisabled.value = data.stock_module_available === false
      crossSupplierCopyDisabled.value = data.cross_supplier_copy_available === false
      lockedSession.value = null
      profileHydrated.value = true
      domainContext.value = data.domain_context && domainContext.value
        ? { ...domainContext.value, ...data.domain_context }
        : data.domain_context || domainContext.value
      setDomainSupplierLock(domainContext.value?.locked ? domainContext.value.supplier_id : null)
      useSupplierStore().setAvailable(
        data.suppliers || [],
        data.current_supplier_id || 0,
        domainContext.value?.locked === true,
      )
      return true
    } catch (error: any) {
      if (generation !== refreshGeneration) return false
      if (error?.response?.status === 423
          && error?.response?.data?.error?.code === 'session_locked') {
        try {
          const session = await authApi.sessionStatus()
          if (generation !== refreshGeneration) return false
          if (session.session_state === 'locked') {
            user.value = session.user
            setSessionCsrfToken(session.csrf_token)
            lockedSession.value = session
            profileHydrated.value = false
            clearPermissions()
            return true
          }
        } catch {
          if (generation !== refreshGeneration) return false
          if (user.value !== null) return false
        }
      }
      if (!error?.response && user.value !== null) return false
      user.value = null
      clearPermissions()
      setSessionCsrfToken('')
      setMfaPolicy(false, [])
      license.value = null
      myeetCompanyBlocked.value = false
      myeetRenewalCompanies.value = []
      lockedSession.value = null
      profileHydrated.value = false
      useSupplierStore().setAvailable([], 0, domainContext.value?.locked === true)
      return false
    } finally {
      if (generation === refreshGeneration) permissionsLoading.value = false
    }
  }

  async function login(
    email: string,
    password: string,
    captchaToken?: string,
    totp?: string,
    opts?: { emailOtp?: string; rememberDevice?: boolean; resendOtp?: boolean; recoveryCode?: string; ssoTicket?: string },
  ) {
    ++refreshGeneration
    permissionsLoading.value = false
    rememberTotpEnrollment(null)
    loading.value = true
    try {
      // Lístek od poskytovatele nahrazuje e-mail, heslo i captchu.
      const credentials = opts?.ssoTicket
        ? { sso_ticket: opts.ssoTicket }
        : { email, password, cf_turnstile_response: captchaToken }
      const data = await authApi.login({
        ...credentials,
        totp: totp || undefined,
        recovery_code: opts?.recoveryCode || undefined,
        email_otp: opts?.emailOtp || undefined,
        remember_device: opts?.rememberDevice || undefined,
        resend_otp: opts?.resendOtp || undefined,
      })
      recordCanonicalDomainLoginSession(data.csrf_token)
      user.value = data.user
      setSessionCsrfToken(data.csrf_token)
      setMfaPolicy(data.require_mfa, data.allowed_mfa_methods)
      lockedSession.value = null
      profileHydrated.value = false
      if (isDemo.value && !domainLoginRequestContext() && !getWindowSupplierScope()) localStorage.removeItem('myinvoice.current_supplier_id')
      // Po loginu načti suppliery (login response je nemá, /me je vrátí)
      await refresh()
      rememberTotpEnrollment(data.totp_enrollment_token, user.value?.id)
      return data.user
    } finally {
      loading.value = false
    }
  }

  function clearPrivateState() {
    clearVatReportPeriodSession()
    clearPayrollPeriodSession()
    ++refreshGeneration
    permissionsLoading.value = false
    rememberTotpEnrollment(null)
    user.value = null
    csrfToken.value = ''
    setCsrfToken(null)
    setMfaPolicy(false, [])
    lockedSession.value = null
    profileHydrated.value = false
    license.value = null
    myeetCompanyBlocked.value = false
    myeetRenewalCompanies.value = []
    clearPermissions()
    useSupplierStore().setAvailable([], 0, domainContext.value?.locked === true)
  }

  async function performLogout() {
    const requestCsrfToken = logoutRetryCsrfToken || csrfToken.value
    if (requestCsrfToken) setCsrfToken(requestCsrfToken)

    forgetSsoSession()
    try {
      await authApi.logout()
      logoutRetryCsrfToken = ''
      if (domainContext.value?.locked) {
        markPortalLoggedOut()
        clearTargetDomainLogin()
      }
      broadcastSessionEvent('logout')
    } catch (error) {
      logoutRetryCsrfToken = requestCsrfToken
      throw error
    } finally {
      clearPrivateState()
    }
  }

  function logout(): Promise<void> {
    if (logoutPromise) return logoutPromise

    ++refreshGeneration
    permissionsLoading.value = false
    const pending = performLogout()
    logoutPromise = pending
    void pending.then(
      () => {
        if (logoutPromise === pending) logoutPromise = null
      },
      () => {
        if (logoutPromise === pending) logoutPromise = null
      },
    )
    return pending
  }

  function setLockedSession(session: SessionState | null) {
    if (session !== null) {
      ++refreshGeneration
      permissionsLoading.value = false
    }
    lockedSession.value = session
  }

  return {
    user,
    csrfToken,
    setupStatus,
    allowedMfaMethods,
    requireMfa,
    loading,
    license,
    submissionTestEnvironmentAllowed,
    invoicePublicLinksEnabled,
    saveAndPostEnabled,
    scheduledPohodaExportEnabled,
    myeetCompanyBlocked,
    myeetRenewalCompanies,
    lockedSession,
    profileHydrated,
    domainContext,
    domainsFeatureEnabled,
    isAuthenticated,
    needsSetup,
    isDemo,
    isManagedInstallation,
    mustSetupTotp,
    mustSetupMfa,
    shouldOfferMfa,
    recoveryLoginPending,
    recoveryCodesLow,
    hasCommercialFeatures,
    payrollModuleDisabled,
    stockModuleDisabled,
    crossSupplierCopyDisabled,
    hasPayrollFeatures,
    tierUnlocksCommercial,
    newUserBlocked,
    permissions,
    permissionCatalogVersion,
    permissionsLoading,
    isSuperadmin,
    isInstanceAdmin,
    isAdminPlusRole,
    isCompanyAdminRole,
    canManageWebhooks,
    isClientRole,
    isAccountantRole,
    can,
    canRead,
    canWrite,
    clearPermissions,
    prepareDomainLogin,
    fetchSetupStatus,
    bootstrapWorkspace,
    fetchDomainContext,
    setSessionCsrfToken,
    setMfaPolicy,
    setLockedSession,
    refreshManagedLicense,
    refresh,
    login,
    logout,
  }
})
