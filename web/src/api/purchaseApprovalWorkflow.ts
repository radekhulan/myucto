import { api } from './client'

export type ApprovalStepMode = 'any' | 'all'
export type ApprovalSelectorKind = 'user' | 'group' | 'dimension_owner'

export interface ApprovalSelector {
  kind: ApprovalSelectorKind
  id?: number
}

export interface ApprovalStep {
  name: string
  mode: ApprovalStepMode
  approvers: ApprovalSelector[]
}

export interface ApprovalRule {
  id: number
  name: string
  dimension_value_id: number | null
  dimension_type_id?: number | null
  vendor_id?: number | null
  additional?: boolean
  document_kind: string | null
  min_amount_czk: number | null
  steps: ApprovalStep[]
}

export interface ApprovalGroup {
  id: number
  name: string
  user_ids: number[]
}

export interface ApprovalDelegation {
  user_id: number
  delegate_user_id: number
  from: string
  to: string
}

export interface PurchaseApprovalWorkflowInput {
  enabled: boolean
  revision: number
  managed?: boolean
  hold_payment?: boolean
  batch_limit_czk?: number | null
  accountant_review?: boolean
  exclude_self?: boolean
  fallback_steps?: ApprovalStep[]
  credit_note_amount?: 'signed' | 'absolute'
  procurement_review?: boolean
  procurement_budget_czk?: number | null
  procurement_qty_tolerance?: number
  procurement_price_tolerance?: number
  rules: ApprovalRule[]
  groups: ApprovalGroup[]
  delegations: ApprovalDelegation[]
}

export interface ApprovalLookupUser {
  id: number
  name: string
}

export interface ApprovalLookupDimension {
  id: number
  code: string
  name: string
  type_name: string
  type_id?: number
  owner_user_id?: number | null
}

export interface PurchaseApprovalWorkflowSettings extends PurchaseApprovalWorkflowInput {
  users: ApprovalLookupUser[]
  dimension_values: ApprovalLookupDimension[]
  dimension_types?: { id: number; name: string }[]
  document_kinds: string[]
}

export interface ApprovalPlanParticipant {
  user_id: number
  principal_user_ids: number[]
  name: string
  valid_until?: string | null
}

export interface ApprovalPlanGroup {
  key: string
  stage: number
  name: string
  mode: ApprovalStepMode
  dimension_value_id: number | null
  dimension_name?: string | null
  amount_czk: number | null
  participants: ApprovalPlanParticipant[]
  rule_id: number | null
  rule_name: string
}

export interface ApprovalPlanIssue {
  key: string
  code: string
  user_id?: number
  group_id?: number
}

export interface ApprovalPlan {
  managed?: boolean
  accountant_review?: boolean
  revision: number
  groups: ApprovalPlanGroup[]
  errors: ApprovalPlanIssue[]
  matches?: {
    dimension_value_id: number | null
    selected_rule_id: number | null
    matching_rule_ids: number[]
    additional_rule_ids: number[]
  }[]
  fallback_used?: boolean
  rate?: number | null
  amount_czk?: number | null
  credit_note_amount?: 'signed' | 'absolute'
}

export type ApprovalGroupStatus = 'queued' | 'active' | 'approved' | 'rejected' | 'returned' | 'cancelled'
export type ApprovalRunStatus = 'pending' | 'approved' | 'rejected' | 'returned' | 'superseded' | 'cancelled' | 'blocked'

export interface ApprovalRunGroup extends ApprovalPlanGroup {
  id: number
  status: ApprovalGroupStatus
  reused_from_group_id: number | null
}

export interface ApprovalRun {
  accountant_review?: boolean
  hold_payment?: boolean
  id: number
  round: number
  revision: number
  status: ApprovalRunStatus
  started_at: string | null
  finished_at: string | null
  issues?: ApprovalPlanIssue[]
  groups: ApprovalRunGroup[]
}

export interface FlowPaymentReview {
  run_id: number
  version: string
  has_account: boolean
  account: string | null
  amount: number
  currency: string
  symbol: string | null
  released: boolean
  changed: boolean
  released_at: string | null
}

export interface ApprovalWorkflowOverview {
  payment_review?: FlowPaymentReview | null
  qr_allowed?: boolean
  preview: ApprovalPlan | null
  runs: ApprovalRun[]
}

export interface ApprovalSimulationModel {
  document_kind: string
  vendor_id?: number
  total_without_vat: number
  currency: string
  exchange_rate?: number
  submitted_by?: number
  dimensions?: { value_id: number; amount: number }[]
}

export type ApprovalSimulationSource =
  | { model: ApprovalSimulationModel }
  | { invoice_id: number }
  | { sample_size: number }

export interface ApprovalSimulationCase {
  invoice_id: number | null
  current: ApprovalPlan | null
  proposed: ApprovalPlan | null
  label?: string | null
  legacy_required?: {
    dimension_value_id: number
    dimension_name: string
    user_id: number | null
    name: string | null
    amount_czk: number | null
  }[]
}

export interface ApprovalSimulationResult {
  results: ApprovalSimulationCase[]
  analysis?: {
    rules: { id: number; matched: number; applied: number }[]
    overlaps: { selected_rule_id: number; shadowed_rule_id: number; count: number }[]
    work: { user_id: number; name: string; current: number; proposed: number }[]
    fallback_count: number
    blocked_count: number
  }
}

export interface ApprovalSettingsRevision {
  id: number
  user_id: number | null
  user_name?: string | null
  created_at: string
  revision: number
  enabled: boolean
  managed: boolean
  configuration: PurchaseApprovalWorkflowInput | null
}

const endpoint = '/purchase-approval-workflow/settings'

export const purchaseApprovalWorkflowApi = {
  history: () => api.get<{ history: ApprovalSettingsRevision[] }>(`${endpoint}/history`).then(r => r.data.history),
  simulate: (configuration: PurchaseApprovalWorkflowInput, source: ApprovalSimulationSource) =>
    api.post<ApprovalSimulationResult>(`${endpoint}/simulate`, { configuration, ...source }).then(r => r.data),
  get: () => api.get<PurchaseApprovalWorkflowSettings>(endpoint).then(r => r.data),
  save: (payload: PurchaseApprovalWorkflowInput) =>
    api.put<PurchaseApprovalWorkflowSettings>(endpoint, payload).then(r => r.data),
}
