import { api } from './client'

/**
 * Interní doklad zúčtování DPH převádí daň období z účtů vstupu a výstupu
 * na zúčtovací účet 343.900.
 *
 * Primární spouštěč je PODÁNÍ přiznání (backend, VatClearingTrigger); tenhle klient
 * obsluhuje RUČNÍ cestu z agendy DPH — náhled a spuštění přepočtu.
 */

/** Aktuálnost zúčtování — počítá se živě na backendu, neukládá se. */
export type VatClearingFreshness = 'ok' | 'missing' | 'stale' | 'not_applicable'

/** Proč se do období nesmí zapisovat (null = smí). */
export type VatClearingBlocker = 'period_not_open' | 'date_locked' | 'no_accounting_period' | null

export type VatClearingTrigger = 'return_filed' | 'return_draft' | 'manual' | 'cron' | 'external_filed'

export interface VatClearingRun {
  trigger_source: VatClearingTrigger
  submission_id: number | null
  submission_form: string | null
  submission_variant: string | null
  submitted_at: string | null
  computed_at: string
  entry_id: number | null
  input_vat: number
  output_vat: number
  settlement: number
}

export interface VatClearingStatus {
  supplier_id: number
  period_type: 'monthly' | 'quarterly'
  period_start: string
  period_end: string
  period_label: string
  source_id: number
  /** Co by se zaúčtovalo dnes. */
  input_vat: number
  output_vat: number
  settlement: number
  accounts: { input: string; output: string; settlement: string }
  accounts_detail: { account_code: string; direction: 'input' | 'output'; amount: number }[]
  status: string | null
  entry_id: number | null
  /** Co je na dokladu zaúčtované teď (null = doklad neexistuje). */
  posted: { input_vat: number; output_vat: number; settlement: number } | null
  freshness: VatClearingFreshness
  writable: boolean
  writable_reason: VatClearingBlocker
  /** Zapisuje se pod zámek k datu díky podanému přiznání (úzká výjimka ze zámku). */
  writable_lock_exception?: boolean
  run: VatClearingRun | null
}

/** Doporučení náhledu vyrovnání; server zaúčtuje jen `post` a `recompute`. */
export type VatClearingRecommendation =
  | 'post' | 'recompute' | 'zero' | 'already_cleared' | 'foreign_found' | 'mismatch_review'
  | 'blocked_locked' | 'blocked_closed' | 'not_applicable'

/** Cizí vyrovnání DPH nalezené v deníku (zápis mimo zúčtování MyÚčta, banku a uzávěrku). */
export interface VatClearingForeignEntry {
  entry_id: number
  entry_date: string
  document_no: string | null
  description: string | null
  kind: 'settlement' | 'transfer' | 'payment'
  amount: number
  inside_period: boolean
  taken_over: boolean
  origin: string | null
}

export interface VatClearingAssessmentPeriod {
  period_key: string
  period_label: string
  period_type: 'monthly' | 'quarterly'
  period_start: string
  period_end: string
  year: number
  month: number
  quarter: number | null
  input_vat: number
  output_vat: number
  settlement: number
  accounts_detail: { account_code: string; direction: 'input' | 'output'; amount: number }[]
  settlement_account: string
  account_ids: Record<string, number>
  entry_id: number | null
  taken_over: boolean
  writable: boolean
  writable_reason: VatClearingBlocker
  writable_lock_exception: boolean
  foreign: VatClearingForeignEntry[]
  unsettled_balance: number
  /** Vlastní daň (+) / nadměrný odpočet (−) podle přiznání MyÚčta. */
  tax_due: number | null
  content_recommendation: VatClearingRecommendation
  recommendation: VatClearingRecommendation
  already_filed: boolean
  preselected: boolean
}

export interface VatClearingPreview {
  periods: VatClearingAssessmentPeriod[]
  preview_hash: string
  /** Smí uživatel vyrovnání zaúčtovat (právo účtovat). */
  can_post: boolean
}

export interface VatClearingApplied {
  period_key: string
  recommendation: VatClearingRecommendation
  status: string
  entry_id: number | null
  settlement: number
}

export interface VatClearingRange {
  periodicity: 'monthly' | 'quarterly'
  from: string
  to: string
}

export const vatClearingApi = {
  /** Náhled — nic nezapisuje. Kvartální plátce může poslat kterýkoli měsíc kvartálu. */
  status: (year: number, month: number) =>
    api.get<VatClearingStatus>('/accounting/vat-clearing', { params: { year, month } }).then(r => r.data),

  /** Zaúčtuje/přepočítá doklad. Zavřené ani zamčené období neobchází — vrátí chybu. */
  run: (year: number, month: number) =>
    api.post<VatClearingStatus>('/accounting/vat-clearing', { year, month }).then(r => r.data),

  /** Náhled vyrovnání po obdobích (tentýž jako v dialogu podání mimo MyÚčto). */
  assessment: (range: VatClearingRange) =>
    api.get<VatClearingPreview>('/accounting/vat-clearing/assessment', { params: range }).then(r => r.data),

  /** Zaúčtuje vybraná období podle náhledu; server zaúčtuje jen `post`/`recompute`, změněný náhled = 409. */
  applyAssessment: (range: VatClearingRange, clearing: Record<string, boolean>, previewHash: string) =>
    api.post<{ results: VatClearingApplied[] }>('/accounting/vat-clearing/assessment', {
      ...range, clearing, preview_hash: previewHash,
    }).then(r => r.data),
}
