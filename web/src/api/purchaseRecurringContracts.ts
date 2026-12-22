import { api } from './client'

export type ContractPeriod = 'month' | 'quarter' | 'year'
export type ContractAccountMode = 'keep' | 'capture' | 'clear'

export interface RecurringPurchasePolicyDraft {
  id?: number
  revision?: number
  name: string
  contract_reference: string
  period_unit: ContractPeriod
  valid_from: string
  valid_to: string | null
  amount_min: string | null
  amount_max: string | null
  period_limit: string | null
  prevent_duplicates: boolean
  account_mode: ContractAccountMode
  reason?: string
}

export interface RecurringPurchasePolicy extends Omit<RecurringPurchasePolicyDraft, 'account_mode' | 'reason' | 'id' | 'revision'> {
  id: number
  revision: number
  active: boolean
  expected_account: string | null
}

type ContractIssue = 'period_outside_contract' | 'amount_below_minimum' | 'amount_above_maximum'
  | 'period_limit_exceeded' | 'account_missing' | 'account_changed' | 'possible_duplicate'

export interface RecurringPurchaseContract {
  currency: string
  issue_date: string
  invoice_status: string
  current_account: string | null
  can_manage: boolean
  saved_policy_id?: number
  policies: RecurringPurchasePolicy[]
  selected_policy: RecurringPurchasePolicy | null
  assignment: { policy_id: number; period_start: string; exception_reason: string | null; exception_at: string | null } | null
  check: {
    status: 'paused' | 'review' | 'clear'
    document_cancelled?: boolean
    period_start: string
    period_end_exclusive: string
    invoice_amount: number
    period_total: number | null
    document_count: number | null
    issues: ContractIssue[]
    possible_duplicates: { id: number; document_number: string; issue_date: string; total_with_vat: number }[]
    fingerprint: string | null
    exception_active: boolean
  } | null
  history: { id: number; event: string; reason: string | null; user_name: string | null; created_at: string }[]
}

const endpoint = (id: number) => `/purchase-invoices/${id}/recurring-contract`

export const purchaseRecurringContractsApi = {
  get: (invoiceId: number) => api.get<RecurringPurchaseContract>(endpoint(invoiceId)).then(r => r.data),
  save: (invoiceId: number, draft: RecurringPurchasePolicyDraft) =>
    api.post<RecurringPurchaseContract>(`${endpoint(invoiceId)}/policies`, draft).then(r => r.data),
  state: (invoiceId: number, policy: RecurringPurchasePolicy, active: boolean, reason: string) =>
    api.post<RecurringPurchaseContract>(`${endpoint(invoiceId)}/policies/${policy.id}/state`, {
      revision: policy.revision, active, reason,
    }).then(r => r.data),
  assign: (invoiceId: number, policyId: number | null, periodDate: string | null, reason: string) =>
    api.post<RecurringPurchaseContract>(`${endpoint(invoiceId)}/assignment`, {
      policy_id: policyId, period_date: periodDate, reason,
    }).then(r => r.data),
  exception: (invoiceId: number, fingerprint: string, reason: string) =>
    api.post<RecurringPurchaseContract>(`${endpoint(invoiceId)}/exception`, { fingerprint, reason }).then(r => r.data),
}
