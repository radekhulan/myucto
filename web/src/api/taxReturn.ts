import { requestSupplierId } from '@/workspace/supplierContext'
import { api } from './client'

export type TaxpayerType = 'fo' | 'po'
export type TaxReturnVariant = 'radne' | 'opravne' | 'dodatecne'

export interface TaxReturnLine {
  line: number | string
  code: string
  label: string
  value: number
  source: string
}

export interface TaxReturnAmendment {
  new_tax: number
  last_known_tax: number
  tax_difference: number
  /** Jen DPPO: změna daňové ztráty (IV. oddíl ř. 4 až 6). */
  new_loss?: number
  last_known_loss?: number
  loss_difference?: number
  d_zjist: string
  reason: string
  warnings?: string[]
}

// Feature 1 — projekce dosud nezaúčtovaných závěrkových operací do VH (náhled DPPO).
export interface TaxReturnProjectionItem {
  key: string
  label_key: string
  amount: number
  sign: number
  optional: boolean
}

export interface TaxReturnProjection {
  vh_posted: number
  vh_projected: number
  /** Projektovaný ř. 70 / ř. 170 (s rozdílem nezaúčtovaných odpisů). */
  projected_increases?: number
  projected_decreases?: number
  projected_base: number
  projected_tax: number
  is_projection: boolean
  items: TaxReturnProjectionItem[]
}

// Feature 2 — auto-návrhy připočitatelných (§25) / odečitatelných (§20) položek k ověření účetní.
export interface TaxReturnAddbackSuggestion {
  account_code: string
  name: string
  amount: number
  hint_key: string
  already_non_deductible: boolean
}

export interface TaxReturnDeductionSuggestion {
  key: string
  account_code: string
  amount: number
  hint_key: string
}

export type CheckSeverity = 'info' | 'warning' | 'blocker'

export interface PreFinalizeCheck {
  key: string
  severity: CheckSeverity
  ok: boolean
  na?: boolean
  value: Record<string, unknown> | null
}

export interface PreFinalizeCheckResult {
  checks: PreFinalizeCheck[]
  summary: { ok: number; warning: number; blocker: number; na: number }
  can_finalize: boolean
}

// Bankovní účet z podkladů DPPO (podklady.bank_accounts) — volba pro VetaNP (vrácení
// přeplatku), viz DppoReturnDataProvider::bankAccounts / IncomeTaxReport.vue.
export interface TaxReturnBankAccount {
  id: number
  account_number: string | null
  bank_code: string | null
  bank_name: string | null
  iban: string | null
  is_default: number
}

export interface AvailableVariant {
  variant: TaxReturnVariant
  variant_seq: number
  status: 'draft' | 'final'
  row_version: number
  updated_at: string | null
  submitted_at: string | null
  submission_status: string | null
}

/** Uložený vstup přiznání 504, který zneplatnila pozdější změna jinde (`computed` je bez něj), nebo důvod, proč nejde sestavit příloha ztrát (`removal` je null). */
export interface InvalidReturnInput {
  kind: 'reduction' | 'donations' | 'loss_carryforward' | 'adjustment' | 'documented_line' | 'manual_items' | 'loss_register' | 'loss_period'
  /** Pořadí úpravy nebo ID zdrojového řádku; u ostatních druhů prázdné. */
  id: string
  code: string
  message: string
  amount: number | null
  limit: number | null
  value: unknown
  /** Částečné tělo `inputs`, které odstraní právě tuto hodnotu; null = opravuje se jinde (evidence ztrát). */
  removal: Record<string, unknown> | null
  /** Zápis nebo majetek, kterého se úprava či doložený řádek týká; null = neurčeno. */
  source?: { document: string | null; date: string | null; account: string | null; asset: string | null } | null
}

export interface TaxReturnState {
  /** Výpočet je předběžný kvůli položkám `invalid_inputs`. */
  preliminary?: boolean
  invalid_inputs?: InvalidReturnInput[]
  nonprofit_filing_proof_hash?: string
  return: {
    year: number
    type: TaxpayerType
    variant: TaxReturnVariant
    variant_seq: number
    status: 'draft' | 'final'
    row_version: number
    /** `inherited_from` = nové opravné nebo dodatečné převzalo údaje z uvedeného přiznání a nikdo je zatím neuložil. */
    inputs: Record<string, unknown> & { inherited_from?: { variant: TaxReturnVariant; variant_seq: number } }
    last_submission_id: number | null
    updated_at: string | null
  }
  form_code: string
  variant: TaxReturnVariant
  variant_seq: number
  available_variants: AvailableVariant[]
  last_known_tax_suggested: number | null
  /** Poslední známá daňová ztráta DPPO (IV. oddíl ř. 4); u DPFO a bez předchozího přiznání null. */
  last_known_loss_suggested?: number | null
  /** Finalizované DPPO: odpovídá účetnictví období stavu při finalizaci? null = nelze posoudit. */
  books_current?: boolean | null
  /** Proč: otisk účetnictví, u přiznání bez otisku porovnání uloženého VH s VH z knih.
   *  vh_differs_tax_same = VH se liší, zaokrouhlený základ i daň ale zůstávají. */
  books_current_reason?: 'fingerprint_match' | 'fingerprint_mismatch' | 'vh_match' | 'vh_differs_tax_same' | 'vh_differs_tax_changed' | 'not_assessable' | null
  /** U přiznání bez otisku: VH uložený v přiznání, VH z aktuálních knih a rozdíl. */
  books_vh?: { stored: number; current: number; difference: number } | null
  computed: {
    lines: TaxReturnLine[]
    tax?: number
    balance_due?: number
    next_advances?: { regime: string; count: number; amount: number; total: number; note: string; filing_deadline?: string }
    summary?: Record<string, number> & {
      /** Osobní společnost: v.o.s. rozděluje celý základ společníkům, k.s. část komplementářům (ř. 201). */
      partnership?: 'vos' | 'ks' | null
    }
    amendment?: TaxReturnAmendment
    /** Tabulka A přílohy č. 1 II. oddílu DPPO (rozpis ř. 40). */
    table_a?: Array<{ name: string; amount: number }>
    /** Tabulka I přílohy č. 1 II. oddílu DPPO (zápočet zahraniční daně). */
    foreign_tax_credit?: {
      full: number
      unused: number
      states: Array<{ country: string; tax: number; net: number; credit: number | null }>
    }
    projection?: TaxReturnProjection | null
    warnings?: string[]
  }
  podklady: Record<string, unknown>
  warnings: string[]
  prefinalize_check: PreFinalizeCheckResult | null
  constants_year: number
}

export interface InsuranceBranch {
  assessment_base: number
  min_base: number
  insurance: number
  advances_paid: number
  balance_due: number
  monthly_advance: number
  is_secondary: boolean
  note: string
  participates?: boolean
  min_applies?: boolean
  sickness?: { insured: boolean; monthly_base: number; monthly_premium: number; annual: number }
}

export type AdvanceKind = 'tax' | 'social' | 'health'

export interface AdvanceSchedule {
  id: number
  taxpayer_type: TaxpayerType
  advance_kind: AdvanceKind
  period_year: number
  seq_no: number
  amount: number
  due_date: string
  variable_symbol: string | null
  status: 'planned' | 'paid'
  paid_amount: number
  paid_on: string | null
  matched_transaction_id: number | null
  /** Zdroj úhrady: bank = spárováno s transakcí, manual = ručně potvrzeno účetní. */
  paid_source: 'bank' | 'manual'
  match_confidence: 'exact' | 'uncertain'
  is_overdue: boolean
}

export type AdvancePeriodicity = 'quarterly' | 'semiannual' | 'annual' | 'none'

// #43/#46 — rozhodnutí FÚ o výši záloh (§174 DŘ) s rozsahem OD-DO (effective_to = null → otevřený konec).
export interface AdvanceOverride {
  id: number
  taxpayer_type: TaxpayerType
  advance_kind: AdvanceKind
  period_year: number
  effective_from: string
  effective_to: string | null
  amount: number
  periodicity: AdvancePeriodicity
  note: string | null
  source: 'fu_decision' | 'manual'
}

export interface AdvanceOverrideInput {
  amount: number
  periodicity: AdvancePeriodicity
  effective_from: string
  effective_to?: string | null
  note?: string
  source?: 'fu_decision' | 'manual'
}

/** Rok, jehož předpisy se po změně rozhodnutí nepřepočítaly; zůstaly v původní výši. */
export interface AdvanceRebuildFailure {
  year: number
  code: string
  message: string
}

/** Výsledek přepočtu předpisů po změně nebo smazání rozhodnutí. */
export interface AdvanceRebuildResult {
  recalculated_years: number[]
  failed_years: AdvanceRebuildFailure[]
}

/** Výsledek potvrzení nebo zrušení úhrady; `totals` jsou započtené zaplacené zálohy. */
export interface AdvancePaymentResult {
  schedules: AdvanceSchedule[]
  totals: Record<AdvanceKind, number>
  applied: AdvanceKind[]
  skipped_existing: AdvanceKind[]
  conflict: boolean
  return_prefilled: boolean
}

// #46 — globální přehled: rozhodnutí FÚ napříč roky + předpis placení záloh napříč roky.
export interface AdvanceOverridesOverview {
  overrides: AdvanceOverride[]
  schedules: AdvanceSchedule[]
}

/** Počet vygenerovaných předpisů podle druhu zálohy. */
export type AdvanceGeneratedCounts = Record<AdvanceKind, number>

export interface AdvanceMatchResult {
  /** Jen platby nově spárované tímto voláním. */
  matched: number
  /** Platby s nesouhlasící částkou, které server jen navrhuje; předpis zůstal nezaplacený. */
  suggested: number
  /** Součty ze spárovaných bankovních plateb — návrh, ne nutně to, co je v přiznání. */
  totals: { tax: number; social: number; health: number }
  details: Array<{
    schedule_id: number
    kind: AdvanceKind
    due_date: string
    expected_amount: number
    paid_amount: number
    paid_on: string
    transaction_id: number
    /** Nebyla nalezena transakce se shodnou částkou — spárováno jen dle VS a data (ověřit). */
    amount_mismatch: boolean
    /** Jen návrh, platba se nespárovala. */
    suggested: boolean
  }>
  /** Druhy, kde se návrh skutečně zapsal do přiznání (pole bylo prázdné). */
  applied: AdvanceKind[]
  /** Druhy se zaplacenou zálohou, která se nezapsala: v přiznání je ruční hodnota, nebo přiznání není rozpracované. */
  skipped_existing: AdvanceKind[]
  conflict: boolean
  return_prefilled: boolean
}

// Featura A — rekonciliace proti PODANÉMU přiznání (upload EPO XML DPPDP9 od účetní).
export interface ReconcileFilingInfo {
  verze_pis: string
  dapdpp_forma: string
  typ_zo: string
  zdobd_od: string | null
  zdobd_do: string | null
  supplier: { ic: string; dic: string; name: string }
  rate_pct: number | null
}

export interface ReconcileAmendment {
  kc_dppiv1: number | null
  kc_dppiv2: number | null
  kc_dppiv3: number | null
  kc_dppiv4: number | null
  kc_dppiv5: number | null
  kc_dppiv6: number | null
  d_zjist: string
}

export interface ReconcileExtraLine {
  value: number
  label: string
}

export interface ReconcileDiffRow {
  line: number
  code: string
  label: string
  our_value: number
  filed_value: number
  diff: number
  match: boolean
  filed_present: boolean
}

export interface ReconcileDiff {
  rows: ReconcileDiffRow[]
  matched: number
  mismatched: number
  max_abs_diff: number
  max_abs_diff_line: number | null
}

export interface ReconcileResult {
  filing: ReconcileFilingInfo
  amendment: ReconcileAmendment
  extra: Record<string, ReconcileExtraLine>
  diff: ReconcileDiff
  /** Tabulka B přílohy č. 1 II. oddílu (odpisy), řádky = čísla řádků tabulky. */
  table_b?: ReconcileDiff
  warnings: string[]
  variant: TaxReturnVariant
  variant_seq: number
  return_status: 'draft' | 'final' | null
}

// Převzetí podaného přiznání k DPPO (EPO XML) do vstupů přiznání a evidence ztrát.
export interface FiledImportDiffRow extends ReconcileDiffRow {
  /** accounting = spočteno z účetnictví, input = ze vstupů přiznání, derived = mezisoučet */
  kind: 'accounting' | 'input' | 'derived'
}

export interface FiledImportResult {
  year: number
  variant: TaxReturnVariant
  variant_seq: number
  filing: Pick<ReconcileFilingInfo, 'dapdpp_forma' | 'verze_pis' | 'zdobd_od' | 'zdobd_do' | 'supplier'>
  current: { exists: boolean; status: 'draft' | 'final' | null; row_version: number; inputs: Record<string, unknown> }
  proposed: Record<string, unknown>
  losses: { year_loss: number; applied: number }
  diff: Omit<ReconcileDiff, 'rows'> & { rows: FiledImportDiffRow[] }
  input_mismatches: number
  notices: string[]
  blocked: string | null
  /** Přiznání, u kterých je nejdřív potřeba převzetí zrušit, od nejnovějšího. */
  conflicts?: FiledImportConflict[]
  status?: 'created' | 'replaced' | 'kept'
}

export interface FiledImportConflict {
  year: number
  variant: TaxReturnVariant
  variant_seq: number
  status: 'draft' | 'final'
  row_version: number
  /** Vstupy přiznání pocházejí z převzatého podání. */
  filed: boolean
}

export interface InsuranceSummary {
  year: number
  cssz_xml_available: boolean
  tax_base_7: number
  is_secondary: boolean
  social: InsuranceBranch
  health: InsuranceBranch
  deadlines: { social: string; health: string; note: string }
  rates: Record<string, number>
  warnings: string[]
}

function supplierParam(params: URLSearchParams): void {
  const sid = requestSupplierId()
  if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
}

// Druh přiznání + pořadí dodatečného jde jako query ?variant=&seq= (aditivní k routám;
// 'radne' + seq 1 = default/BC). seq má smysl jen u dodatečného (jinak se vynechá).
function vsQuery(variant?: TaxReturnVariant, seq?: number): string {
  const p = new URLSearchParams()
  if (variant && variant !== 'radne') p.set('variant', variant)
  if (variant === 'dodatecne' && seq && seq > 0) p.set('seq', String(seq))
  const s = p.toString()
  return s ? `?${s}` : ''
}

/** Řádek karty Daňové ztráty (§ 34 ZDP). */
export interface TaxLossRow {
  origin_year: number
  amount: number
  applied: number
  remaining: number
  expires_year: number
  applicable: boolean
  /** Ručně zaevidovaná ztráta (bez přiznání v MyÚčtu) jde upravit a smazat. */
  editable?: boolean
  starts_on?: string | null
  ends_on?: string | null
  applied_opening?: number
  applied_opening_year?: number | null
}

export interface TaxLossCard {
  losses: TaxLossRow[]
  available_total: number
  suggested: number
  carry_years: number
}

/** Ruční zaevidování ztráty z let před MyÚčtem (údaje z podaných přiznání). */
export interface OpeningLossInput {
  amount: number
  applied_before: number
  applied_until_year: number | null
  starts_on: string | null
  ends_on: string | null
  reason: string
}

export const taxReturnApi = {
  changeStatementPdf: (year: number, variant: TaxReturnVariant, seq: number, version: number, file: File | null) => {
    const fd = new FormData()
    fd.append('mode', file ? 'upload' : 'automatic')
    fd.append('row_version', String(version))
    if (file) fd.append('file', file, file.name)
    return api.post<TaxReturnState>(`/tax-return/po/${year}/statement-pdf${vsQuery(variant, seq)}`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },

  statementPdfUrl: (year: number, variant: TaxReturnVariant, seq: number) => {
    const params = new URLSearchParams(vsQuery(variant, seq))
    supplierParam(params)
    return `/api/tax-return/po/${year}/statement-pdf?${params.toString()}`
  },

  saveOpeningLoss: (type: TaxpayerType, year: number, originYear: number, body: OpeningLossInput) =>
    api.put<{ tax_losses: TaxLossCard }>(`/tax-return/${type}/${year}/losses/${originYear}`, body).then(r => r.data.tax_losses),

  deleteOpeningLoss: (type: TaxpayerType, year: number, originYear: number) =>
    api.delete<{ tax_losses: TaxLossCard }>(`/tax-return/${type}/${year}/losses/${originYear}`).then(r => r.data.tax_losses),

  get: (type: TaxpayerType, year: number, variant?: TaxReturnVariant, seq?: number) =>
    api.get<TaxReturnState>(`/tax-return/${type}/${year}${vsQuery(variant, seq)}`).then(r => r.data),

  deleteDraft: (type: TaxpayerType, year: number, rowVersion: number, variant: TaxReturnVariant, seq?: number) => {
    const params = new URLSearchParams(vsQuery(variant, seq))
    params.set('row_version', String(rowVersion))
    return api.delete(`/tax-return/${type}/${year}?${params}`)
  },

  saveInputs: (type: TaxpayerType, year: number, inputs: Record<string, unknown>, rowVersion: number, variant?: TaxReturnVariant, seq?: number) =>
    api.put<TaxReturnState>(`/tax-return/${type}/${year}/inputs${vsQuery(variant, seq)}`, { inputs, row_version: rowVersion }).then(r => r.data),

  finalize: (type: TaxpayerType, year: number, rowVersion: number, variant?: TaxReturnVariant, seq?: number, nonprofitFilingProofHash?: string) =>
    api.post<TaxReturnState>(`/tax-return/${type}/${year}/finalize${vsQuery(variant, seq)}`, { row_version: rowVersion, ...(nonprofitFilingProofHash ? { nonprofit_filing_proof_hash: nonprofitFilingProofHash } : {}) }).then(r => r.data),

  // Předfinalizační kontrola znovu (po návratu na stránku se mohly změnit karty majetku a deník).
  prefinalizeCheck: (type: TaxpayerType, year: number, variant?: TaxReturnVariant, seq?: number) =>
    api.get<PreFinalizeCheckResult>(`/tax-return/${type}/${year}/prefinalize-check${vsQuery(variant, seq)}`).then(r => r.data),

  reopen: (type: TaxpayerType, year: number, rowVersion: number, variant?: TaxReturnVariant, seq?: number) =>
    api.post<TaxReturnState>(`/tax-return/${type}/${year}/reopen${vsQuery(variant, seq)}`, { row_version: rowVersion }).then(r => r.data),

  insurance: (year: number) =>
    api.get<InsuranceSummary>(`/tax-return/fo/${year}/insurance`).then(r => r.data),

  xmlUrl: (type: TaxpayerType, year: number, variant?: TaxReturnVariant, seq?: number): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    if (variant && variant !== 'radne') params.set('variant', variant)
    if (variant === 'dodatecne' && seq && seq > 0) params.set('seq', String(seq))
    return `/api/tax-return/${type}/${year}/xml?${params.toString()}`
  },
  previewXmlUrl: (year: number, variant?: TaxReturnVariant, seq?: number, type: TaxpayerType = 'fo'): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    if (variant && variant !== 'radne') params.set('variant', variant)
    if (variant === 'dodatecne' && seq && seq > 0) params.set('seq', String(seq))
    return `/api/tax-return/${type}/${year}/xml/preview?${params.toString()}`
  },

  // Pracovní PDF sestava přiznání (DPPO i DPFO) — kontrola s účetní a archiv, není podáním.
  reportPdfUrl: (type: TaxpayerType, year: number, variant?: TaxReturnVariant, seq?: number): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    if (variant && variant !== 'radne') params.set('variant', variant)
    if (variant === 'dodatecne' && seq && seq > 0) params.set('seq', String(seq))
    return `/api/tax-return/${type}/${year}/pdf?${params.toString()}`
  },

  insurancePdfUrl: (year: number): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    return `/api/tax-return/fo/${year}/insurance/pdf?${params.toString()}`
  },

  csszXmlUrl: (year: number): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    return `/api/tax-return/fo/${year}/insurance/xml/cssz?${params.toString()}`
  },

  // E11 — PDF Přehled OSVČ pro zdravotní pojišťovnu.
  healthPdfUrl: (year: number): string => {
    const params = new URLSearchParams()
    supplierParam(params)
    return `/api/tax-return/fo/${year}/insurance/pdf/health?${params.toString()}`
  },

  // E9 — předpisy záloh na daň a pojistné.
  advances: (type: TaxpayerType, year: number) =>
    api.get<{ year: number; schedules: AdvanceSchedule[] }>(`/tax-return/${type}/${year}/advances`).then(r => r.data),

  generateAdvances: (type: TaxpayerType, year: number) =>
    api.post<AdvanceGeneratedCounts>(`/tax-return/${type}/${year}/advances/generate`, {}).then(r => r.data),

  matchAdvances: (type: TaxpayerType, year: number) =>
    api.post<AdvanceMatchResult>(`/tax-return/${type}/${year}/advances/match`, {}).then(r => r.data),

  // #42 — vygenerovat předpisy PRO tento rok (z draftu min. roku / z rozhodnutí FÚ).
  generateAdvancesForPeriod: (type: TaxpayerType, year: number) =>
    api.post<AdvanceGeneratedCounts>(`/tax-return/${type}/${year}/advances/generate-period`, {}).then(r => r.data),

  // #46 — rozhodnutí FÚ s rozsahem OD-DO: id-based CRUD napříč roky (globální tabulka).
  // (Starší per-rok varianta `advances/override` byla odstraněna — nahrazena id-based CRUD.)
  // {year} v URL je pro globální operace ignorováno (rozsah je napříč roky) — posílá se aktuální rok stránky.
  advanceOverrides: (type: TaxpayerType, year: number) =>
    api.get<AdvanceOverridesOverview>(`/tax-return/${type}/${year}/advances/overrides`).then(r => r.data),

  createAdvanceOverride: (type: TaxpayerType, year: number, body: AdvanceOverrideInput) =>
    api.post<AdvanceOverridesOverview & AdvanceRebuildResult & { override: AdvanceOverride }>(
      `/tax-return/${type}/${year}/advances/overrides`, body).then(r => r.data),

  updateAdvanceOverrideEntry: (type: TaxpayerType, year: number, id: number, body: AdvanceOverrideInput) =>
    api.put<AdvanceOverridesOverview & AdvanceRebuildResult & { override: AdvanceOverride }>(
      `/tax-return/${type}/${year}/advances/overrides/${id}`, body).then(r => r.data),

  deleteAdvanceOverrideEntry: (type: TaxpayerType, year: number, id: number) =>
    api.delete<AdvanceOverridesOverview & AdvanceRebuildResult & { deleted: boolean }>(
      `/tax-return/${type}/${year}/advances/overrides/${id}`).then(r => r.data),

  // #43 bod 3 — ruční úprava výše a potvrzení úhrad.
  updateAdvanceAmount: (type: TaxpayerType, year: number, scheduleId: number, amount: number) =>
    api.post<{ schedules: AdvanceSchedule[] }>(`/tax-return/${type}/${year}/advances/${scheduleId}/amount`, { amount }).then(r => r.data),

  confirmAdvance: (type: TaxpayerType, year: number, scheduleId: number, amount?: number, paidOn?: string) =>
    api.post<AdvancePaymentResult>(
      `/tax-return/${type}/${year}/advances/${scheduleId}/confirm`, { amount, paid_on: paidOn }).then(r => r.data),

  unconfirmAdvance: (type: TaxpayerType, year: number, scheduleId: number) =>
    api.post<AdvancePaymentResult>(`/tax-return/${type}/${year}/advances/${scheduleId}/unconfirm`, {}).then(r => r.data),

  confirmAllAdvances: (type: TaxpayerType, year: number, kind?: AdvanceKind) =>
    api.post<{ schedules: AdvanceSchedule[]; confirmed: number; return_prefilled: boolean }>(
      `/tax-return/${type}/${year}/advances/confirm-all`, { kind }).then(r => r.data),

  upcomingAdvances: () =>
    api.get<{ items: AdvanceSchedule[] }>(`/tax-return/advances/upcoming`).then(r => r.data),

  // Featura A — rekonciliace proti PODANÉMU přiznání (jen DPPO/po).
  reconcile: (year: number, file: File, variant?: TaxReturnVariant, seq?: number) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    return api.post<ReconcileResult>(`/tax-return/po/${year}/reconcile${vsQuery(variant, seq)}`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },

  // Převzetí podaného přiznání k DPPO: náhled (nic neukládá) a převzetí do vstupů.
  filedImportPreview: (year: number, file: File, variant?: TaxReturnVariant, seq?: number) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    return api.post<FiledImportResult>(`/tax-return/po/${year}/filed-import/preview${vsQuery(variant, seq)}`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },

  filedImport: (year: number, file: File, variant: TaxReturnVariant, seq: number | undefined, rowVersion: number) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    fd.append('row_version', String(rowVersion))
    return api.post<FiledImportResult>(`/tax-return/po/${year}/filed-import${vsQuery(variant, seq)}`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },

  // Zrušení převzetí: vyčistí převzaté vstupy a jejich zápisy v evidenci ztrát.
  cancelFiledImport: (year: number, variant: TaxReturnVariant, seq: number | undefined, rowVersion: number) =>
    api.post<{ year: number; variant: TaxReturnVariant; variant_seq: number; row_version: number }>(
      `/tax-return/po/${year}/filed-import/cancel${vsQuery(variant, seq)}`, { row_version: rowVersion }).then(r => r.data),
}
