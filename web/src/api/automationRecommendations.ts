import { api } from './client'

export interface AutomationRecommendation {
  action?: 'create_expense_rule' | 'edit_expense_rule' | 'create_bank_rule' | 'create_bank_rule_group' | 'post_document'
  rule_id?: number | null
  vendor_id?: number | null
  occurrence_count?: number
  rule_payload?: Partial<import('./expenseRules').ExpenseRulePayload & import('./bankPosting').BankPostingRulePayload> | null
  samples?: Array<{ description: string; document_id?: number; transaction_id?: number; statement_id?: number; date?: string }>
  id: string
  type: 'post_invoice' | 'post_purchase' | 'classify_purchase' | 'bank_rule'
  supplier_id: number
  supplier_name: string
  document_id: number | null
  item_id: number | null
  statement_id: number | null
  transaction_id: number | null
  date: string
  document_no: string | null
  description: string
  counterparty: string | null
  amount: number
  currency: string
  booked: boolean
  period_closed: boolean
  current_account_code: string | null
  suggested_account_code: string | null
  expense_kind: string | null
  current_expense_kind?: string | null
  preview_error?: string | null
  confidence: number | null
  reason: string
  source: string
  lines: Array<{ account_code: string; side: 'debit' | 'credit'; amount: number }>
  /** Účet, na který firma doklady téhož partnera účtovala nejčastěji. */
  partner_account_code?: string | null
  partner_account_share?: { count: number; total: number } | null
  impact_score?: number
  /** Dobré doporučení: shoda s historií aspoň 95 %, aspoň 3 výskyty, vzor aktivní za 12 měsíců. */
  is_good?: boolean
  state?: RecommendationState
  evidence?: RecommendationEvidence | null
  group?: RecommendationGroup | null
}

export type RecommendationState = 'active' | 'dismissed' | 'snoozed'

export interface RecommendationEvidence {
  matched: number
  last_seen: string | null
  impact_count_6m: number
  impact_amount_6m: number
  posted: number
  agree: number
  match_rate: number | null
  unposted_open: number
}

export interface RecommendationGroup {
  kind: 'payroll' | 'counterparty'
  direction: 'incoming' | 'outgoing'
  debit_account_code: string
  credit_account_code: string
  payroll_employees: number
  members: Array<{ id: string; name: string; occurrence_count: number; confidence: number; is_good: boolean; impact_score: number }>
}

export interface RecommendationApplyResult {
  created: number
  existing: number
  skipped: Array<{ name: string; code: string }>
  rule_ids: number[]
  applied: string[]
}

export interface AutomationRecommendationsResult {
  items: AutomationRecommendation[]
  total: number
  page: number
  per_page: number
  summary: { sales: number; purchases: number; bank: number }
  snapshots: Array<{ supplier_id: number; generated_at: string | null; refresh_pending: boolean }>
  state_counts?: Record<RecommendationState, number>
  good_total?: number
  account_names?: Record<string, Record<string, string>>
}

export interface AutomationRecommendationsJob {
  id: number
  status: 'queued' | 'running' | 'completed' | 'failed'
  total_items: number | null
  processed: number
  current_step: string | null
  created_count: number
  skipped_count?: number
  bank_evaluation?: { candidates: number; posted: number; suggested: number; skipped: number } | null
  last_error: string | null
  created_at: string
  finished_at: string | null
}

export const automationRecommendationsApi = {
  refresh: (suppliers: string) => api.post<{ queued: number }>('/automation/recommendations/refresh', null, { params: { suppliers } }).then(r => r.data),
  getJob: (supplier: number, jobId?: number) => api.get<{ job: AutomationRecommendationsJob | null }>('/automation/recommendations/job', { params: { suppliers: supplier, job_id: jobId } }).then(r => r.data.job),
  startJob: (supplier: number, bankEvaluation?: { evaluate_bank: true; auto_post_bank?: true }) => api.post<{ job: AutomationRecommendationsJob }>('/automation/recommendations/job', bankEvaluation ?? null, { params: { suppliers: supplier } }).then(r => r.data.job),
  apply: (ids: string[], groups: Record<string, { mode: 'single' | 'members'; members?: string[]; name?: string }> = {}) =>
    api.post<RecommendationApplyResult>('/automation/recommendations/apply', { ids, groups }).then(r => r.data),
  dismiss: (ids: string[], status: 'dismissed' | 'snoozed', until?: string) =>
    api.post<{ updated: number }>('/automation/recommendations/dismiss', { ids, status, until }).then(r => r.data),
  restore: (ids: string[]) => api.post<{ updated: number }>('/automation/recommendations/restore', { ids }).then(r => r.data),
  list: (params: { suppliers: string; from?: string; to?: string; type?: string; state?: RecommendationState; page: number; per_page: number }) =>
    api.get<AutomationRecommendationsResult>('/automation/recommendations', { params }).then(r => r.data),
}
