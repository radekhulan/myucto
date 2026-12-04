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
}

export interface PurchaseApprovalWorkflowSettings extends PurchaseApprovalWorkflowInput {
  users: ApprovalLookupUser[]
  dimension_values: ApprovalLookupDimension[]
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
  revision: number
  groups: ApprovalPlanGroup[]
  errors: ApprovalPlanIssue[]
}

export type ApprovalGroupStatus = 'queued' | 'active' | 'approved' | 'rejected' | 'returned' | 'cancelled'
export type ApprovalRunStatus = 'pending' | 'approved' | 'rejected' | 'returned' | 'superseded' | 'cancelled' | 'blocked'

export interface ApprovalRunGroup extends ApprovalPlanGroup {
  id: number
  status: ApprovalGroupStatus
  reused_from_group_id: number | null
}

export interface ApprovalRun {
  id: number
  round: number
  revision: number
  status: ApprovalRunStatus
  started_at: string | null
  finished_at: string | null
  issues?: ApprovalPlanIssue[]
  groups: ApprovalRunGroup[]
}

export interface ApprovalWorkflowOverview {
  preview: ApprovalPlan | null
  runs: ApprovalRun[]
}

const endpoint = '/purchase-approval-workflow/settings'

export const purchaseApprovalWorkflowApi = {
  get: () => api.get<PurchaseApprovalWorkflowSettings>(endpoint).then(r => r.data),
  save: (payload: PurchaseApprovalWorkflowInput) =>
    api.put<PurchaseApprovalWorkflowSettings>(endpoint, payload).then(r => r.data),
}
