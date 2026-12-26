import { api, setCsrfToken } from './client'
import type { LicenseSummary } from './license'
import type { InvoiceRoundingMode } from './invoices'

export interface User {
  id: number
  email: string
  name: string
  role: RoleSummary
  is_superadmin: boolean
  is_instance_admin?: boolean
  can_create_supplier?: boolean
  locale: 'cs' | 'en'
  totp_enabled?: boolean
  must_setup_totp?: boolean
  mfa_enabled?: boolean
  mfa_methods?: Array<'passkey' | 'totp'>
  passkey_count?: number
  must_setup_mfa?: boolean
  /**
   * Protipól `must_setup_mfa` pro instalace, kde se MFA nevynucuje: server nabízí
   * zapnutí účtu bez jediného faktoru, dokud uživatel nabídku neodmítne. Nabídku
   * lze přeskočit — na rozdíl od `must_setup_mfa` nic neblokuje.
   */
  should_offer_mfa?: boolean
  /** Čím vznikla aktuální session (`password`, `passkey`, `totp`, `recovery`, `oidc:…`). */
  auth_method?: string | null
  /** Nepoužité záložní kódy; `null` u účtu bez MFA. */
  recovery_codes_remaining?: number | null
  /** Účet s MFA má nejvýš tři nepoužité záložní kódy (včetně žádného). */
  recovery_codes_low?: boolean
  /**
   * Session vznikla přihlášením záložním kódem. `factor_restored` = uživatel si
   * od té doby zřídil nový přístupový klíč nebo TOTP.
   */
  recovery_login?: { at: string | null; factor_restored: boolean } | null
}

export interface RoleSummary {
  id: number
  name: string
  type: 'superadmin' | 'staff' | 'client' | 'instance_admin'
  is_active?: boolean
  system_key?: string | null
}

export interface SupplierBrief {
  client_ai_extraction_enabled?: boolean
  client_ai_extraction_available?: boolean
  id: number
  company_name: string
  ic: string | null
  /** Identifikace firmy pro hlavičku Přehledu (IČ · DIČ · adresa na jednom řádku). */
  dic?: string | null
  street?: string
  city?: string
  zip?: string
  is_vat_payer: boolean
  /** Identifikovaná osoba (§ 6g–6l ZDPH, issue #94) — neplátce v tuzemsku
   *  s přeshraničními povinnostmi (RC faktury do EU, SHV, samovyměření). */
  is_identified: boolean
  /** Dodavatel je registrovaný v režimu One Stop Shop. */
  oss_enabled: boolean
  /** 'fo' = OSVČ (fyzická osoba), 'po' = s.r.o. (právnická osoba), null = nenastaveno. */
  taxpayer_type: 'fo' | 'po' | null
  default_hourly_rate?: number
  default_payment_due_days: number
  default_payment_due_unit: 'days' | 'month'
  /** Výchozí režim cen u nových faktur (false = bez DPH, true = ceny s DPH). */
  default_prices_include_vat: boolean
  /** Výchozí zaokrouhlení nových faktur (migrace 2031); `undefined` = starší backend. */
  default_rounding_mode?: InvoiceRoundingMode
  payment_gateway_name?: string | null
  /** Vyúčtování s výsledkem k vyplacení (migrace 1937): editor povolí zápornou fakturu. */
  allow_refund_invoices: boolean
  /** Nulová faktura (migrace 2541): editor povolí částku k úhradě 0. */
  allow_zero_invoices?: boolean
  /** Výkazy práce (rozpracované koncepty) na úvodní stránce, výchozí zapnuto. */
  dashboard_work_reports?: boolean
  /** Interní štítky na fakturách a šablonách pravidelné fakturace (migrace 2349), výchozí vypnuto. */
  tags_enabled?: boolean
  /** Interní poznámka vydané faktury (#389), výchozí vypnuto. */
  invoice_internal_note_enabled?: boolean
  /** Našeptávač dříve použitých popisů položek v editoru vystavené faktury (migrace 2480), výchozí vypnuto. */
  invoice_item_description_suggest?: boolean
  /** Rozpis slevy z ceníkové ceny na PDF (migrace 2035); editor podle ní ukáže u řádku pole „Sleva %". */
  work_report_display_options?: import('./invoices').WorkReportDisplayOptions
  invoice_pdf_show_line_discount?: boolean
  /** Výchozí „netisknout odběratele" na zjednodušeném dokladu (migrace 2037). */
  simplified_hide_customer_default?: boolean
  /** Zjednodušený doklad nejde vystavit s bankovním převodem (migrace 2538). */
  simplified_no_bank_transfer?: boolean
  /**
   * Výchozí poznámka pod položkami na nových dokladech (#79, migrace 1855) — editor
   * ji předvyplní podle jazyka dokladu. Chodí přes `/me`, protože editor faktury běží
   * i pod rolí bez `settings.company.write`, která na `/settings/supplier` nedosáhne.
   * `undefined` = starší backend bez polí.
   */
  default_note_below_items_enabled?: boolean
  default_note_below_items_cs?: string | null
  default_note_below_items_en?: string | null
  /** Posílá dodavatel automatické upomínky? Když ne, per-faktura přepínač se v editoru skryje. */
  auto_send_reminders: boolean
  /** Děkovný e-mail za úhradu (issue #57) — řídí checkbox v mark-paid modalu. */
  payment_thanks_enabled: boolean
  payment_thanks_default_checked: boolean
  /** Režim účetnictví (Epic F1). 'double_entry' zpřístupní účetní UI (deník, osnova, období). */
  accounting_mode?: 'tax_evidence' | 'double_entry'
  accounting_framework?: 'cz_500' | 'cz_504'
  /** Profil podle právní formy (`LegalFormProfileRecommendation`); `undefined` = starší backend. */
  entity_profile?: 'nonprofit' | 'svj' | 'unknown'
  /** Měsíc začátku účetního roku (1 = kalendářní rok, 2–12 = hospodářský rok; migrace 2003). */
  fiscal_year_start_month?: number
  /** Skladová evidence (Epic SKLAD) — gate sekce Sklad v menu + editorů. Funguje nezávisle na accounting_mode. */
  stock_enabled?: boolean
  stock_fifo_from?: string | null
  stock_fifo_accounting_from?: string | null
  /** Konec ochranné lhůty MyEET jen pro čtení (unix čas); `null` = firma v lhůtě není. */
  myeet_readonly_until?: number | null
  /** Firma → Dimenze zapnuté (opt-in, migrace 1860) — bez něj se dimenze nikde neukazují. */
  dimensions_enabled?: boolean
  /**
   * „Vést účetnictví" (migrace 1179) — firemní opt-out účetní nadstavby. `false` schová
   * účetní sekce z menu stejně jako chybějící licence; fakturace, DPH a sklad zůstávají.
   * `undefined` = zapnuto (starší backend bez pole). Na licenci nemá vliv.
   */
  accounting_enabled?: boolean
  /** „Vést mzdy" — výchozí true; false skryje mzdový modul pro tuto firmu. */
  payroll_enabled?: boolean
}

export interface SsoProvider {
  id: string
  label: string
  /**
   * Plné přihlášení včetně MFA u poskytovatele (Entra ID): smí potvrzovat citlivé
   * operace a firma ho může vynutit. Ostatní poskytovatelé jsou jen první faktor.
   */
  strong?: boolean
}

export interface SetupStatus {
  needs_setup: boolean
  version: string
  payroll_module_available?: boolean
  overdue_includes_today?: boolean
  /**
   * Spravovaná instalace — konfiguraci drží provozovatel, ne uživatel. Zamyká
   * self-update, adresu aplikace, vlastní SMTP transport, skenování adresářů
   * na serveru a vlastní domény. Backend to vynucuje sám; UI podle toho jen
   * POJMENUJE, proč akce chybí. `undefined` = starší backend bez pole.
   */
  managed?: boolean
  demo?: {
    enabled: boolean
    auto_login: boolean
    email: string
    password: string
  }
  passwordless_login_enabled: boolean
  /** Poskytovatelé identity (OpenID Connect); prázdné = přihlášení přes organizaci vypnuté. */
  sso_providers?: SsoProvider[]
  /**
   * Poskytovatel povinný pro celou instalaci. Heslo, passkey ani TOTP se pak
   * nepoužívají pro nikoho; citlivé operace ověřuje jen účet organizace.
   */
  sso_required_provider?: string | null
  /** Ohlášení plánované údržby. `undefined` = starší backend bez pole. */
  maintenance_notices?: import('@/api/maintenanceNotice').MaintenanceNotice[]
  captcha: {
    provider: 'turnstile' | 'none'
    site_key: string
    script_url: string
  }
}

export interface DomainContext {
  mode: 'canonical' | 'custom'
  hostname: string
  origin: string
  locked: boolean
  supplier_id: number | null
  purpose: 'portal' | 'public_links' | 'all' | null
  /** Vlastní domény jsou opt-in v cfg.php; vypnuté = správa domén se nenabízí. */
  feature_enabled?: boolean
  canonical_base_url?: string
  canonical_login_url?: string
}

export interface LoginPayload {
  email?: string
  password?: string
  /** Lístek z návratu od poskytovatele, který je jen prvním faktorem; nahrazuje e-mail a heslo. */
  sso_ticket?: string
  totp?: string
  email_otp?: string
  /** Záložní jednorázový kód — break-glass při ztraceném silném faktoru. */
  recovery_code?: string
  remember_device?: boolean
  resend_otp?: boolean
  cf_turnstile_response?: string
}

/** Stav sady záložních kódů. Kódy samotné server podruhé nevydá. */
export interface RecoveryCodeStatus {
  total: number
  remaining: number
  generated_at: string | null
  low: boolean
  batch_size: number
  /** Přihlášení záložním kódem za posledních `recent_window_days` dní. */
  recent_recovery_logins?: { count: number; last_at: string | null }
  recent_window_days?: number
  /** Klíč nepoužitý déle než tolik dní při přihlašování kódy UI označí jako zřejmě nefunkční. */
  stale_passkey_days?: number
}

export interface WebAuthnFlow {
  flow_token: string
  public_key: Record<string, any>
}

export interface SessionState {
  session_state: 'active' | 'locked'
  csrf_token: string
  server_time: string
  idle_expires_at: string | null
  lock_after_minutes: number
  unlock_methods: Array<'passkey'>
  user: User
}

export interface SessionLockPreference {
  user_lock_after_minutes: number | null
  admin_lock_after_minutes: number
  maximum_lock_after_minutes: number
  effective_lock_after_minutes: number
}

export interface SessionLockPreferenceUpdate extends SessionLockPreference {
  session: SessionState
}

export interface AuthSessionContract {
  totp_enrollment_token?: string | null
  user: User
  csrf_token: string
  require_totp: boolean
  require_mfa: boolean
  allowed_mfa_methods: Array<'passkey' | 'totp'>
  session_state: 'active'
  server_time: string
  idle_expires_at: string | null
  lock_after_minutes: number
}

export interface MeResponse extends AuthSessionContract {
  /**
   * Sezení z poskytovatele, který nahrazuje celé přihlášení (Entra ID), a jeho
   * pevné vypršení. Po něm se přihlášení tiše obnoví (security/ssoRenewal.ts).
   */
  sso_session?: { provider: string; expires_at: string } | null
  current_supplier_id: number
  suppliers: SupplierBrief[]
  permissions: Record<string, 0 | 1 | 2>
  permission_catalog_version: string
  license?: LicenseSummary
  domain_context?: DomainContext | null
  /** Smí se podávat do testovacího prostředí úřadů? Jen ve vývojové instalaci. */
  submission_test_environment_allowed?: boolean
  /** Je na instalaci zapnutá web faktura (veřejný odkaz na fakturu)? */
  invoice_public_links_enabled?: boolean
  /** Je na instalaci zapnuté tlačítko Uložit a zaúčtovat v editorech faktur? */
  save_and_post_enabled?: boolean
  /** Je na instalaci zapnutý automatický export do Pohody e-mailem účetní? */
  scheduled_pohoda_export_enabled?: boolean
  myeet_company_blocked?: boolean
  myeet_renewal_companies?: MyeetRenewalCompany[]
  payroll_module_available?: boolean
  stock_module_available?: boolean
  cross_supplier_copy_available?: boolean
}

export interface MyeetRenewalCompany {
  id: number
  name: string
  ic: string
  expired: boolean
}

export interface DomainLoginStart {
  request_token: string
  state: string
  login_url: string
  expires_in: number
}

export interface DomainLoginConfirmation {
  target_hostname: string
  supplier_name: string
}

export interface PasskeyCredential {
  id: number
  label: string
  transports: string[]
  backup_eligible: boolean
  backup_state: boolean
  created_at: string | null
  last_used_at: string | null
}

export interface MfaSetupCompletion {
  csrf_token?: string
  session_state?: 'active'
  must_setup_mfa?: false
}

export interface PasskeyRegistrationResult extends MfaSetupCompletion {
  credential: PasskeyCredential
  /**
   * První sada záložních kódů — chodí PRÁVĚ JEDNOU a jen tomu, kdo ještě žádné
   * použitelné neměl. Server plaintext neukládá, takže kdo je hned nezobrazí,
   * už je nikde nedohledá.
   */
  recovery_codes?: string[]
}

export interface TotpSetup {
  secret: string
  uri: string
  qr_data_uri: string
  issuer: string
}

export interface SetupPayload {
  admin: { name: string; email: string; password: string }
  /** Přijetí licenčního ujednání a obchodních podmínek — backend vyžaduje `true`. */
  terms_accepted: boolean
  require_mfa?: boolean
  allowed_mfa_methods?: Array<'passkey' | 'totp'>
  /** Legacy kompatibilita pro starší backendy/klienty. */
  require_totp?: boolean
  supplier?: {
    company_name: string
    display_name?: string
    street: string
    city: string
    zip: string
    country_iso2?: string
    ic?: string
    dic?: string
    is_vat_payer?: boolean
    vat_period?: 'monthly' | 'quarterly'
    email: string
    phone?: string
    web?: string
    commercial_register?: string
    taxpayer_type?: 'fo' | 'po'
    default_currency?: string
    default_payment_due_days?: number
    default_hourly_rate?: number
    bank_account?: {
      currency: string
      account_number?: string
      bank_code?: string
      bank_name?: string
      iban?: string
      bic?: string
    }
  }
}

export interface SetupSampleResult {
  clients: number
  projects: number
  invoices: number
  credit_notes: number
  vendors: number
  purchase_invoices: number
  recurring: number
  cars: number
  trips: number
  fuelings: number
  cash_registers: number
  cash_documents: number
  accounting_enabled: boolean
  stock_items: number
  stock_documents: number
  manufacturers: number
  eshop_categories: number
  assets: number
  bank_statements: number
  bank_transactions: number
  journal_entries: number
  warnings: string[]
}

function csrfHeaders(csrf?: string) {
  return csrf ? { headers: { 'X-CSRF-Token': csrf } } : undefined
}

export const authApi = {
  domainContext: () => api.get<DomainContext>('/auth/domain-context').then((r) => r.data),

  domainLoginStart: (codeChallenge: string, returnPath: string, handoffPath?: string) =>
    api.post<DomainLoginStart>('/auth/domain-login/start', {
      code_challenge: codeChallenge,
      return_path: returnPath,
      handoff_path: handoffPath || undefined,
    }).then((r) => r.data),

  domainLoginAuthorize: (requestToken: string, state: string, csrf?: string, confirmed = false) =>
    api.post<{ redirect_url: string }>('/auth/domain-login/authorize', {
      request_token: requestToken,
      state,
      ...(confirmed ? { confirmed: true } : {}),
    }, csrfHeaders(csrf)).then((r) => r.data),

  /** Cíl čekajícího předání pro potvrzovací obrazovku. Kód nevydá. */
  domainLoginPreview: (requestToken: string, state: string, csrf?: string) =>
    api.post<{ confirmation: DomainLoginConfirmation }>('/auth/domain-login/authorize', {
      request_token: requestToken,
      state,
      preview: true,
    }, csrfHeaders(csrf)).then((r) => r.data.confirmation),

  domainLoginExchange: (requestToken: string, code: string, state: string, codeVerifier: string) =>
    api.post<{ csrf_token: string; return_path: string; supplier_id: number }>('/auth/domain-login/exchange', {
      request_token: requestToken,
      code,
      state,
      code_verifier: codeVerifier,
    }).then((r) => r.data),

  setupStatus: () => api.get<SetupStatus>('/auth/setup-status').then((r) => r.data),

  setup: (payload: SetupPayload) =>
    api.post<{
      user: User
      next: string
      csrf_token: string
      require_totp: boolean
      require_mfa: boolean
      allowed_mfa_methods: Array<'passkey' | 'totp'>
      cfg_local_written: boolean
      totp_enrollment_token?: string | null
    }>(
      '/auth/setup',
      payload,
    ).then(r => r.data),

  /** ARES lookup pro setup wizard (funguje jen když ještě nemáme admin usera). */
  setupAresLookup: (ic: string) =>
    api.post<import('./clients').AresLookupResult>('/auth/setup-ares-lookup', { ic }).then((r) => r.data),

  /** Účty z registru plátců DPH (CRPDPH) pro setup wizard (jen dokud nemáme admin usera). */
  setupCrpdphLookup: (dic: string) =>
    api.post<import('./clients').BankLookupResult>('/auth/setup-crpdph-lookup', { dic }).then((r) => r.data),

  /** Sample data generator po setup wizardu (jen pokud DB nemá data). */
  setupSample: () =>
    api.post<SetupSampleResult>(
      '/auth/setup-sample',
    ).then((r) => r.data),

  login: (payload: LoginPayload) =>
    api.post<AuthSessionContract>('/auth/login', payload).then(r => r.data),

  passkeyLoginOptions: (captchaToken?: string) =>
    api.post<WebAuthnFlow>('/auth/webauthn/login/options', {
      cf_turnstile_response: captchaToken,
    }).then(r => r.data),

  // `ssoTicket`: přihlášení přes Google, Apple či Seznam dokončené passkey;
  // server lístek po vydání sezení spotřebuje.
  passkeyLoginVerify: (flowToken: string, credential: Record<string, any>, ssoTicket?: string) =>
    api.post<AuthSessionContract>('/auth/webauthn/login/verify', {
      flow_token: flowToken,
      credential,
      ...(ssoTicket ? { sso_ticket: ssoTicket } : {}),
    }).then(r => r.data),

  sessionStatus: () =>
    api.get<SessionState>('/auth/session/status').then(r => r.data),
  sessionActivity: () =>
    api.post<SessionState>('/auth/session/activity', {}).then(r => r.data),
  sessionLock: () =>
    api.post<SessionState>('/auth/session/lock', {}).then(r => r.data),
  sessionLockPreference: () =>
    api.get<SessionLockPreference>('/auth/session/lock-preference').then(r => r.data),
  updateSessionLockPreference: (lockAfterMinutes: number | null) =>
    api.put<SessionLockPreferenceUpdate>('/auth/session/lock-preference', {
      lock_after_minutes: lockAfterMinutes,
    }).then(r => r.data),
  sessionUnlockOptions: () =>
    api.post<WebAuthnFlow>('/auth/session/unlock/options', {}).then(r => r.data),
  sessionUnlockVerify: (flowToken: string, credential: Record<string, any>, csrf?: string) =>
    api.post<SessionState>('/auth/session/unlock/verify', {
      flow_token: flowToken,
      credential,
    }, csrfHeaders(csrf)).then(r => r.data),

  passkeys: () =>
    api.get<{ credentials: PasskeyCredential[] }>('/auth/webauthn/credentials').then(r => r.data.credentials),
  passkeyRegisterOptions: (authorization: { current_password?: string; step_up_token?: string }) =>
    api.post<WebAuthnFlow>('/auth/webauthn/register/options', authorization).then(r => r.data),
  passkeyRegisterVerify: (flowToken: string, credential: Record<string, any>, label: string, csrf?: string) =>
    api.post<PasskeyRegistrationResult>('/auth/webauthn/register/verify', {
      flow_token: flowToken, credential, label,
    }, csrfHeaders(csrf)).then(r => r.data),
  passkeyRename: (id: number, label: string) =>
    api.patch<{ credential: PasskeyCredential }>(`/auth/webauthn/credentials/${id}`, { label }).then(r => r.data.credential),
  passkeyRevoke: (id: number, stepUpToken: string) =>
    api.delete(`/auth/webauthn/credentials/${id}`, { data: { step_up_token: stepUpToken } }),
  passkeyTestOptions: (id: number) =>
    api.post<WebAuthnFlow>(`/auth/webauthn/credentials/${id}/test/options`).then(r => r.data),
  passkeyTestVerify: (id: number, flowToken: string, credential: Record<string, any>) =>
    api.post<{ verified: true }>(`/auth/webauthn/credentials/${id}/test/verify`, {
      flow_token: flowToken, credential,
    }).then(r => r.data),
  passkeyStepUpOptions: (operation: string) =>
    api.post<WebAuthnFlow>('/auth/webauthn/step-up/options', { operation }).then(r => r.data),
  passkeyStepUpVerify: (flowToken: string, operation: string, credential: Record<string, any>) =>
    api.post<{ step_up_token: string }>('/auth/webauthn/step-up/verify', {
      flow_token: flowToken, operation, credential,
    }).then(r => r.data.step_up_token),
  totpStepUp: (operation: string, code: string) =>
    api.post<{ step_up_token: string }>('/auth/mfa/step-up/totp', { operation, code })
      .then(r => r.data.step_up_token),
  recoveryStepUp: (operation: string, code: string) =>
    api.post<{ step_up_token: string; remaining: number }>('/auth/mfa/step-up/recovery', { operation, code })
      .then(r => r.data),

  /** „Pokračovat bez dvoufázového ověření" — nabídku už server znovu nepošle. */
  dismissMfaOffer: () =>
    api.post<{ dismissed: boolean }>('/auth/mfa/offer/dismiss').then(r => r.data),

  /** Uloží výchozí firmu účtu — otevře se i v jiném prohlížeči nebo zařízení. */
  setDefaultSupplier: (supplierId: number) =>
    api.put<{ default_supplier_id: number }>('/auth/default-supplier', { supplier_id: supplierId }).then(r => r.data),

  recoveryCodeStatus: () =>
    api.get<RecoveryCodeStatus>('/auth/mfa/recovery-codes').then(r => r.data),
  /** Vrátí kódy v plaintextu — jediná a poslední příležitost, kdy je lze zobrazit. */
  generateRecoveryCodes: (stepUpToken: string) =>
    api.post<RecoveryCodeStatus & { codes: string[] }>('/auth/mfa/recovery-codes', {
      step_up_token: stepUpToken,
    }).then(r => r.data),

  logout: (csrf?: string) => api.post('/auth/logout', undefined, csrfHeaders(csrf)).then(() => undefined),

  me: (suppressLoginRedirect = false) => api.get<MeResponse>('/auth/me', { suppressLoginRedirect }).then((r) => {
    setCsrfToken(r.data.csrf_token)
    return r.data
  }),

  renewMyeetSubscription: (supplierId: number) => api.post<{ data: { url: string } }>('/auth/myeet/renew', { supplier_id: supplierId }).then(r => r.data.data.url),

  changePassword: (current: string, next: string) =>
    api.post('/auth/change-password', {
      current_password: current,
      new_password: next,
      new_password_confirm: next,
    }),

  forgot: (email: string, turnstileToken?: string) =>
    api.post('/auth/forgot', {
      email,
      ...(turnstileToken ? { cf_turnstile_response: turnstileToken } : {}),
    }),

  reset: (token: string, password: string) =>
    api.post<Partial<AuthSessionContract>>('/auth/reset', { token, password, password_confirm: password }),

  // TOTP / 2FA
  totpStatus: () => api.get<{ enabled: boolean }>('/auth/totp/status').then(r => r.data),
  /**
   * Vyžaduje čerstvé ověření: heslem (bez passkey), nebo step-up tokenem
   * z passkey ceremonie pro operaci `totp.enable` (má-li uživatel už nějakou
   * passkey). Bez toho by útočník s ukradenou session mohl tiše přidat vlastní
   * TOTP a zamknout majitele ven.
   */
  totpSetup: (authorization: { current_password?: string; step_up_token?: string; enrollment_token?: string }) =>
    api.post<TotpSetup>('/auth/totp/setup', authorization).then(r => r.data),
  /**
   * Zapne TOTP.
   *
   * ⚠️ `recovery_codes` chodí PRÁVĚ JEDNOU a jen tomu, kdo ještě žádné
   * použitelné neměl — server plaintext neukládá. Kdo je v tu chvíli
   * nezobrazí, už je nikde nedohledá.
   */
  totpEnable: (code: string, csrf?: string) =>
    api.post<{ enabled: boolean; recovery_codes?: string[] } & MfaSetupCompletion>(
      '/auth/totp/enable',
      { code },
      csrfHeaders(csrf),
    ).then(r => r.data),
}
