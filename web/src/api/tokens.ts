import { api } from './client'

export interface ApiToken {
  id: number
  supplier_id: number | null
  supplier_name: string | null
  supplier_company: string | null
  name: string
  prefix: string
  scope: 'read' | 'read_write'
  role_id?: number | null
  role_name?: string | null
  /** Smí v Dokumentech vidět evidenci mzdových podání (doručenky, protokoly). */
  allow_payroll_submission_docs: boolean
  /** Smí vynuceně upravit vystavenou vydanou fakturu (PUT ?force=1), přísněji než správce. */
  allow_issued_invoice_edit?: boolean
  /** Plný zápis jako přihlášený uživatel (#371); platí jen na instanci, která ho povoluje. */
  allow_system_write?: boolean
  /** Úhrady faktur z tokenu bez okolností platby eviduje EET externí systém (e-shop). */
  eet_external_by_default?: boolean
  last_used_at: string | null
  last_used_ip: string | null
  expires_at: string | null
  revoked_at: string | null
  created_at: string
  is_revoked: boolean
  is_expired: boolean
  /** Firma tokenu má skončenou licenci MyEET: token nefunguje, ale jde zrušit. */
  supplier_blocked?: boolean
  /** Ručně vytvořený token se zápisem, který může licence započítat jako uživatele. */
  license_countable?: boolean
  /** Počet pravidel IP allowlistu. 0 = token funguje z libovolné adresy. */
  ip_rule_count: number
}

export interface TokenRole {
  id: number
  name: string
}

export interface TokenIpRule {
  id: number
  /** IPv4/IPv6 adresa nebo CIDR rozsah, např. `192.168.1.0/24`, `2001:db8::/32`. */
  cidr: string
  note: string
  created_at: string
}

export interface ApiLogEntry {
  id: number
  token_id: number | null
  token_name: string | null
  supplier_id: number | null
  ts: string
  ip: string | null
  method: string
  route: string
  query: string
  status: number
  duration_ms: number
  scope_used: string
  /** `mcp` u volání z MCP serveru, prázdné u přímé integrace. */
  client: string
  client_version: string
  /** Název MCP nástroje, který volání vyvolal. */
  tool: string
  error_code: string
  /** Vlastník tokenu; jméno a e-mail plní server (u vlastního logu jde o přihlášeného). */
  user_id?: number | null
  user_name?: string | null
  user_email?: string | null
  /** Volání přes připojení OAuth (vzdálený MCP) a název klienta, který ho založil. */
  via_oauth?: boolean
  oauth_client?: string | null
}

export interface ApiLogFilter {
  /** Log všech uživatelů instance, jen pro superadmina. */
  all?: boolean
  user_id?: number
  token_id?: number
  method?: string
  route?: string
  client?: string
  only_errors?: boolean
  limit?: number
  offset?: number
}

export interface CreateTokenPayload {
  name: string
  /**
   * Re-auth současným heslem — backend ho vyžaduje vždy (step-up, CreateTokenAction).
   * Při vynuceném přihlášení přes organizaci se heslo neposílá, jen `step_up_token`.
   */
  password?: string
  supplier_id?: number | null
  scope?: 'read' | 'read_write'
  role_id?: number
  expires_at?: string | null
  /** Bez expirace — jen vědomá volba, pro read_write navíc jen superadmin. */
  never_expires?: boolean
  /**
   * Odemkne tokenu evidenci mzdových PODÁNÍ v Dokumentech (doručenky,
   * protokoly ČSSZ, odpovědi pojišťoven). Ostatní mzdová evidence — zdraví,
   * exekuce, insolvence, výplatní pásky — zůstává jen pro přihlášenou relaci.
   */
  allow_payroll_submission_docs?: boolean
  /**
   * Vynucená úprava vystavené vydané faktury přes API. Jen token vázaný na firmu
   * se zápisem a jen od správce firmy nebo role s právem upravit vystavenou fakturu.
   */
  allow_issued_invoice_edit?: boolean
  /**
   * Plný zápis: token smí totéž co uživatel v aplikaci ve všech agendách. Jen se zápisem,
   * jen na povolené instanci; u tokenu vázaného na firmu ho povolí správce firmy, bez vazby
   * superadmin. Uzavřené ani podané období token nepřebije.
   */
  allow_system_write?: boolean
  totp_code?: string
  step_up_token?: string
}

export interface CreateTokenResult {
  token: string
  id: number
  prefix: string
  warning: string
}

export const tokensApi = {
  list: () => api.get<{ tokens: ApiToken[] }>('/auth/tokens').then((r) => r.data.tokens),

  /** Tokeny a to, zda instance povoluje plný zápis (`api.allow_system_write_tokens`). */
  overview: () => api.get<{ tokens: ApiToken[]; system_write_available?: boolean; write_tokens_counted?: boolean; write_tokens_read_only_from?: number | null; roles?: TokenRole[] }>('/auth/tokens')
    .then((r) => ({
      tokens: r.data.tokens,
      systemWriteAvailable: r.data.system_write_available === true,
      writeTokensCounted: r.data.write_tokens_counted === true,
      writeTokensReadOnlyFrom: r.data.write_tokens_read_only_from ?? null,
      roles: r.data.roles ?? [],
    })),

  create: (payload: CreateTokenPayload) =>
    api.post<CreateTokenResult>('/auth/tokens', payload).then((r) => r.data),

  revoke: (id: number) => api.delete(`/auth/tokens/${id}`),

  /**
   * Trvalé smazání. Zrušení nechá v přehledu náhrobek a v api-logu celou
   * historii volání; tohle uklidí i náhrobek a volání ztratí přiřazení
   * k tokenu. Nevratné.
   */
  purge: (id: number) => api.delete(`/auth/tokens/${id}/purge`),

  /** Úhrady z tokenu bez kontextu EET eviduje externí systém (e-shop), MyÚčto je neodesílá. */
  setEetExternal: (id: number, enabled: boolean) =>
    api.put<{ id: number; eet_external_by_default: boolean }>(`/auth/tokens/${id}/eet-external`, { enabled }).then((r) => r.data),

  // ── IP allowlist tokenu — prázdný seznam znamená bez omezení ──────────────
  listIps: (tokenId: number) =>
    api.get<{ rules: TokenIpRule[]; client_ip: string; client_ip_private: boolean }>(`/auth/tokens/${tokenId}/ips`).then((r) => r.data),

  addIp: (tokenId: number, cidr: string, note: string) =>
    api
      .post<{ rules: TokenIpRule[] }>(`/auth/tokens/${tokenId}/ips`, { cidr, note })
      .then((r) => r.data.rules),

  deleteIp: (tokenId: number, ruleId: number) =>
    api
      .delete<{ rules: TokenIpRule[] }>(`/auth/tokens/${tokenId}/ips/${ruleId}`)
      .then((r) => r.data.rules),

  // ── Log volání veřejného API vlastními tokeny ─────────────────────────────
  log: (filter: ApiLogFilter = {}) =>
    api
      .get<{ entries: ApiLogEntry[]; total: number; limit: number; offset: number }>(
        '/auth/api-log',
        { params: filter },
      )
      .then((r) => r.data),
}
