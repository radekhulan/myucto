import { api } from './client'
import type { ApprovalPlan, ApprovalPlanGroup } from './purchaseApprovalWorkflow'

export type ProcurementKind = 'order' | 'contract'
export type ProcurementStatus = 'draft' | 'pending' | 'approved' | 'rejected' | 'closed' | 'cancelled'
export type ProcurementContractType = 'fixed' | 'recurring' | 'milestone' | 'framework'
export type ProcurementLineMode = 'amount' | 'quantity'
export type ProcurementAction = 'submit' | 'close' | 'cancel' | 'amend'
export type ProcurementDecision = 'approve' | 'reject' | 'return'
type Amount = string | number

export interface ProcurementSettings {
  revision: number
  managed: boolean
  enabled: boolean
  contracts_enabled: boolean
  short_approval: boolean
  budget_enabled: boolean
  forecast_enabled: boolean
  ai_enabled: boolean
  alerts_enabled: boolean
  qty_tolerance: number
  price_tolerance: number
  can_manage: boolean
}

export type ProcurementSettingsInput = Omit<ProcurementSettings, 'managed' | 'can_manage'>

export interface ProcurementLookups {
  users: { id: number; name: string }[]
  dimensions: { id: number; code: string; name: string; type_id: number; type_name: string }[]
  currencies: { id: number; code: string }[]
  contracts?: ProcurementLookups['frameworks']
  frameworks: { id: number; number: string; title: string; vendor_id: number; currency_id: number }[]
  can_manage: boolean
  can_write: boolean
}

export interface ProcurementLineInput {
  description: string
  unit: string
  quantity: Amount
  unit_price: Amount
  vat_rate: Amount
  requester_id: number | null
  dimension_ids: number[]
  due_date: string | null
  delivery_date: string | null
  mode: ProcurementLineMode
  purchase_order_line_id?: number | null
}

export interface ProcurementLine extends ProcurementLineInput {
  id: number
  line_no: number
  net_amount: Amount
  gross_amount: Amount
  requester_name: string | null
  stock_item_id: number | null
  dimensions?: ProcurementLookups['dimensions']
  closed_at?: string | null
}

export interface ProcurementDocumentInput {
  kind: ProcurementKind
  number: string
  title: string
  document_date: string
  valid_until: string | null
  vendor_id: number | null
  requester_id: number | null
  buyer_id?: number | null
  currency_id: number | null
  exchange_rate: Amount
  contract_type: ProcurementContractType | null
  parent_id: number | null
  note: string
  attachment_url?: string | null
  revision?: number
  lines: ProcurementLineInput[]
}

export interface ProcurementSummary extends Omit<ProcurementDocumentInput, 'revision' | 'lines'> {
  id: number
  status: ProcurementStatus
  revision: number
  total_net: Amount
  total_gross: Amount
  purchase_order_id: number | null
  vendor_name: string | null
  requester_name: string | null
  buyer_name?: string | null
  created_by_name?: string | null
  currency: string
  framework_used?: Amount | null
  framework_available?: Amount | null
}

export interface ProcurementChange {
  revision: number
  action: string
  actor_name: string | null
  created_at: string
  note: string | null
  snapshot?: (ProcurementSummary & { lines: ProcurementLine[] }) | null
}

export interface ProcurementDocument extends ProcurementSummary {
  lines: ProcurementLine[]
  changes: ProcurementChange[]
  history: ProcurementRun[] | { data: ProcurementRun[] }
  parent_number: string | null
  children?: { id: number; number: string; title: string; status: ProcurementStatus; total_net: Amount }[]
  original_order_number: string | null
  can_edit?: boolean
  can_amend?: boolean
  can_cancel?: boolean
  can_close?: boolean
}

export interface ProcurementTask {
  id: number
  document_id: number
  revision: number
  document_kind: ProcurementKind
  number: string
  title: string
  stage: number
  name: string
  mode: 'all' | 'any'
  amount_czk: Amount | null
  dimension_value_id: number | null
  requested_at: string | null
}

interface ProcurementHistoryGroup extends ApprovalPlanGroup {
  status?: string
  decisions?: { user_id: number; name?: string; status: string; comment?: string | null; decided_at?: string | null }[]
}

export interface ProcurementRun {
  id: number
  revision: number
  status: string
  started_at?: string | null
  finished_at?: string | null
  groups: ProcurementHistoryGroup[]
  errors?: ApprovalPlan['errors']
  plan?: ApprovalPlan
  snapshot?: { document: ProcurementSummary; lines: ProcurementLine[] }
}

export interface ProcurementDocumentFilters {
  kind: ProcurementKind
  status?: ProcurementStatus
  q?: string
  vendor_id?: number
  dimension_id?: number
  limit?: number
  offset?: number
}

export interface ProcurementBudgetInput {
  dimension_id: number | null
  period: string
  limit_czk: Amount
  revision: number
  owner_id?: number | null
}

export interface ProcurementBudget extends ProcurementBudgetInput {
  id: number
  reserved_czk: Amount
  spent_czk: Amount
  available_czk: Amount
  owner_name?: string | null
}

export type ProcurementReportView = 'balances' | 'forecast' | 'alerts'
export interface ProcurementReportFilters {
  view: ProcurementReportView
  q?: string
  document_id?: number
  dimension_id?: number
  vendor_id?: number
  requester_id?: number
  from?: string
  to?: string
  limit?: number
  offset?: number
}

export interface ProcurementReportAmounts {
  ordered_czk: Amount
  billed_czk: Amount
  remaining_czk: Amount
  forecast_czk: Amount
  forecast_unscheduled_czk?: Amount
}

export type ProcurementAlert = 'overdue_payment_plan' | 'delivery_due' | 'expiring_contract' | 'missing_due_date'
  | 'pending_approval' | 'unused_balance' | 'repeated_below_limit' | 'invoice_before_receipt'

export interface ProcurementReportRow extends ProcurementReportAmounts {
  document_id: number
  line_id: number
  number: string
  title: string
  kind: ProcurementKind
  status: ProcurementStatus
  vendor_name: string | null
  requester_name: string | null
  description: string
  dimension_ids: number[]
  currency: string
  exchange_rate?: Amount | null
  due_date: string | null
  delivery_date: string | null
  alert: ProcurementAlert | null
  invoices: { id: number; number: string; net_amount: Amount }[]
}

export interface ProcurementReport {
  items: ProcurementReportRow[]
  total: number
  totals: ProcurementReportAmounts
}

export const procurementApi = {
  settings: () => api.get<ProcurementSettings>('/procurement/settings').then(r => r.data),
  saveSettings: (payload: ProcurementSettingsInput) => api.put<ProcurementSettings>('/procurement/settings', payload).then(r => r.data),
  lookups: () => api.get<ProcurementLookups>('/procurement/lookups').then(r => r.data),
  documents: (params: ProcurementDocumentFilters) => api.get<{ items: ProcurementSummary[]; total: number }>('/procurement/documents', { params }).then(r => r.data),
  document: (id: number) => api.get<ProcurementDocument>(`/procurement/documents/${id}`).then(r => r.data),
  saveDocument: (payload: ProcurementDocumentInput, id?: number) => (
    id ? api.put<ProcurementDocument>(`/procurement/documents/${id}`, payload)
      : api.post<ProcurementDocument>('/procurement/documents', payload)
  ).then(r => r.data),
  preview: (id: number, revision: number) =>
    api.post<ApprovalPlan>(`/procurement/documents/${id}/preview`, { revision }).then(r => r.data),
  action: (id: number, action: ProcurementAction, payload: { revision: number; comment?: string }) =>
    api.post<ProcurementDocument>(`/procurement/documents/${id}/${action}`, payload).then(r => r.data),
  closeLine: (id: number, payload: { revision: number; line_id: number; comment: string }) =>
    api.post<ProcurementDocument>(`/procurement/documents/${id}/close-line`, payload).then(r => r.data),
  tasks: (params: { limit: number; offset: number }) =>
    api.get<{ data: ProcurementTask[]; total?: number }>('/procurement/tasks', { params }).then(r => r.data),
  decide: (id: number, payload: { revision: number; task_id: number; decision: ProcurementDecision; comment?: string }) =>
    api.post<ProcurementDocument>(`/procurement/documents/${id}/decide`, payload).then(r => r.data),
  budgets: (year: number) => api.get<{ items: ProcurementBudget[] }>('/procurement/budgets', { params: { year } }).then(r => r.data),
  saveBudget: (payload: ProcurementBudgetInput) => api.put<{ items: ProcurementBudget[] }>('/procurement/budgets', payload).then(r => r.data),
  report: (params: ProcurementReportFilters) => api.get<ProcurementReport>('/procurement/report', { params }).then(r => r.data),
}
