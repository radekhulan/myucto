import { api } from './client'
import type { TakeoverCheck } from './payrollTakeover'

// PAM-11 — kontrolní sestava „naše přepočtená mzda vs. mzda převzatá z původního
// systému". Read-only report; žádné mutační metody.

/**
 * Zdroj převzatých mezd; musí sedět na ENUM v migraci 1849 ve znění 1851
 * a na `PayrollMigrationReferenceTotalsWriter::SOURCES`.
 *
 * `other` je obecný zdroj tabulkového importu — převzaté mzdy nejsou vázané na
 * PAMICU, pojmenované zdroje jsou jen ty s vlastním feederem v aplikaci.
 */
export type PayrollMigrationSource = 'pamica' | 'pohoda' | 'money_s3' | 'other' | 'stereo_nx' | 'jmhz'

/**
 * Stav porovnání jedné částky. `reference_missing` / `calculated_missing` NENÍ
 * nulový rozdíl — je to přiznání, že jedna strana chybí a rozdíl nejde změřit.
 */
export type PayrollMigrationCellStatus =
  | 'match'
  | 'differs'
  | 'reference_missing'
  | 'calculated_missing'

/** Porovnávané veličiny na řádku osoby. `employer_social` je jen v součtech. */
export type PayrollMigrationRowMetric =
  | 'gross'
  | 'net'
  | 'social_base'
  | 'health_base'
  | 'employee_social'
  | 'employee_health'
  | 'employer_health'
  | 'advance_tax'
  | 'withholding_tax'
  | 'tax_bonus'

export type PayrollMigrationTotalMetric = PayrollMigrationRowMetric | 'employer_social'

export interface PayrollMigrationCell {
  reference_minor: number | null
  calculated_minor: number | null
  /** `null`, když jedna strana chybí — nikdy 0. */
  difference_minor: number | null
  status: PayrollMigrationCellStatus
}

export interface PayrollMigrationTotalCell extends PayrollMigrationCell {
  /** Do součtu nepřispěly všechny řádky (některé nemají protějšek). */
  incomplete: boolean
}

export interface PayrollMigrationRelationship {
  external_relationship_ref: string
  employment_id: number | null
  gross_minor: number
}

export interface PayrollMigrationRow {
  period: string
  employee_id: number | null
  full_name: string | null
  /** Identifikátor osoby v původním systému; jediné, co zbývá u nenapárované osoby. */
  external_person_ref: string | null
  presence: 'both' | 'reference_only' | 'calculated_only'
  relationships: PayrollMigrationRelationship[]
  metrics: Record<PayrollMigrationRowMetric, PayrollMigrationCell>
  max_abs_difference_minor: number | null
  has_deviation: boolean
}

export interface PayrollMigrationMonth {
  period: string
  rows: PayrollMigrationRow[]
  totals: Record<PayrollMigrationTotalMetric, PayrollMigrationTotalCell>
  row_count: number
  deviation_count: number
  missing_counterpart_count: number
  /** Stav revize, ze které se čte naše strana; `mixed` = víc běhů v různém stavu. */
  calculated_revision_status: string | null
}

export interface PayrollMigrationDeviation {
  period: string
  employee_id: number | null
  full_name: string | null
  external_person_ref: string | null
  metric: PayrollMigrationRowMetric
  reference_minor: number | null
  calculated_minor: number | null
  difference_minor: number | null
  status: PayrollMigrationCellStatus
}

export interface PayrollMigrationReconciliation {
  year: number
  row_metrics: PayrollMigrationRowMetric[]
  total_metrics: PayrollMigrationTotalMetric[]
  months: PayrollMigrationMonth[]
  totals: Record<PayrollMigrationTotalMetric, PayrollMigrationTotalCell>
  deviations: PayrollMigrationDeviation[]
  summary: {
    row_count: number
    deviation_count: number
    missing_counterpart_count: number
    max_abs_difference_minor: number | null
  }
  sources: PayrollMigrationSource[]
  source: PayrollMigrationSource | null
  /** Úplnost a shoda převzatých vrstev (počáteční stavy vs. převzaté mzdy). */
  takeover_check?: TakeoverCheck
  /** Převzaté měsíce před začátkem vedení mezd, které se nesrovnávají (`YYYY-MM`). */
  takeover_periods_not_compared?: string[]
  /** Měsíce od začátku vedení mezd, ke kterým původní systém nic nemá (`YYYY-MM`). */
  calculated_periods_not_compared?: string[]
  /** Převzaté mzdy proti obratům mzdových účtů v deníku, po měsících. */
  accounting_check?: PayrollTakeoverAccountingCheck
}

/** Porovnávané dvojice převzaté mzdy × obrat syntetiky v deníku. */
export type PayrollTakeoverAccountingMetric =
  | 'gross_employment'
  | 'gross_statutory'
  | 'employer_insurance'
  | 'insurance_payable'
  | 'tax_payable'

export interface PayrollTakeoverAccountingCell {
  reference_minor: number
  accounting_minor: number
  difference_minor: number
  status: 'match' | 'differs'
  /** Směr rozdílu pro vysvětlení; `null`, když částky sedí. */
  hint: 'not_posted' | 'accounting_higher' | 'accounting_lower' | null
}

export interface PayrollTakeoverAccountingCheck {
  metrics: { metric: PayrollTakeoverAccountingMetric; accounts: string[]; side: 'debit' | 'credit' }[]
  months: {
    period: string
    status: 'match' | 'differs' | 'not_posted'
    metrics: Partial<Record<PayrollTakeoverAccountingMetric, PayrollTakeoverAccountingCell>>
  }[]
  totals: Partial<Record<PayrollTakeoverAccountingMetric, PayrollTakeoverAccountingCell>>
  tolerance_minor: number
}

export const payrollMigrationReconciliationApi = {
  report: (year: number, source?: PayrollMigrationSource | null) =>
    api.get<{ report: PayrollMigrationReconciliation }>(
      `/payroll/reports/migration-reconciliation/${year}${source ? `?source=${encodeURIComponent(source)}` : ''}`,
    ).then(response => response.data.report),
}

// ─── Převzaté mzdy roku přechodu (PAM-09) ─────────────────────────────────────
// Přehled toho, co je za rok k dispozici, a obecný tabulkový import z libovolného
// mzdového systému. Nad týmiž daty stojí evidenční list důchodového pojištění
// a zpětná evidence plateb, takže „chybí měsíc" je tu stejně důležité jako čísla.

/** Odkud je měsíc. `none` = odnikud, tedy díra v roce; `not_yet` = měsíc ještě neskončil. */
export type PayrollTakeoverPresence = 'takeover_only' | 'calculated_only' | 'both' | 'none' | 'not_yet'

export interface PayrollTakeoverPeriod {
  period: string
  presence: PayrollTakeoverPresence
  /** Období předchází `payroll_module_state.start_period`. */
  historical: boolean
  takeover_row_count: number
  takeover_employee_count: number
  sources: PayrollMigrationSource[]
}

export interface PayrollTakeoverOverview {
  supplier_id: number
  year: number
  employee_id: number | null
  employment_id: number | null
  payroll_start_period: string | null
  sources: PayrollMigrationSource[]
  periods: PayrollTakeoverPeriod[]
  takeover_periods: string[]
  calculated_periods: string[]
  /** Měsíce vedené z obou stran — dvojí evidence, nebo kontrola přepočtu. */
  overlapping_periods: string[]
  /** Měsíce roku bez podkladu z kterékoli strany. */
  missing_periods: string[]
  months: Record<string, unknown>[]
}

export interface PayrollTakeoverImportError {
  row_number: number
  error_code: string
  field_name: string | null
  error_message: string
}

/** Měsíc vztahu, který import nepřevezme (počítá ho MyÚčto, nebo je převzatý z jiného zdroje). */
export interface PayrollTakeoverImportSkipped {
  period: string | null
  label: string
  reason: string
}

export interface PayrollTakeoverImportPreview {
  format: string
  source: PayrollMigrationSource
  source_name: string
  row_count: number
  /** Mzdové období sestavy Money S3; u tabulky `null`. */
  period: string | null
  errors: PayrollTakeoverImportError[]
  warnings: { row_number: number; message: string }[]
  skipped: PayrollTakeoverImportSkipped[]
  periods: { period: string; row_count: number; gross_minor: number }[]
  people: {
    employee_id: number | null
    employee_name: string
    month_count: number
    gross_minor: number
    net_payable_minor: number
  }[]
}

export interface PayrollTakeoverImportResult {
  format: string
  source: PayrollMigrationSource
  source_name: string
  written: number
  employee_count: number
  periods: string[]
  skipped: PayrollTakeoverImportSkipped[]
}

/**
 * Ruční zadání převzatých mezd: jeden řádek = pracovní vztah × převzatý měsíc.
 * Peníze v haléřích (UI je zadává v korunách), dny v celých dnech, odpracované
 * dny v setinách dne a hodiny v minutách. Jedno uložení naplní počáteční stav
 * (roční zúčtování, vyúčtování daně) i převzatou mzdu (ELDP).
 */
export interface PayrollTakeoverManualRow {
  employment_id: number
  month: number
  gross_minor: number
  net_minor: number
  deductions_minor: number
  net_payable_minor: number
  social_base_minor: number
  health_base_minor: number
  employee_social_minor: number
  employee_health_minor: number
  employer_social_minor: number
  employer_health_minor: number
  health_minimum_top_up_minor: number
  advance_base_minor: number
  advance_tax_minor: number
  withholding_base_minor: number
  withholding_tax_minor: number
  applied_credits_minor: number
  applied_child_credit_minor: number
  tax_bonus_minor: number
  /** Čerpání ročních košů benefitů (§ 6 odst. 9 písm. d) a m) ZDP) v převzatém měsíci. */
  old_age_savings_minor: number
  non_cash_health_benefit_minor: number
  non_cash_leisure_benefit_minor: number
  insurance_days: number
  excluded_days: number
  worked_days_hundredths: number
  worked_minutes: number
  pension_participation: boolean
  payout_date: string | null
  /** Měsíc bez jediné částky se uloží jen s výslovným potvrzením. */
  confirmed_zero?: boolean
  /** Jen ve čtení: měsíc už je uložený v některé vrstvě. */
  stored?: boolean
}

export interface PayrollTakeoverManualEmployment {
  id: number
  code: string
  relation_type: string | null
  start_date: string | null
  end_date: string | null
  months: number[]
}

/** Návrh ručního zadání z přijatých hlášení JMHZ; server nic neukládá. */
export interface PayrollTakeoverFiledFormSuggestion {
  rows: (PayrollTakeoverManualRow & { derived: string[] })[]
  missing_months: number[]
}

export interface PayrollTakeoverManualEntry {
  year: number
  employee_id: number
  takeover_months: number[]
  employments: PayrollTakeoverManualEmployment[]
  rows: PayrollTakeoverManualRow[]
  source_reference: string
  locked: boolean
  lock_reason: string | null
  /** Podané hlášení zamklo jen úhrny, ze kterých vyšlo; zbytek měsíce jde doplnit. */
  partial_lock_reason?: string | null
}

interface PayrollTakeoverImportRequest {
  source: PayrollMigrationSource
  format: 'csv' | 'xlsx' | 'xml'
  source_name: string
  content_base64: string
  /** Mzdové období sestavy Money S3 (`YYYY-MM`); bez něj se vezme z názvu souboru. */
  period?: string
}

export const payrollTakeoverWagesApi = {
  overview: (year: number, source?: PayrollMigrationSource | null) =>
    api.get<{ takeover: PayrollTakeoverOverview }>(
      `/payroll/takeover-wages/${year}${source ? `?source=${encodeURIComponent(source)}` : ''}`,
    ).then(response => response.data.takeover),
  person: (year: number, employeeId: number) =>
    api.get<{ takeover: PayrollTakeoverOverview }>(
      `/payroll/takeover-wages/${year}/people/${employeeId}`,
    ).then(response => response.data.takeover),
  importTemplateUrl: '/api/payroll/takeover-wages/import/template',
  importPreview: (payload: PayrollTakeoverImportRequest) =>
    api.post<{ preview: PayrollTakeoverImportPreview }>(
      '/payroll/takeover-wages/import/preview',
      payload,
    ).then(response => response.data.preview),
  importApply: (payload: PayrollTakeoverImportRequest) =>
    api.post<{ import: PayrollTakeoverImportResult }>(
      '/payroll/takeover-wages/import/apply',
      payload,
    ).then(response => response.data.import),
  /** Úplnost a shoda převzatých vrstev roku. */
  check: (year: number) =>
    api.get<{ check: TakeoverCheck }>(`/payroll/takeover-wages/${year}/check`)
      .then(response => response.data.check),
  manualForm: (year: number, employeeId: number) =>
    api.get<{ entry: PayrollTakeoverManualEntry }>(
      `/payroll/takeover-wages/${year}/manual/${employeeId}`,
    ).then(response => response.data.entry),
  manualFiledForms: (year: number, employeeId: number) =>
    api.get<{ suggestion: PayrollTakeoverFiledFormSuggestion }>(
      `/payroll/takeover-wages/${year}/manual/${employeeId}/filed-forms`,
    ).then(response => response.data.suggestion),
  manualSave: (
    year: number,
    employeeId: number,
    payload: { rows: PayrollTakeoverManualRow[]; source_reference: string },
  ) =>
    api.put<{ entry: PayrollTakeoverManualEntry }>(
      `/payroll/takeover-wages/${year}/manual/${employeeId}`,
      payload,
    ).then(response => response.data.entry),
}
