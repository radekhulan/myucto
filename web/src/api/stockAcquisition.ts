import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'

export type AcquisitionKind = 'transit' | 'unbilled'

export interface AcquisitionSource {
  kind: AcquisitionKind
  line_id: number
  source_document_id: number
  source_entry_id: number
  source_on: string
  doc_number: string | null
  description: string
  partner_name: string | null
  available_quantity: string
  available_amount: string | null
  expected_on: string | null
  account_code: string | null
  age_days: number
  responsible_name: string | null
  currency: string | null
  exchange_rate: string | null
  unit: string
}

export interface AcquisitionCase {
  id: number
  kind: AcquisitionKind
  purchase_invoice_item_id: number | null
  stock_document_line_id: number | null
  decision_on: string
  expected_on: string | null
  evidence: string
  quantity: string
  amount: string
  released_quantity: string
  released_amount: string
  status: 'draft' | 'confirmed' | 'reversed'
  acquisition_account: string
  settlement_account: string
}

export interface AcquisitionCaseListRow {
  id: number
  kind: AcquisitionKind
  decision_on: string
  expected_on: string | null
  evidence: string
  acquisition_account: string
  settlement_account: string
  remaining_quantity: string
  remaining_amount: string
  status: AcquisitionCase['status'] | 'inactive'
  age_days: number
  item_name: string
  responsible_name: string | null
  document_no: string | null
}

export interface AcquisitionEvent {
  id: number
  kind: 'opening' | 'release'
  document_date: string
  quantity: string
  amount: string
  journal_entry_id: number | null
  reversal_entry_id: number | null
  reversed_on: string | null
}

export interface AcquisitionProof {
  key: string
  proof_on: string
  document_no: string | null
  remaining_quantity: string
}

interface ConflictingEntry {
  id: number
  document_no: string | null
  entry_date: string
  amount: string
  adoptable: boolean
}

export type AcquisitionQuote = AcquisitionSource & {
  account_code: string
  available_amount: string
  quantity: string
  amount: string
  settlement_account: string
  conflicts: ConflictingEntry[]
}

export type AcquisitionReviewDecision = 'under_review' | 'controlled_correction' | 'separate_posting' | 'disclosure'

export interface AcquisitionReviewDraft {
  discovered_on: string
  relates_to_year_end: boolean
  classification: 'error' | 'estimate_change'
  materiality: 'material' | 'immaterial'
  difference_amount: string
  followup_on: string
  decision: AcquisitionReviewDecision
  evidence: string
  decision_note: string
  prior_period_impact: string
  current_period_impact: string
  journal_entry_id?: number
}

export interface AcquisitionReview extends Omit<AcquisitionReviewDraft, 'journal_entry_id'> {
  id: number
  affected_period_status: string
  affected_period_locked: number
  journal_entry_id: number | null
  journal_document_no: string | null
  journal_entry_on: string | null
  journal_active: number
}

export interface AcquisitionReviewContext {
  period_ends_on: string | null
  period_status: string | null
  period_locked: boolean
  can_correct: boolean
}

export interface AcquisitionDetail {
  case: AcquisitionCase
  decision_period?: { id: number | null; status: string | null; locked: boolean }
  events: AcquisitionEvent[]
  release_candidates: AcquisitionProof[]
  review_context: AcquisitionReviewContext | null
  reviews: AcquisitionReview[]
}

export interface AcquisitionOverview {
  new_cases_enabled: boolean
  as_of: string
  page: number
  people: Array<{ id: number; name: string }>
  sources: { items: AcquisitionSource[]; has_more: boolean }
  cases: { items: AcquisitionCaseListRow[]; has_more: boolean }
}

export interface AcquisitionDraft {
  kind: AcquisitionKind
  line_id: number
  date: string
  quantity: string
  expected_on?: string
  responsible_user_id?: number
  evidence: string
}

const path = '/stock/acquisition-cases'

export const stockAcquisitionApi = {
  overview: (date: string, page: number) =>
    api.get<AcquisitionOverview>(path, { params: { date, page } }).then(r => r.data),
  quote: (kind: AcquisitionKind, line_id: number, date: string, quantity?: string) =>
    api.get<AcquisitionQuote>(`${path}/quote`, { params: { kind, line_id, date, quantity } }).then(r => r.data),
  detail: (id: number, date: string) =>
    api.get<AcquisitionDetail>(`${path}/${id}`, { params: { date } }).then(r => r.data),
  save: (draft: AcquisitionDraft) => api.post<AcquisitionCase>(path, draft).then(r => r.data),
  confirm: (id: number, journal_entry_id?: number) =>
    api.post<AcquisitionCase>(`${path}/${id}/confirm`, { journal_entry_id }).then(r => r.data),
  recordReview: (id: number, draft: AcquisitionReviewDraft) =>
    api.post<{ id: number }>(`${path}/${id}/reviews`, draft).then(r => r.data),
  release: (id: number, proof_kind: string, proof_id: number, date: string) =>
    api.post<AcquisitionEvent>(`${path}/${id}/release`, { proof_kind, proof_id, date }).then(r => r.data),
  cancel: (id: number, date: string, event_id?: number) =>
    api.post<AcquisitionCase>(`${path}/${id}/cancel`, { date, event_id }).then(r => r.data),
  download: (date: string) => downloadApiFile(`${path}/export?date=${encodeURIComponent(date)}`, `porizeni-zasob-${date}.csv`),
}
