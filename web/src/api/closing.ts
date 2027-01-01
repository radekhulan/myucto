import { api } from './client'
import type { AccountingPeriod, ReportingSettings } from './accounting'
import type { StockValuationMethod } from './stock'
import type { FirstPeriodBoundsOptions } from '@/utils/accountingPeriod'

export interface DeferredTax504Method {
  enabled: true
  version: '504-deferred-own-v1'
  first_adoption: boolean
  reference: string
  faithful_image_reason: string
  standard_departure_reason: string
  presentation_reason: string
  first_adoption_reason?: string
}
export interface DeferredTax504Title {
  reference: string
  evidence: string
  kind: 'taxable' | 'deductible'
  difference: string | number
  rate_percent: string | number
  rate_basis: string
  temporary_confirmed: boolean
  recognized_difference?: string | number
  recoverability_evidence?: string
  dimensions: Record<number, number>
  cost_center?: string | null
  project_id?: number | null
}
export interface DeferredTax504Decision {
  method: DeferredTax504Method
  titles: DeferredTax504Title[]
  opening_titles?: DeferredTax504Title[]
  prepare_accounts?: boolean
}
export interface DeferredTax504ReviewedDecision extends DeferredTax504Decision {
  source_hash: string
}
export interface DeferredTax504Cell {
  dimensions: Record<number, number>
  cost_center: string | null
  project_id: number | null
}
export interface DeferredTax504Balance extends DeferredTax504Cell {
  kind: 'asset' | 'liability'
  balance_cents: number
}
export interface DeferredTax504AssessedTitle extends DeferredTax504Cell {
  reference: string
  evidence: string
  kind: 'taxable' | 'deductible'
  temporary_confirmed: true
  difference_cents: number
  recognized_difference_cents: number
  rate_basis_points: number
  rate_basis: string
  recognized_tax_cents: number
  unrecognized_tax_cents: number
  recoverability_evidence: string | null
}
export interface DeferredTax504Phase {
  titles: DeferredTax504AssessedTitle[]
  cells: Record<string, DeferredTax504Balance> | []
  liability_cents: number
  asset_cents: number
  unrecognized_asset_cents: number
}
export interface DeferredTax504Preview {
  source_hash: string
  accounting_framework: 'cz_504'
  as_of: string
  row_version: number
  enabled: boolean
  decision: DeferredTax504Decision | null
  method: DeferredTax504Method | null
  balances: DeferredTax504Balance[]
  assessment_current: boolean
  assessment: { enabled: false; method: null } | { enabled: true; method: DeferredTax504Method; opening: DeferredTax504Phase; closing: DeferredTax504Phase }
  movements: { opening: DeferredTax504Movement[]; closing: DeferredTax504Movement[] }
}
export interface DeferredTax504Movement extends DeferredTax504Cell {
  account_code: string
  side: 'debit' | 'credit'
  amount: number
  dimensions: Record<number, number>
}



/**
 * Uzávěrka období, archiv, číselné řady a převody přes 261 (Epic F4) —
 * typovaný klient pro /api/accounting. Tenant-scoped přes X-Supplier-Id
 * (přidává api/client.ts). Mutace období nesou row_version (CAS, R4);
 * nesoulad verze vrací 409 { error: { code: 'version_conflict' } } —
 * klient má reloadnout stav. Admin-only kroky vynucuje server.
 */

// ── Období se stavem approved (F4 R2) ──────────────────────────────────────
export type ClosingPeriodStatus = 'open' | 'closing' | 'closed' | 'approved'

export interface ClosingPeriod extends Omit<AccountingPeriod, 'status'> {
  status: ClosingPeriodStatus
  row_version: number
  expired_reopen_deadline?: string | null
  closed_by?: number | null
  approved_at?: string | null
  approved_by?: number | null
  /**
   * Proč období vzniklo. `null` = založila ho účetní (API / průvodce / krok
   * „otevřít další rok"). Ostatní hodnoty znamenají, že chybějící období doplnil
   * automat — účetní tak v seznamu pozná rok, který sama nezaložila, a ví proč
   * tam je (typicky import historie z jiného systému).
   */
  created_reason?: 'posting' | 'import' | 'maintenance' | 'setup' | null
  /**
   * Prázdné období mimo souvislou řadu (typicky rok před začátkem účetnictví založený
   * zaúčtováním dokladu se starým datem), které server dovolí smazat.
   */
  deletable?: boolean
  /**
   * Jen u prvního otevřeného období: povolené konce pro jeho dnešní začátek a měsíc začátku
   * účetního roku (§ 3 odst. 2 ZoÚ, prodloužené první období).
   */
  bounds_options?: FirstPeriodBoundsOptions
  /** Označení pro uživatele (2026/2 u druhého období téhož roku). */
  label?: string
  /** Změna účetního roku a vstup do likvidace: úloha období a co s ním jde udělat. */
  year_change?: {
    role: 'before_year_change' | 'before_liquidation' | 'liquidation' | null
    can_change_year: boolean
    can_liquidate: boolean
    can_undo: boolean
  }
}

export interface PeriodStatusPayload {
  status: ClosingPeriodStatus
  row_version: number
  reason?: string
  confirm?: boolean
}

// ── Kroky průvodce (accounting_closing_steps) ──────────────────────────────
export type ClosingStepKey =
  | 'precheck'
  | 'depreciation'
  | 'fx_revaluation'
  | 'estimates'
  | 'deferrals'
  | 'provisions'
  | 'income_tax'
  | 'deferred_tax'
  | 'stock'
  | 'partner_share'
  | 'close_books'
  | 'open_next'

export type ClosingStepStatus = 'pending' | 'done' | 'skipped'

export type PrecheckSeverity = 'error' | 'warning' | 'info'

export interface PrecheckItem {
  key: string
  severity: PrecheckSeverity
  /** Splněno/bez nálezu — precheck i měsíční kontrola (D8) shodně. */
  ok: boolean
  value: unknown
  note?: string
}

// ── Měsíční kontrola (audit 2026-07, D8) ───────────────────────────────────
/**
 * Návrh doúčtování nálezu. `proposal` je null tam, kde z dat neplyne jednoznačné
 * účetní řešení — pak se otevře prázdný zápis místo dohadu k odklepnutí.
 */
export interface FindingRemedy {
  issue: string
  doc_type: string
  doc_id: number
  doc_no: string | null
  partner_name: string | null
  entry_date: string
  impact_czk: number
  detail: Record<string, unknown>
  proposal: {
    kind: string
    label: string
    description: string
    lines: { account_code: string; side: string; amount: number }[]
  } | null
}

export interface MonthlyCheckResult {
  period: ClosingPeriod
  range_from: string
  range_to: string
  checks: PrecheckItem[]
  ran_at: string
}

/** Zápis vytvořený asistentem (payload.entries[] kroku estimates/deferrals). */
export interface AssistedEntryRef {
  id: number
  /** Backend (ClosingService::createAssistedEntry) ukládá klíč entry_id. */
  entry_id?: number
  document_no?: string | null
  amount?: number
  description?: string | null
  rule_key?: string
}

// ── Krok zásob (SKLAD §3.4, uzávěrka způsobem B / ČÚS 015) ─────────────────
/** Trojice hodnot per typ zásoby (materiál 112/501, zboží 132/504, výrobky 123/583). */
export interface StockTotalsGroup {
  material: number
  goods: number
  product: number
}

/** Souhrny kroku zásob z {@see StockClosingValuation::totals} (uloženo v payload.totals). */
export interface StockTotals {
  /** Konečný stav (hodnota) k rozvahovému dni. */
  closing: StockTotalsGroup
  /** Konečný stav (množství). */
  closing_qty: StockTotalsGroup
  /** Inventurní manka (reklasifikace na 549). */
  shortage: StockTotalsGroup
  /** Inventurní přebytky (648). */
  surplus: StockTotalsGroup
}

/** Podklad k ověření (příjemky bez faktury, faktury bez příjemky) — payload.warnings. */
export interface StockWarning {
  key: string
  message: string
  items: Record<string, unknown>[]
}

export interface ClosingStepPayload {
  checks?: PrecheckItem[]
  entries?: (AssistedEntryRef | number)[]
  reversed?: (AssistedEntryRef | number)[]
  entry_id?: number
  fx_reversal_entry_id?: number | null
  profit?: number
  document_no?: string
  lines_count?: number
  detail?: FxDetailRow[]
  rate_info?: FxRateInfo[]
  bank_rows?: FxBankRow[]
  // Krok zásob (stock): totals + zaúčtované sloty + podklady; skipped nese jen `reason`.
  method?: 'A' | 'B'
  review_note?: string | null
  review_fingerprint?: string | null
  allowance_fingerprint?: string | null
  allowance_totals?: { gross: number; correction: number; net: number }
  totals?: StockTotals
  entry_ids?: Record<string, number>
  warnings?: StockWarning[]
  valuation_method?: StockValuationMethod
  reason?: string
  // Krok open_next: odkud jsou počáteční stavy dalšího roku (vypočtené / převzaté / nahrazené).
  opening_source?: 'computed' | 'taken_over' | 'replaced'
  taken_over_entry_ids?: number[]
  taken_over_accounts?: number
  replace_reason?: string
  // Krok close_books: zmražení kategorie ÚJ a přílohy k závěrce (selhání knihy nezastaví,
  // ale blokuje schválení, dokud se zmražení nepodaří).
  category_frozen?: boolean
  warning?: string
  warning_detail?: string
  notes_frozen?: boolean
  notes_warning?: string
  notes_warning_detail?: string
}

export interface ClosingStep {
  id?: number
  step_key: ClosingStepKey
  status: ClosingStepStatus
  payload: ClosingStepPayload | null
  note: string | null
  done_at: string | null
  done_by: number | null
}

/** GET /periods/{id}/closing — období + kroky + odvozené flagy (§3.4). */
export interface ClosingState {
  accounting_framework?: 'cz_504'
  /** Pořadí kroků průvodce ze serveru (u 504 jde krok Zásoby před daň). */
  step_order?: ClosingStepKey[]
  period: ClosingPeriod
  steps: ClosingStep[]
  can_start?: boolean
  /** Uložený precheck snímek už neodpovídá živým kontrolám (změnila se data,
   *  typicky uzavření předchozího období) — FE vyzve k opětovnému spuštění. */
  precheck_stale?: boolean
  can_abort?: boolean
  can_close?: boolean
  can_open_next?: boolean
  can_revert_fx_revaluation?: boolean
  can_revert_stock?: boolean
  can_revert_close_books?: boolean
  can_revert_open_next?: boolean
  expired_reopen_deadline?: string | null
  /** Krok je vyžadován k uzavření knih jen tehdy, dává-li v období smysl. */
  stock_step_required?: boolean
  stock_acquisition_precheck?: {
    import_running: boolean
    pending: Record<string, number>
    review_required: boolean
    settlements_enabled: boolean
    tax_pending?: number
  } | null
  stock_method?: 'A' | 'B'
  depreciation_step_required?: boolean
  /** Počáteční stavy dalšího roku pro krok open_next; null = krok je hotový. */
  opening_takeover?: OpeningTakeover | null
  /** Daň z příjmů je potřeba přepočítat: po jejím zaúčtování nebo potvrzení se vrátil
   *  krok, který mění výsledek hospodaření. Do přepočtu nejde uzavřít knihy. */
  income_tax_stale?: { caused_by: ClosingStepKey[]; at: string | null } | null
  /** Rok uzavřel už původní systém (převedené uzávěrkové zápisy bez source_id). Průvodce nic
   *  znovu neúčtuje a dimenze roku jsou kvůli převzaté uzávěrce zmrazené. */
  closing_taken_over?: boolean
  /** Zápisy převzaté uzávěrky vzniklé přeznačením ručních zápisů; jen tyto jde vrátit na ruční zápis. */
  relabeled_closing_entry_ids?: number[]
  /** Chybějící posouzení a stavy, se kterými server uzavření knih odmítne (pak can_close = false).
   *  closing_taken_over_residual = po převzaté uzávěrce zůstal na účtech zůstatek. */
  close_blockers?: ('deferred_tax_assessment' | 'nonprofit_tax_assessment' | 'closing_taken_over_residual' | 'partner_share_stale' | 'inventory_unresolved')[]
  /** Veřejná obchodní (`vos`) nebo komanditní (`ks`) společnost: krok Převod podílu společníkům. */
  partnership?: 'vos' | 'ks' | null
  /** Účty se zůstatkem po převzaté uzávěrce (blocker closing_taken_over_residual). */
  taken_over_residual_accounts?: string[]
  /** Navazující období, pokud už je založené (po změně účetního roku i 2026/2). */
  next_period?: { id: number; fiscal_year: number; starts_on: string; ends_on: string } | null
}

export type OpeningTakeoverStatus = 'to_create' | 'match' | 'mismatch' | 'unavailable'

export interface OpeningTakeoverDiffRow {
  account_code: string
  dimension_labels?: string[]
  cost_center?: string | null
  project_id?: number | null
  project_name?: string | null
  expected: number
  existing: number
  difference: number
}

export interface OpeningTakeover {
  status: OpeningTakeoverStatus
  next_period_id: number | null
  entries: { id: number; document_no: string | null; entry_date: string; description: string | null; source_id: number | null }[]
  diff: OpeningTakeoverDiffRow[]
  accounts: number
  /** Porovnání před uzavřením knih počítá ze zůstatků, ne ze zaúčtovaného uzávěrkového zápisu. */
  preliminary: boolean
  /** Po uzávěrce převzaté z původního systému nebo u převzaté rozvahy bez dimenzí se porovnává jen po účtech. */
  compare_level?: 'account'
  compare_reason?: 'taken_over_closing' | 'opening_without_dimensions'
  message?: string
}

// ── Featura I: audit spárovaných plateb banka↔faktura ──────────────────────
export type PaymentMatchAuditIssue = 'currency_mismatch' | 'amount_mismatch' | 'fx_on_czk_czk' | 'counterparty_mismatch'

export interface PaymentMatchAuditItem {
  match_kind: 'invoice' | 'purchase_invoice'
  doc_id: number
  doc_no: string | null
  partner_name: string
  bank_transaction_id: number
  tx_posted_at: string
  tx_currency: string
  doc_currency: string
  tx_amount: number
  doc_amount_to_pay: number
  issues: PaymentMatchAuditIssue[]
  impact_czk: number
  detail: Record<string, Record<string, unknown>>
}

// ── Kurzové rozdíly (R10) ──────────────────────────────────────────────────
export interface FxRateInfo {
  currency: string
  rate: number
  rate_date: string
  fallback_used: boolean
  /** Den vyhlášení kurzu, který platí k rozvahovému dni. */
  expected_rate_date?: string
  /** Kurz je starší než kurz platný k rozvahovému dni (ČNB ho ještě nevyhlásila nebo chybí). */
  stale?: boolean
}

/** Rozpad saldokonta per doklad (§3.2 detail). */
export interface FxDetailRow {
  doc_type: 'invoice' | 'purchase_invoice'
  doc_id: number
  varsymbol: string | null
  currency_code: string
  remaining_foreign: number
  fx_rate: number
  rate_cnb: number
  diff: number
  carrying_before?: string
  incremental_signed?: string
  account_code?: string
  /** Zůstatek z rozhodnutí účetní (ledger = doložený z deníku). */
  settlement_decision?: FxSettlementDecisionKind | null
}

export type FxSettlementDecisionKind = 'ledger' | 'exclude'
export type FxUnprovenCategory = 'currency_mismatch' | 'overpaid' | 'amount_conflict' | 'payment_conflict'
  | 'payment_reversed' | 'advance' | 'manual' | 'decision_unproven' | 'missing' | 'other'
export type FxUnprovenRemedy = 'open_document' | 'fix_payments' | FxSettlementDecisionKind | 'revoke_decision'

/** Doklad, který zastavil přecenění (422 fx_settlement_unproven, error.details.documents). */
export interface FxUnprovenDocument {
  doc_type: 'invoice' | 'purchase_invoice'
  doc_id: number
  doc_no: string
  doc_date: string | null
  partner_name: string | null
  account_id: number
  account_code: string
  currency_code: string
  line_foreign: string
  document_currency: string | null
  document_total: string | null
  category: FxUnprovenCategory
  findings: string[]
  reason: string
  nominal: string | null
  settled: string | null
  difference: string | null
  payments: {
    representation: string
    bank_transaction_id: number | null
    bank_statement_id: number | null
    cash_document_id: number | null
    date: string | null
    amount: string | null
    currency: string | null
    bank_amount: string | null
    bank_currency: string | null
    document_amount: string | null
    included: boolean
  }[]
  ledger: null
    | { complete: true; original_foreign: string; original_czk: string; settled_foreign: string; settled_czk: string; remaining_foreign: string; booked_czk: string; rate_cnb: number | null; effect: string | null }
    | { complete: false; finding: string | null; reason: string }
  decision: { id: number; decision: FxSettlementDecisionKind; reason: string | null } | null
  remedies: FxUnprovenRemedy[]
}

export interface FxSettlementDecision {
  id: number
  doc_type: 'invoice' | 'purchase_invoice'
  doc_id: number
  account_id: number
  account_code: string
  currency_code: string
  decision: FxSettlementDecisionKind
  reason: string
  proof: { doc_no?: string; remaining_foreign?: string; booked_czk?: string; document_currency?: string | null } | null
  created_at: string
  created_by_name: string | null
}

export interface FxDecisionDocumentRef {
  doc_type: 'invoice' | 'purchase_invoice'
  doc_id: number
  account_id: number
  currency_code: string
}

/** Agregovaný řádek budoucího zápisu (per účet × měna × směr). */
export interface FxAggregateLine {
  account_id?: number
  account_code?: string
  currency_code?: string
  side?: 'debit' | 'credit'
  amount?: number
  diff?: number
}

/** Editovatelný řádek banky/valutové pokladny (R10b). */
export interface FxBankRow {
  account_code: string
  currency_code: string
  foreign_balance: number | null
  ledger_czk?: number
  new_czk?: number
  diff?: number
  statement_date?: string | null
  label?: string | null
}

/** Návrh devizového zůstatku bankovního/pokladního účtu z deníku k D (R10b). */
export interface FxBankProposal {
  account_code: string
  currency_code: string
  label: string | null
  foreign_balance: number
  czk_balance: number
}

/** Přecenění jiných pohledávek a závazků 378/379 v cizí měně — automaticky z deníku. */
export interface FxLedgerLine {
  account_code: string
  label: string
  currency_code: string
  foreign_balance: number
  rate_cnb: number
  ledger_czk: number
  new_czk: number
  diff: number
  direction: 'gain' | 'loss' | null
}

export interface FxOtherItemLine extends Omit<FxLedgerLine, 'label'> {
  doc_id: number
  document_no: string | null
}

export interface FxSettlementWarning {
  code: 'payment_header_divergence'
  doc_type: 'invoice' | 'purchase_invoice'
  doc_id: number
}

export interface FxPreview {
  rate_info: FxRateInfo[]
  saldo: { lines: FxAggregateLine[]; detail: FxDetailRow[] }
  bank: { lines: FxBankRow[]; review?: { account_code: string; currencies: string[]; missing_lines: number; unmarked_balance?: number }[] }
  ledger?: { lines: FxLedgerLine[] }
  other_items?: { lines: FxOtherItemLine[] }
  proposals?: FxBankProposal[]
  totals: { loss: number; gain: number }
  warnings?: FxSettlementWarning[]
}

// ── Body mutací (§4.3) ─────────────────────────────────────────────────────
export interface RunStepPayload {
  row_version: number
  status?: 'done' | 'skipped'
  note?: string
  bank_rows?: { account_code: string; currency_code: string; foreign_balance: number }[]
  /** fx_revaluation: odůvodnění přecenění posledním známým kurzem, když kurz ČNB k rozvahovému dni chybí. */
  stale_rate_reason?: string
  /** D11 income_tax: zápisy na 591 mimo průvodce jsou daň minulých let, předpis roku jde vedle nich. */
  prior_year_outside?: boolean
  /** D9 provisions — účetní-potvrzený seznam OP per pohledávka. */
  items?: ProvisionInput[]
  partial?: boolean
  /** D11 income_tax: částka splatné daně (591/341); deferred_tax 500: odložená daň (záporná = pohledávka). */
  amount?: number
  /** Důvod odchylky ruční částky od návrhu (daň z příjmů, odložená daň). */
  reason?: string
  /** Odložená daňová pohledávka (500): potvrzené posouzení podle § 59 odst. 4 vyhlášky. */
  prudence_confirmed?: boolean
  /** §DM / Task 11 — časové rozlišení drobného majetku (deferrals): režim + volitelné %. */
  small_asset_accrual?: { mode: SmallAssetAccrualMode; pct?: number | null }
  /** §DČR / Task 12 — časové rozlišení nákladů příštích období (deferrals): trigger, částky z faktur. */
  prepaid_expense_accrual?: boolean
  deferred_revenue_accrual?: boolean
  /** partner_share: společníci a jejich podíly v % (bez podílu = rovným dílem). */
  partners?: PartnerShareInput[]
}

// ── Převod podílu na výsledku hospodaření společníkům (v.o.s., k.s.) ──────────
export interface PartnerShareInput {
  name: string
  share_pct?: number | null
}

export interface PartnerShareRow {
  name: string
  share_pct: number
  amount: number
  account_code: string
  /** false = analytiku krok při zaúčtování založí v účtové osnově. */
  account_exists: boolean
}

export type PartnerShareWarning = 'statutory_share' | 'partners_missing' | 'equal_split' | 'ks_loss' | 'booked_outside'

export interface PartnerShareBlocker {
  code: 'not_closing' | 'closing_taken_over' | 'steps_first' | 'income_tax_stale' | 'missing_account'
  message: string
  steps?: ClosingStepKey[]
  accounts?: string[]
}

/** POST /periods/{id}/closing/partner-share-preview */
export interface PartnerSharePreview {
  as_of: string
  period: { id: number; fiscal_year: number }
  applicable: boolean
  not_applicable_reason: 'legal_form' | null
  form?: 'vos' | 'ks'
  profit_before_tax?: number
  profit_after_tax?: number
  basis?: 'after_tax' | 'before_tax'
  basis_amount?: number
  /** Podíl převáděný společníkům (1 = celý výsledek, u k.s. podíl komplementářů). */
  share?: number
  share_explicit?: boolean
  has_tax_return?: boolean
  required_amount?: number
  booked_outside?: number
  booked_outside_entries?: { entry_id: number; document_no: string | null; entry_date: string; description: string | null; amount: number }[]
  /** Kladná = převod zisku, záporná = úhrada ztráty společníky. */
  to_book?: number
  kind?: 'profit' | 'loss' | 'zero'
  debit_account?: string
  credit_account?: string
  partner_account?: string
  partners?: PartnerShareRow[]
  partners_input?: PartnerShareInput[]
  partners_source?: 'request' | 'step' | 'previous_period' | 'none'
  equal_split?: boolean
  warnings?: PartnerShareWarning[]
  blockers?: PartnerShareBlocker[]
  closing_taken_over?: boolean
  existing_entry_id?: number | null
  existing_amount?: number | null
  existing_document_no?: string | null
  booked_own?: number
  /** Zaúčtovaný převod už neodpovídá výsledku hospodaření (uzavření knih ho odmítne). */
  stale?: boolean
}

// ── §DM / Task 11: časové rozlišení drobného majetku (381 = volitelná politika) ──
export type SmallAssetAccrualMode = 'none' | 'pro_rata' | 'flat_pct'

export interface SmallAssetAccrualItem {
  small_asset_id: number
  name: string
  document_ref: string | null
  acquisition_date: string
  // EP-15: datum uvedení do užívání (kotva pro_rata) + doložená doba použitelnosti (měsíce).
  in_use_date?: string
  useful_months?: number | null
  price: number
  status: string
  fraction: number | null
  // U flat_pct je null — odklad se počítá z obratu 501.200, ne per-kartu (karta je jen evidence).
  deferred_amount: number | null
}

export interface SmallAssetAccrualPreview {
  as_of: string
  period: { id: number; fiscal_year: number; starts_on: string; ends_on: string }
  mode: SmallAssetAccrualMode
  pct: number | null
  period_days: number
  items: SmallAssetAccrualItem[]
  total: number
  // EP-15: test přiměřenosti paušálu — báze 501.200 vs zdokumentovaný limit významnosti.
  materiality: { base: number; limit: number | null; passes: boolean } | null
  cards_total: number
  breakdown_501_small_asset: number
  cards_vs_501_diff: number
  existing: { entry_id: number; mode: string | null; pct: number | null; amount: number | null } | null
  /** Odklad zaúčtovaný v roce jinými zápisy než krokem (ruční interní doklad, převod). */
  booked_outside?: { amount: number; entries: { entry_id: number; document_no: string | null; entry_date: string; amount: number }[] } | null
  closing_taken_over?: boolean
  /** Proč krok nový odklad nezaúčtuje (server zaúčtování odmítne). */
  post_blocked?: 'closing_taken_over' | 'booked_outside' | null
}

// ── §DČR / Task 12: časové rozlišení nákladů příštích období (381 z faktur a ostatních závazků) ──
/** Časové rozlišení nákladů příštích období (381) z řádků přijatých faktur a ostatních závazků. */
export interface PrepaidExpenseAccrualItem {
  source: 'purchase_invoice' | 'other_item'
  item_id: number
  purchase_invoice_id: number | null
  other_item_id: number | null
  vendor_invoice_number: string
  description: string
  currency_code: string
  total_without_vat: number
  total_czk: number
  credit_account: string
  accrual_from: string
  accrual_to: string
  total_days: number
  deferred_days: number
  fraction: number
  deferred_amount: number
  // EP-15: harmonogram rozpouštění po (kalendářních) obdobích; Σ = deferred_amount.
  release_schedule?: { fiscal_year: number; amount: number }[]
}

export interface PrepaidExpenseAccrualPreview {
  as_of: string
  period: { id: number; fiscal_year: number; starts_on: string; ends_on: string }
  next_period_start: string
  items: PrepaidExpenseAccrualItem[]
  documents: { source: 'purchase_invoice' | 'other_item'; purchase_invoice_id: number | null; other_item_id: number | null; vendor_invoice_number: string; deferred_amount: number }[]
  by_account: Record<string, number>
  total: number
  existing: { entry_id: number; amount: number | null } | null
}

/** Časové rozlišení výnosů příštích období (384) z řádků vydaných faktur, členských předpisů NNO a ostatních pohledávek. */
export interface DeferredRevenueAccrualItem {
  source: 'invoice' | 'nonprofit_membership' | 'other_item'
  item_id: number
  invoice_id: number | null
  membership_case_id: number | null
  other_item_id: number | null
  invoice_number: string
  description: string
  currency_code: string
  total_without_vat: number
  total_czk: number
  debit_account: string
  accrual_from: string
  accrual_to: string
  total_days: number
  deferred_days: number
  fraction: number
  deferred_amount: number
  release_schedule: { fiscal_year: number; amount: number }[]
}

export interface DeferredRevenueAccrualPreview {
  as_of: string
  period: { id: number; fiscal_year: number; starts_on: string; ends_on: string }
  next_period_start: string
  items: DeferredRevenueAccrualItem[]
  documents: { source: 'invoice' | 'nonprofit_membership' | 'other_item'; invoice_id: number | null; membership_case_id: number | null; other_item_id: number | null; invoice_number: string; deferred_amount: number }[]
  by_account: Record<string, number>
  total: number
  existing: { entry_id: number; amount: number | null } | null
}

// ── D9: opravné položky k pohledávkám ──────────────────────────────────────
/**
 * Paragraf zákona o rezervách, pod kterým se zákonná OP uplatňuje. Rozhoduje
 * o řádku tabulky C přílohy č. 1 II. oddílu DPPO (VetaG): §8 → ř. 3/4,
 * §8a → ř. 6/7, §8b → ř. 8/9, §8c → ř. 10/11. Bez něj se rozpad nevygeneruje.
 */
export type LegalProvisionSection = '8' | '8a' | '8b' | '8c' | null

export interface ProvisionItem {
  invoice_id: number
  document_no: string
  partner_id: number | null
  partner_name: string
  issue_date: string | null
  due_date: string
  days_overdue: number
  months_overdue: number
  remaining: number
  currency_code: string | null
  legal_section: '8a' | '8c' | null
  suggested_legal_pct: number
  suggested_legal_amount: number
  suggested_acct_amount: number
  potentially_time_barred: boolean
  warning: string | null
  existing: { entry_id: number | null; legal_amount: number; acct_amount: number; legal_section: LegalProvisionSection } | null
}

export interface ProvisionsPreview {
  as_of: string
  period: { id: number; fiscal_year: number }
  items: ProvisionItem[]
  pagination: { page: number; per_page: number; total: number }
  totals_scope: 'all'
  page_totals: { remaining: number; suggested_legal: number; existing_legal: number; existing_acct: number }
  totals: { remaining: number; suggested_legal: number; existing_legal: number; existing_acct: number }
  rules: { legal_8a_50_months: number; legal_8a_100_months: number; legal_8c_months: number; legal_8c_limit: number; limitation_warning_months: number }
}

// ── K10: návrh dohadných položek pasivních (389) ───────────────────────────
export interface EstimateSuggestItem {
  vendor_id: number
  vendor_name: string
  rule_key: 'estimate.liability'
  months_present: number
  sample_count: number
  last_invoice_date: string
  suggested_amount: number
  counter_account: string | null
  currency_code: string
  reason: 'recurring_missing_last_month'
  description: string
}

export interface EstimatesSuggest {
  as_of: string
  period: { id: number; fiscal_year: number }
  items: EstimateSuggestItem[]
  totals: { suggested_amount: number; count: number }
  rules: { target_month: string; min_recurring_months: number; sample_size: number }
}

export interface ProvisionInput {
  invoice_id: number
  legal_amount: number
  acct_amount: number
  /** Paragraf ZoR zvolený účetní — podklad rozpadu tabulky C DPPO (VetaG). */
  legal_section?: LegalProvisionSection
  note?: string
  document_no?: string
}

// ── D11: splatná daň z příjmů ──────────────────────────────────────────────
/** Náhled odložené daně u ostatních firem (vyhláška 500, ČÚS 003). */
export interface DeferredTaxPreview {
  as_of: string
  period: { id: number; fiscal_year: number }
  taxpayer_type: string | null
  applicable: boolean
  /** Proč se daň neúčtuje: fyzická osoba, nebo v.o.s. (základ daně se daní u společníků). */
  not_applicable_reason?: 'fo' | 'partnership_vos' | null
  computation: {
    rate: number
    rate_year: number
    rate_is_fallback: boolean
    titles: { key: string; label: string; difference: number; kind: string }[]
    net_difference: number
    deferred_tax: number
    kind: string
    requires_prudence_check: boolean
    warnings: string[]
  } | null
  balance_481: number
  balance_592: number
  /** Kladný = dozúčtovat závazek, záporný = snížit ho nebo zaúčtovat pohledávku. */
  movement: number
  existing_entry_id: number | null
  existing_amount: number | null
}

export interface IncomeTaxPreview {
  as_of: string
  period: { id: number; fiscal_year: number }
  suggested_amount: number | null
  suggested_source: 'finalized_return' | 'computed_from_ledger' | 'computed_from_assessment' | null
  /** Proč návrh chybí (u 504 např. chybějící nebo zastaralé daňové posouzení). */
  suggested_unavailable?: { code: string; message: string; /** Bez voleb přiznání by výpočet prošel, opravit je potřeba přiznání. */ origin?: 'return_inputs' } | null
  /** Přiznání, jehož uložené volby dopočet použil; null = za rok žádné uložené volby nejsou.
   *  `problem` = proč by finalizace přiznání s těmito volbami odmítla. */
  suggested_inputs?: { variant: 'radne' | 'opravne' | 'dodatecne'; variant_seq: number; status: 'draft' | 'final'; problem: { code: string; message: string } | null } | null
  has_finalized_return: boolean
  /** Posouzení finalizovaného DPPO, ze kterého je návrh, proti účetnictví (vh_differs_tax_same
   *  = drobný rozdíl VH bez dopadu na daň, jen informace). */
  return_books?: { current: boolean | null; reason: string; vh_difference?: number } | null
  taxpayer_type: string | null
  applicable: boolean
  /** Proč se daň neúčtuje: fyzická osoba, nebo v.o.s. (základ daně se daní u společníků). */
  not_applicable_reason?: 'fo' | 'partnership_vos' | null
  rate_hint: number
  /** Zůstatky před uzávěrkou roku (bez zápisů uzavření knih, i převzatých). */
  balance_341: number
  balance_591: number
  /** Daň zaúčtovaná v roce na 591 (bez uzavření knih) a z toho mimo zápis průvodce. */
  booked_amount?: number | null
  booked_outside_wizard?: number | null
  /** Zápisy, ze kterých daň mimo průvodce pochází (pozná se daň minulých let). */
  booked_outside_entries?: { entry_id: number; document_no: string | null; entry_date: string; description: string | null; amount: number }[]
  /** Předpis roku zaúčtovaný vedle zápisů potvrzených jako daň minulých let. */
  existing_prior_year_outside?: number | null
  /** Rok uzavřel už původní systém: daň se jen potvrdí, znovu se neúčtuje. */
  closing_taken_over?: boolean
  /** Krok potvrzený bez nového zápisu (daň v deníku mimo průvodce). */
  existing_booked_outside?: 'taken_over' | 'other_entries' | null
  existing_entry_id: number | null
  /** U 504 se daň zařazuje do hlavní nebo hospodářské činnosti. */
  activity_required?: boolean
  existing_activity?: 'main' | 'economic' | null
  existing_amount: number | null
}

// ── D10: rozdělení výsledku hospodaření ────────────────────────────────────
export interface ProfitDistribution500Preview {
  accounting_framework?: 'cz_500'
  /** null, když se rozděluje výsledek z počátečních stavů prvního roku v MyÚčtu (source = opening). */
  approved_period: { id: number; fiscal_year: number; status: string } | null
  source?: 'approved_period' | 'opening'
  source_fiscal_year?: number
  target_period: { id: number; fiscal_year: number; row_version: number; starts_on: string; ends_on: string }
  balance_431: number
  available_profit: number
  retained_profit: number
  uncovered_loss: number
  distributable_resources: number
  is_loss: boolean
  withholding_rate: number
  existing_entry_id: number | null
}

export interface ResultDecision504Cell {
  key: string
  account_code: string
  dimensions: Record<number, number>
  cost_center: string | null
  project_id: number | null
  available: number
  available_cents: number
  source_line_ids: number[]
}
export type ResultDecision504Role = 'result.retained_profit' | 'result.funds' | 'result.own_equity'
export interface ResultDecision504Allocation { cell_key: string; role: ResultDecision504Role; amount: number; account_code?: string }
export interface ResultDecision504Payload {
  decision_date: string
  decision_reference: string
  decision_authority: string
  target_row_version: number
  snapshot_hash: string
  allocations: ResultDecision504Allocation[]
}
export interface ProfitDistribution504Preview {
  accounting_framework: 'cz_504'
  as_of: string
  approved_period: ProfitDistribution500Preview['approved_period']
  source?: ProfitDistribution500Preview['source']
  source_fiscal_year?: number
  target_period: ProfitDistribution500Preview['target_period']
  available_profit: number
  pending_account: string
  cells: ResultDecision504Cell[]
  resources: ResultDecision504Cell[]
  dimension_labels: Record<number, string>
  snapshot_hash: string
  target_roles: { role: ResultDecision504Role; account_code: string }[]
  existing_entry_id: number | null
  decision: (Omit<ResultDecision504Payload, 'target_row_version'> & { entry_id: number; target_period_id: number; cells: ResultDecision504Cell[] }) | null
}
export type ProfitDistributionPreview = ProfitDistribution500Preview | ProfitDistribution504Preview

export interface ProfitDistributionAllocation {
  account_code: string
  amount: number
  kind: 'retained' | 'fund' | 'shares' | 'loss_coverage'
}

export interface ProfitDistributionPayload {
  decision_date: string
  target_row_version: number
  allocations: ProfitDistributionAllocation[]
  withholding_rate?: number
}

export interface AssistedEntryPayload {
  row_version: number
  step: 'estimates' | 'deferrals'
  rule_key: string
  amount: number
  description: string
  counter_account?: string
}

// ── Číselné řady (R13) ─────────────────────────────────────────────────────
export type SeriesCode =
  | 'closing' | 'opening' | 'fx' | 'transfer' | 'manual'
  | 'cash_in' | 'cash_out'
  | 'stock_in' | 'stock_out' | 'stock_transfer'
  | 'offset' | 'purchase_order'
  | 'other_receivable' | 'other_payable'

/**
 * Výchozí prefixy řad = zrcadlo DocumentSeriesService::DEFAULT_PREFIXES. Řádek řady
 * v DB vzniká lazy až prvním výdejem čísla, takže UI z nich skládá dosud neexistující
 * řady, aby šly nastavit dopředu (převzetí řady z jiného systému).
 */
export const SERIES_DEFAULT_PREFIXES: Record<SeriesCode, string> = {
  closing: 'UZ',
  opening: 'OT',
  fx: 'KR',
  transfer: 'PP',
  manual: 'ID',
  cash_in: 'PPD',
  cash_out: 'VPD',
  stock_in: 'PRI',
  stock_out: 'VYD',
  stock_transfer: 'PRE',
  offset: 'ZAP',
  purchase_order: 'OBJ',
  other_receivable: 'OP',
  other_payable: 'OZ',
}

/**
 * Řady vázané na účetní deník = zrcadlo `DocumentSeriesService::DOUBLE_ENTRY_ONLY_SERIES`.
 * Daňová evidence je nevydává (a server je pro ni ani nevrací), pokladní / skladové /
 * objednávkové řady naopak používá.
 */
export const SERIES_DOUBLE_ENTRY_ONLY: SeriesCode[] = ['closing', 'opening', 'fx', 'transfer', 'manual', 'offset']

export interface DocumentSeries {
  id?: number
  series_code: SeriesCode
  /** 0 = společná řada firmy, >0 = vlastní řada pokladny (cash_*) nebo druhu ostatní položky (other_*). */
  register_id?: number
  /** Název pokladny u vlastní řady — jen pro zobrazení (BE dopočítává). */
  register_name?: string | null
  /** Název vlastního druhu ostatní položky u jeho vlastní řady (other_receivable / other_payable). */
  kind_name?: string | null
  /** Kód vestavěného druhu ostatní položky u jeho vlastní řady (název je v překladech). */
  kind_builtin_code?: string | null
  fiscal_year: number
  prefix: string
  /** Šablona čísla ({PREFIX}/{YYYY}/{YY}/{C+}); null = vestavěné {PREFIX}-{YYYY}-{CCCC}. */
  number_format: string | null
  next_number: number
}

/** Aspoň jedna položka; number_format = '' vrátí řadu na vestavěnou šablonu. */
export interface DocumentSeriesPatch {
  register_id?: number
  prefix?: string
  number_format?: string | null
  next_number?: number
}

// ── Převod přes 261 (R14) ──────────────────────────────────────────────────
export interface TransferPayload {
  date_out: string
  date_in: string
  amount: number
  account_from: string
  account_to: string
  description?: string
  force?: boolean
}

export interface TransferResult {
  entries?: { id: number; document_no: string | null }[]
  document_no?: string
}

// ── Podklad DPPO (R19, TaxBaseReportAction) ────────────────────────────────
export interface TaxBaseDisposalRow {
  asset_id: number
  inventory_number: string
  name: string
  disposal_date: string
  disposal_type: string
  disposal_price: number | null
  /** null = daňová ZC není známa (odpisovaný majetek bez daňové historie) */
  tax_residual_value: number | null
  tax_residual_source?: 'tax_entries' | 'section_30g' | 'by_accounting' | 'non_depreciable' | 'opening' | 'unknown'
  accounting_residual_value: number | null
  accounting_residual_source?: 'disposal_entry' | 'linked_entry' | 'card'
  deductibility: 'full' | 'none' | 'limited'
  note: string
}

/** Výsledek zaúčtování odpisů v kroku 2 uzávěrky (shodný tvar s modulem Majetek). */
export interface DepreciationBookResult {
  booked: number
  skipped: number
  total_accounting: number
  total_tax: number
  errors: { asset_id: number; code: string }[]
  /** Rok uzavřel původní program (převzatá uzávěrka): účetní odpisy se neúčtovaly. */
  accounting_skipped?: 'closing_taken_over'
}

export interface TaxBaseAdjustments {
  fiscal_year: number
  period: { id: number; starts_on: string; ends_on: string }
  depreciation: { tax_total: number; accounting_total: number; difference: number; warnings?: string[]; note: string }
  disposals: TaxBaseDisposalRow[]
  /** § 24/2/w ZDP — stejná čísla jako ř. 40 přiznání DPPO (SecuritiesSaleCostLimit). */
  securities?: {
    shares_cost: number
    other_cost: number
    income: number
    addback: number
    review_amount: number
    accounts: { account_code: string; name: string; kind: 'shares' | 'other' | 'income'; amount: number }[]
  }
  info: {
    estimates_388_balance: number
    estimates_389_balance: number
    fx_revaluation_loss_563: number
    fx_revaluation_gain_663: number
  }
  note: string
}

// ── Nastavení účetnictví F4 (statutory_audit / manual_doc_series / fx_reversal_at_open) ──
export interface AccountingClosingSettings extends ReportingSettings {
  statutory_audit?: boolean | number
  manual_doc_series?: boolean | number
  fx_reversal_at_open?: boolean | number
  // §DM / Task 14 — účetní politika časového rozlišení drobného majetku na 381 (§7 ZoÚ).
  small_asset_accrual_mode?: SmallAssetAccrualMode
  small_asset_accrual_pct?: number | null
  // § 35 vyhl. 500/2002 — řádky VZZ, které firma počítá do čistého obratu nad I. + II.
  net_turnover_extra_rows?: NetTurnoverSelection
  net_turnover_extra_row_options?: Record<keyof NetTurnoverExtraRows, NetTurnoverRowOption[]>
  // Minulé období výkazů s výjimkami mapování platnými v minulém roce (jako uzavřený výkaz).
  comparative_from_prior_year?: boolean | number
  // Souhrnné vykázání daňových pohledávek a závazků vůči FÚ (§ 58 odst. 2 vyhl. 500/2002 Sb.).
  tax_authority_offset?: boolean | number
  /** Od kterého účetního období se daně vykazují souhrnně; null = všechna. */
  tax_authority_offset_from_year?: number | null
}

export interface NetTurnoverExtraRows {
  income_statement: string[]
  income_statement_purpose: string[]
}

export type NetTurnoverSelection = NetTurnoverExtraRows & { accounts?: string[] }

export interface NetTurnoverRowOption {
  code: string
  label: string
}

/**
 * Nezávazný podklad k výběru výnosů obchodního modelu (§ 1a odst. 2 ZoÚ).
 *
 * Podle KATEGORIE účetní jednotky to předvyplnit nejde: čistý obrat je jedním
 * z kritérií, ze kterých se kategorie teprve určuje. Napovídá proto zapsaná
 * činnost (CZ-NACE) a obraty jednotlivých řádků.
 */
export interface NetTurnoverHints {
  revenue_accounts?: { code: string; name: string }[]
  nace: { code: string; display: string; name: string | null; status: string } | null
  /** Klíč důvodu návrhu; texty drží frontend, aby zůstaly v obou locale. */
  suggestion_reason: string | null
  suggested_rows: NetTurnoverExtraRows
  /** Vždy `false` — návrh je pomůcka, rozhodnutí je na účetní jednotce. */
  suggestions_binding: false
  period: { id: number; fiscal_year: number; starts_on: string; ends_on: string } | null
  amounts: Partial<Record<keyof NetTurnoverExtraRows, Record<string, number>>>
  /** `false` = obraty neznáme (není období / výkaz nejde sestavit) — nesmí se nic skrýt. */
  amounts_available: boolean
}

// ── API klienti ────────────────────────────────────────────────────────────
export const closingApi = {
  state: (periodId: number) =>
    api.get<ClosingState>(`/accounting/periods/${periodId}/closing`).then(r => r.data),
  start: (periodId: number, rowVersion: number) =>
    api.post<ClosingState>(`/accounting/periods/${periodId}/closing/start`, { row_version: rowVersion }).then(r => r.data),
  abort: (periodId: number, rowVersion: number) =>
    api.post<ClosingState>(`/accounting/periods/${periodId}/closing/abort`, { row_version: rowVersion }).then(r => r.data),
  fxPreview: (periodId: number, bankRows?: { account_code: string; currency_code: string; foreign_balance: number }[]) => {
    const params: Record<string, string> = {}
    if (bankRows) params.bank_rows = JSON.stringify(bankRows)
    return api.get<FxPreview>(`/accounting/periods/${periodId}/closing/fx-preview`, { params }).then(r => r.data)
  },
  fxDecisions: (periodId: number) =>
    api.get<{ items: FxSettlementDecision[] }>(`/accounting/periods/${periodId}/closing/fx-decisions`).then(r => r.data.items),
  fxDecide: (periodId: number, decision: FxSettlementDecisionKind, reason: string, documents: FxDecisionDocumentRef[]) =>
    api.post<{ created: number; ids: number[] }>(`/accounting/periods/${periodId}/closing/fx-decisions`, { decision, reason, documents }).then(r => r.data),
  fxRevokeDecision: (periodId: number, decisionId: number) =>
    api.delete<{ revoked: boolean }>(`/accounting/periods/${periodId}/closing/fx-decisions/${decisionId}`).then(r => r.data),
  // D9 — náhled OP k pohledávkám (aging 311 + návrh §8a/§8c).
  deferredTax504Preview: (periodId: number, decision?: DeferredTax504Decision) =>
    (decision ? api.post<DeferredTax504Preview>(`/accounting/periods/${periodId}/closing/deferred-tax-504-preview`, decision)
      : api.get<DeferredTax504Preview>(`/accounting/periods/${periodId}/closing/deferred-tax-preview`)).then(r => r.data),
  deferredTax504Run: (periodId: number, rowVersion: number, decision: DeferredTax504ReviewedDecision) =>
    api.post(`/accounting/periods/${periodId}/closing/steps/deferred_tax/run`, { row_version: rowVersion, decision_504: decision }).then(r => r.data),
  provisionsPreview: (periodId: number, page = 1) =>
    api.get<ProvisionsPreview>(`/accounting/periods/${periodId}/closing/provisions-preview`, { params: { page } }).then(r => r.data),
  // K10 — návrh dohadných položek pasivních (opakující se náklad bez faktury k rozvahovému dni).
  estimatesSuggest: (periodId: number) =>
    api.get<EstimatesSuggest>(`/accounting/periods/${periodId}/closing/estimates-suggest`).then(r => r.data),
  // D11 — náhled podkladu splatné daně (DPPO + zůstatky 341/591).
  deferredTaxPreview: (periodId: number) =>
    api.get<DeferredTaxPreview>(`/accounting/periods/${periodId}/closing/deferred-tax-preview`).then(r => r.data),
  incomeTaxPreview: (periodId: number) =>
    api.get<IncomeTaxPreview>(`/accounting/periods/${periodId}/closing/income-tax-preview`).then(r => r.data),
  // Převod podílu na VH společníkům (v.o.s., k.s.); bez `partners` uložený seznam kroku.
  partnerSharePreview: (periodId: number, partners?: PartnerShareInput[]) =>
    api.post<PartnerSharePreview>(`/accounting/periods/${periodId}/closing/partner-share-preview`, partners ? { partners } : {}).then(r => r.data),
  // §DM / Task 11 — náhled časového rozlišení drobného majetku (381/501) dle režimu.
  smallAssetAccrualPreview: (periodId: number, mode?: SmallAssetAccrualMode, pct?: number | null, materialityLimit?: number | null) => {
    const params: Record<string, string> = {}
    if (mode) params.mode = mode
    if (pct != null) params.pct = String(pct)
    // Limit z formuláře, ještě neuložený — bez něj náhled hlásí „limit chybí" i poté,
    // co ho účetní vyplní, a přiměřenost si nejde ověřit před zápisem.
    if (materialityLimit != null) params.materiality_limit = String(materialityLimit)
    return api.get<SmallAssetAccrualPreview>(`/accounting/periods/${periodId}/closing/small-asset-accrual-preview`, { params }).then(r => r.data)
  },
  // §DČR / Task 12 — náhled časového rozlišení nákladů příštích období (381/5xx z faktur).
  prepaidExpenseAccrualPreview: (periodId: number) =>
    api.get<PrepaidExpenseAccrualPreview>(`/accounting/periods/${periodId}/closing/prepaid-expense-accrual-preview`).then(r => r.data),
  deferredRevenueAccrualPreview: (periodId: number) =>
    api.get<DeferredRevenueAccrualPreview>(`/accounting/periods/${periodId}/closing/deferred-revenue-accrual-preview`).then(r => r.data),
  // D10 — rozdělení výsledku hospodaření (431 → 428/429/364…).
  profitDistributionPreview: (periodId: number, decisionDate?: string) =>
    (decisionDate
      ? api.get<ProfitDistributionPreview>(`/accounting/periods/${periodId}/profit-distribution/preview`, { params: { decision_date: decisionDate } })
      : api.get<ProfitDistributionPreview>(`/accounting/periods/${periodId}/profit-distribution/preview`)).then(r => r.data),
  profitDistribution: (periodId: number, payload: ProfitDistributionPayload | ResultDecision504Payload) =>
    api.post(`/accounting/periods/${periodId}/profit-distribution`, payload).then(r => r.data),
  profitDistributionRevert: (periodId: number, targetRowVersion: number) =>
    api.post(`/accounting/periods/${periodId}/profit-distribution/revert`, { target_row_version: targetRowVersion }).then(r => r.data),
  /**
   * Zaúčtování odpisů roku v kroku 2 uzávěrky. Jediná cesta, která umí zapsat odpisy do
   * období ve stavu `closing` — modul Majetek účtuje striktně do otevřeného období, takže
   * po zahájení uzávěrky tam už neprojde (`period_not_open`).
   */
  bookDepreciation: (periodId: number) =>
    api.post<DepreciationBookResult>(`/accounting/periods/${periodId}/closing/book-depreciation`, {})
      .then(r => r.data),
  runStep: (periodId: number, step: ClosingStepKey, payload: RunStepPayload) =>
    api.post(`/accounting/periods/${periodId}/closing/steps/${step}/run`, payload).then(r => r.data),
  revertStep: (periodId: number, step: ClosingStepKey, rowVersion: number) =>
    api.post(`/accounting/periods/${periodId}/closing/steps/${step}/revert`, { row_version: rowVersion }).then(r => r.data),
  createEntry: (periodId: number, payload: AssistedEntryPayload) =>
    api.post(`/accounting/periods/${periodId}/closing/entries`, payload).then(r => r.data),
  reverseEntry: (periodId: number, entryId: number, rowVersion: number) =>
    api.post(`/accounting/periods/${periodId}/closing/entries/${entryId}/reverse`, { row_version: rowVersion }).then(r => r.data),
  /** Ruční uzávěrkové zápisy → převzatá uzávěrka (`revert` = zpět na ruční zápis). Důvod je povinný. */
  relabelTakenOverClosing: (periodId: number, entryIds: number[], reason: string, revert = false) =>
    api.post<{ period_id: number; entry_ids: number[]; revert: boolean }>(`/accounting/periods/${periodId}/closing/taken-over-closing`,
      { entry_ids: entryIds, reason, revert }).then(r => r.data),
  close: (periodId: number, rowVersion: number, override?: { override_unposted: true; override_reason: string }) =>
    api.post(`/accounting/periods/${periodId}/close`, { row_version: rowVersion, ...(override ?? {}) }).then(r => r.data),
  openNext: (periodId: number, rowVersion: number, replace?: { replace_taken_over_opening: true; replace_reason: string }) =>
    api.post(`/accounting/periods/${periodId}/open-next`, { row_version: rowVersion, ...(replace ?? {}) }).then(r => r.data),
  // Stavový automat období (R2) — closed→approved, approved→closed, closed→open (reason ≥ 10 znaků).
  setPeriodStatus: (periodId: number, payload: PeriodStatusPayload) =>
    api.post<ClosingPeriod>(`/accounting/periods/${periodId}/status`, payload).then(r => r.data),
  // Návrh doúčtování k jednomu nálezu. Server si nález spočítá znovu — částku zápisu
  // nesmí určovat klient a mezitím vyřešený nález vrátí 404 místo návrhu.
  findingRemedy: (periodId: number, docType: string, docId: number, issue: string) =>
    api.get<FindingRemedy>(`/accounting/periods/${periodId}/finding-remedy`, {
      params: { doc_type: docType, doc_id: docId, issue },
    }).then(r => r.data),
  // Detail JEDNÉ kontroly načtený živě. Popup se nesmí plnit z uloženého snímku kroku —
  // ten je useknutý na deset položek a je z okamžiku běhu prechecku, takže po opravě
  // dokladu ukazoval už vyřešené nálezy.
  checkFindings: (periodId: number, key: string, dateFrom?: string, dateTo?: string) =>
    api.get<{ key: string; severity: string; ok: boolean; value: unknown }>(
      `/accounting/periods/${periodId}/checks/${key}`,
      { params: { date_from: dateFrom, date_to: dateTo } },
    ).then(r => r.data),
  // Měsíční kontrola (D8) — buildChecks nad libovolným rozsahem, kdykoli, bez uzávěrky.
  monthlyCheck: (periodId: number, dateFrom?: string, dateTo?: string) =>
    api.get<MonthlyCheckResult>(`/accounting/periods/${periodId}/monthly-check`, {
      params: { date_from: dateFrom, date_to: dateTo },
    }).then(r => r.data),
  // Příloha k účetní závěrce (§ 18/1/c ZoÚ, § 39/39a/39b vyhl. 500/2002) — sekce se
  // ukládají per fiskální rok, takže doplnit jde i u uzavřeného období (příloha se
  // typicky dopisuje v průběhu uzávěrky i po ní).
  statementNotes: (periodId: number) =>
    api.get<StatementNotes>(`/accounting/periods/${periodId}/statement-notes`).then(r => r.data),
  saveStatementNote: (periodId: number, section: string, content: string | null) =>
    api.put<StatementNotes>(`/accounting/periods/${periodId}/statement-notes/${section}`, { content }).then(r => r.data),
  // Převzetí loňských textů. Vědomý krok účetní, ne předvyplnění při načtení stránky —
  // loňská věta může být letos nepravdivá a příloha je součástí účetní závěrky.
  carryOverStatementNotes: (periodId: number) =>
    api.post<{ carried: string[]; notes: StatementNotes }>(
      `/accounting/periods/${periodId}/statement-notes/carry-over`,
    ).then(r => r.data),
}

// ── Příloha k účetní závěrce (§ 18/1/c) ─────────────────────────────────────
export interface StatementNotesSection {
  readonly?: boolean
  key: string
  label: string
  legal: string
  /** Upozornění k sekci: co aplikace nedopočítává a co proto musí doplnit účetní. */
  hint: string | null
  scope: 'all' | 'audited' | 'large' | 'full504'
  auto: boolean
  content: string | null
  suggestion?: string | null
  filled: boolean
  /** Rok, ze kterého je text převzatý a účetní ho ještě nepotvrdila. */
  carried_over_from_year: number | null
}

export interface StatementNotes {
  accounting_framework?: 'cz_504'
  legal_basis?: string
  scope?: 'full' | 'small'
  period?: { id: number; starts_on: string; ends_on: string }
  fiscal_year: number
  category: string
  scopes: string[]
  sections: StatementNotesSection[]
  missing: string[]
  complete: boolean
  carry_over: { source_year: number; available: number }
}

// ── Měkký zámek účtování k datu (B8) ────────────────────────────────────────
export interface PeriodLock {
  locked_until: string | null
}

export const periodLockApi = {
  get: () => api.get<PeriodLock>('/accounting/period-lock').then(r => r.data),
  update: (lockedUntil: string | null, reason: string) =>
    api.put<PeriodLock>('/accounting/period-lock', { locked_until: lockedUntil, reason }).then(r => r.data),
}

export const seriesApi = {
  list: () => api.get<DocumentSeries[]>('/accounting/document-series').then(r => r.data),
  update: (code: SeriesCode, year: number, patch: DocumentSeriesPatch) =>
    api.put<DocumentSeries[]>(`/accounting/document-series/${code}/${year}`, patch).then(r => r.data),
}

export const transferApi = {
  create: (payload: TransferPayload) =>
    api.post<TransferResult>('/accounting/journal/transfer', payload).then(r => r.data),
}

export const taxBaseApi = {
  get: (fiscalYear: number) =>
    api.get<TaxBaseAdjustments>('/accounting/reports/tax-base-adjustments', { params: { fiscal_year: fiscalYear } }).then(r => r.data),
}

export const closingSettingsApi = {
  checkTurnover: (selection: NetTurnoverSelection, periodId?: number) =>
    api.put<{ amount: number | null; fiscal_year: number | null }>('/accounting/reporting-settings', {
      turnover_preview_only: true, net_turnover_extra_rows: selection, turnover_period_id: periodId,
    }).then(r => r.data),
  get: () => api.get<AccountingClosingSettings>('/accounting/reporting-settings').then(r => r.data),
  // Vlastní volání: kvůli obratům se na serveru sestavuje celý VZZ, takže to
  // nesmí zdržovat načtení samotného nastavení.
  netTurnoverHints: (periodId?: number) =>
    api.get<NetTurnoverHints>('/accounting/reporting-settings/net-turnover-hints', { params: { turnover_period_id: periodId } }).then(r => r.data),
  update: (payload: AccountingClosingSettings) =>
    api.put<AccountingClosingSettings>('/accounting/reporting-settings', payload).then(r => r.data),
}

export type AverageEmployeesSource = 'period' | 'supplier' | 'payroll' | 'none'
export type AverageEmployeesMonthSource = 'takeover' | 'carried' | 'payroll' | 'employment'

export interface AverageEmployeesSuggestion {
  from: string
  to: string
  months: number
  value: number
  exact: string
  rounded: number
  monthly: Array<{ month: string; days: number; source: AverageEmployeesMonthSource; reference_month: string | null; fte: number; headcount: number }>
  employments: Array<{ id: number; code: string; relation_type: string; counted: boolean; average: number; months: Record<string, number>; notes: string[] }>
  /** Rozpis po vztazích jen s přístupem ke mzdám; jinak je `employments` prázdné. */
  employments_hidden?: boolean
  notes: string[]
}

/** Průměrný přepočtený počet zaměstnanců období (AverageEmployeesAction). */
export interface AverageEmployees {
  period_id: number
  starts_on: string
  ends_on: string
  value: number | null
  source: AverageEmployeesSource
  period_value: number | null
  supplier_value: number | null
  suggestion: AverageEmployeesSuggestion | null
  mismatch: boolean
  warning: string | null
}

export const averageEmployeesApi = {
  get: (periodId: number) =>
    api.get<AverageEmployees>(`/accounting/periods/${periodId}/average-employees`).then(r => r.data),
  update: (periodId: number, avgEmployees: number | null) =>
    api.put<AverageEmployees>(`/accounting/periods/${periodId}/average-employees`, { avg_employees: avgEmployees }).then(r => r.data),
}
