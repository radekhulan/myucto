import axios from 'axios'
import { api } from './client'
import { apiErrorCode, apiErrorMessage } from './errors'
import { dimensionValuePlainLabel } from '@/utils/dimensionValuePlainLabel'
import type { ApprovalStepMode, ApprovalWorkflowOverview } from './purchaseApprovalWorkflow'
import type { DocumentRequest } from './documentRequests'

/** Souhrnný stav schvalování dokladu (sloupec `purchase_invoices.approval_status`). */
export type PurchaseApprovalStatus = 'none' | 'pending' | 'approved' | 'rejected'
/** Stav jednoho kola schvalování u jednoho schvalovatele. */
export type PurchaseApprovalRoundStatus = 'pending' | 'approved' | 'rejected' | 'returned' | 'cancelled'
export type PurchaseApprovalDecision = 'approve' | 'reject' | 'return'

export interface PurchaseApprovalWorkflowStep {
  name: string
  stage: number
  mode: ApprovalStepMode
  app_only?: boolean
}

export interface PurchaseApprovalDimensionValue {
  id: number
  code: string
  name: string
  type_name?: string
}

export interface PurchaseApprovalUser {
  id: number
  name: string
  email: string | null
}

export interface PurchaseApprovalInvoiceBrief {
  id: number
  document_number: string | null
  supplier_name: string | null
  issue_date: string | null
  due_date: string | null
  total_without_vat: number
  total_with_vat: number
  currency: string
  has_pdf: boolean
  status: string
  approval_status: PurchaseApprovalStatus
}

export interface PurchaseApprovalRow {
  id: number
  purchase_invoice_id: number
  round: number
  status: PurchaseApprovalRoundStatus
  amount_czk: number
  dimension_value: PurchaseApprovalDimensionValue | null
  approver: PurchaseApprovalUser
  requested_at: string | null
  decided_at: string | null
  decided_via: 'app' | 'email' | null
  comment: string | null
  invoice: PurchaseApprovalInvoiceBrief
  workflow_step?: PurchaseApprovalWorkflowStep | null
  workflow_group_id?: number | null
  workflow_run_id?: number | null
}

export interface PurchaseApprovalDecideResult extends PurchaseApprovalRow {
  invoice_approval_status: PurchaseApprovalStatus
}

export interface PurchaseApprovalRequirement {
  dimension_value: PurchaseApprovalDimensionValue
  approver: PurchaseApprovalUser | null
  amount_czk: number
}

export interface PurchaseInvoiceApprovals {
  data: PurchaseApprovalRow[]
  required: boolean
  requirements: PurchaseApprovalRequirement[]
  workflow?: ApprovalWorkflowOverview
}

export interface PurchaseApprovalListMeta {
  total: number
  page: number
  pages: number
}

export interface PurchaseApprovalListParams {
  status: 'pending' | 'decided'
  scope?: 'mine' | 'all'
  page?: number
}

export type PurchaseWorkQueueState = 'intervention' | 'waiting' | 'accountant' | 'discussion' | 'payment' | 'done'
export type PurchaseWorkCaseStatus = 'blocked' | 'returned' | 'rejected' | 'waiting' | 'accountant' | 'discussion' | 'payment' | 'done'
export type PurchaseWorkQueueDocumentKind = 'invoice' | 'receipt' | 'credit_note' | 'advance' | 'tax_document'

export interface PurchaseWorkQueueParams {
  state: PurchaseWorkQueueState
  case_status?: 'blocked' | 'returned' | 'rejected'
  search?: string
  due?: 'overdue' | 'soon' | 'later'
  dimensions?: 'with' | 'without'
  document_kind?: PurchaseWorkQueueDocumentKind
  owner_user_id?: number
  vendor_id?: number
  page?: number
  insights?: 1
}

export interface PurchaseWorkQueueTask {
  id: number
  user_id: number
  name: string
  step: string | null
  supports_handoff: boolean
  app_only?: boolean
  requested_at: string
  last_reminder_at: string | null
}

export interface PurchaseWorkQueueCase {
  id: number
  vendor_id: number
  document_number: string | null
  supplier_name: string
  document_kind: PurchaseWorkQueueDocumentKind
  due_date: string
  total_without_vat: number
  total_with_vat: number
  currency: string
  invoice_status: string
  approval_status: PurchaseApprovalStatus
  case_status: PurchaseWorkCaseStatus
  since: string
  age_days: number
  overdue: boolean
  requester: { id: number; name: string } | null
  issues: { key: string; code: string }[]
  comment: string | null
  tasks: PurchaseWorkQueueTask[]
}

export interface PurchaseWorkQueueInsight {
  id: number
  name: string
  documents: number
  overdue: number
  oldest_days: number
}

export interface PurchaseWorkQueueResult {
  data: PurchaseWorkQueueCase[]
  meta: PurchaseApprovalListMeta
  insights: { owners: PurchaseWorkQueueInsight[]; vendors: PurchaseWorkQueueInsight[] } | null
}

export interface PurchaseApprovalDiscussionItem {
  id: number
  asked_by: string | null
  assigned_to: string | null
  answered_by: string | null
  target_accounting: boolean
  question: string
  answer: string | null
  asked_at: string
  answered_at: string | null
  resolved_at: string | null
  can_answer: boolean
  can_resolve: boolean
}

export interface PurchaseApprovalDiscussionResult {
  data: PurchaseApprovalDiscussionItem[]
  can_ask: boolean
  assignees: { id: number; name: string }[]
  next_before: number | null
  client_requests: Pick<DocumentRequest, 'id' | 'description' | 'status' | 'deadline'>[]
  can_link_client_requests: boolean
}

export type PurchaseApprovalDiscussionChange =
  | { action: 'ask'; assignee_id?: number; message: string }
  | { action: 'answer'; discussion_id: number; message: string }
  | { action: 'resolve'; discussion_id: number }
  | { action: 'link_client_request' | 'unlink_client_request'; document_request_id: number }

export interface PurchaseRecurringReviewInvoice {
  id: number
  document_number: string
  issue_date: string
  total_with_vat: number
}

export interface PurchaseRecurringReviewResult {
  currency: string
  period_start: string
  period_end_exclusive: string
  period_total: number
  other_period_documents: number
  limit: number | null
  over_limit: boolean
  gross_amount_changed: boolean
  payment_account_changed: boolean
  previous: PurchaseRecurringReviewInvoice | null
  possible_duplicates: PurchaseRecurringReviewInvoice[]
  split_signal: {
    rule_id: number
    rule_name: string
    threshold_czk: number
    combined_base_czk: number
    related: (PurchaseRecurringReviewInvoice & { total_without_vat: number })[]
  } | null
}

/** Tělo odpovědi přechodu draft → received u dokladu, který vyžaduje schválení. */
export interface ApprovalRequestedFlag {
  approval_requested?: boolean
  approvals?: PurchaseApprovalRow[]
}

export type PublicPurchaseApprovalState = PurchaseApprovalRoundStatus

export interface PublicPurchaseApprovalItem {
  description: string
  quantity: number
  unit: string
  unit_price: number
  total_without_vat: number
}

export interface PublicPurchaseApproval {
  status: PublicPurchaseApprovalState
  round: number
  dimension_value: PurchaseApprovalDimensionValue | null
  approver_name: string | null
  company: { name: string; logo_url: string | null }
  invoice: {
    document_number: string | null
    supplier_name: string | null
    supplier_ico: string | null
    issue_date: string | null
    tax_date: string | null
    due_date: string | null
    currency: string
    total_without_vat: number
    total_vat: number
    total_with_vat: number
    items: PublicPurchaseApprovalItem[]
    has_pdf: boolean
  }
  decided_at: string | null
  comment: string | null
  expired: boolean
  workflow_step?: PurchaseApprovalWorkflowStep | null
}

export interface PurchaseApprovalDecidePayload {
  decision: PurchaseApprovalDecision
  comment?: string | null
}

export const purchaseApprovalsApi = {
  list: (params: PurchaseApprovalListParams) =>
    api.get<{ data: PurchaseApprovalRow[]; meta: PurchaseApprovalListMeta }>('/purchase-invoice-approvals', { params })
      .then(r => r.data),
  count: () =>
    api.get<{ pending: number }>('/purchase-invoice-approvals/count').then(r => r.data.pending ?? 0),
  countSummary: (supplierId?: number): Promise<{
    supplier_id?: number; pending: number; workflow_enabled: boolean; managed_enabled?: boolean; can_work_queue?: boolean; procurement_enabled?: boolean; procurement_alerts_enabled?: boolean
  }> => api.get<{
    supplier_id?: number; pending?: number; workflow_enabled?: boolean; managed_enabled?: boolean; can_work_queue?: boolean; procurement_enabled?: boolean; procurement_alerts_enabled?: boolean
  }>('/purchase-invoice-approvals/count', supplierId ? { headers: { 'X-Supplier-Id': String(supplierId) } } : {})
    .then(({ data }) => ({
      supplier_id: data.supplier_id,
      pending: data.pending ?? 0,
      workflow_enabled: data.workflow_enabled ?? false,
      managed_enabled: data.managed_enabled ?? false,
      can_work_queue: data.can_work_queue ?? false,
      procurement_enabled: data.procurement_enabled ?? false,
      procurement_alerts_enabled: data.procurement_alerts_enabled ?? false,
    })),
  workQueue: (params: PurchaseWorkQueueParams) =>
    api.get<PurchaseWorkQueueResult>('/purchase-invoice-approvals/work-queue', { params }).then(r => r.data),
  discussion: (invoiceId: number, before?: number) =>
    api.get<PurchaseApprovalDiscussionResult>(`/purchase-invoices/${invoiceId}/workflow-discussion`, { params: { before } }).then(r => r.data),
  changeDiscussion: (invoiceId: number, payload: PurchaseApprovalDiscussionChange) =>
    api.post<PurchaseApprovalDiscussionResult>(`/purchase-invoices/${invoiceId}/workflow-discussion`, payload).then(r => r.data),
  recurringReview: (invoiceId: number, limit?: string) =>
    api.get<PurchaseRecurringReviewResult>(`/purchase-invoices/${invoiceId}/workflow-recurring`, { params: { limit } }).then(r => r.data),
  decide: (id: number, payload: PurchaseApprovalDecidePayload) =>
    api.post<PurchaseApprovalDecideResult>(`/purchase-invoice-approvals/${id}/decide`, payload).then(r => r.data),
  remind: (id: number) =>
    api.post<unknown>(`/purchase-invoice-approvals/${id}/remind`).then(r => r.data),
  handoff: (id: number, reason: string) =>
    api.post<{ id: number; previous_user_id: number; user_id: number }>(`/purchase-invoice-approvals/${id}/handoff`, { reason }).then(r => r.data),

  forInvoice: (invoiceId: number) =>
    api.get<PurchaseInvoiceApprovals>(`/purchase-invoices/${invoiceId}/approvals`).then(r => r.data),
  request: (invoiceId: number) =>
    api.post<PurchaseInvoiceApprovals>(`/purchase-invoices/${invoiceId}/approvals/request`).then(r => r.data),
  cancel: (invoiceId: number) =>
    api.post<unknown>(`/purchase-invoices/${invoiceId}/approvals/cancel`).then(r => r.data),
}

// Veřejné schvalování z e-mailu: samostatný klient bez přesměrování na /login.
const publicApi = axios.create({
  baseURL: '/api/public/purchase-approval',
  withCredentials: false,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
})
publicApi.interceptors.request.use((config) => {
  config.headers.set('Accept-Language', localStorage.getItem('locale') || 'cs')
  return config
})

export const publicPurchaseApprovalApi = {
  get: (token: string) => publicApi.get<PublicPurchaseApproval>(`/${token}`).then(r => r.data),
  decide: (token: string, payload: PurchaseApprovalDecidePayload) =>
    publicApi.post<PublicPurchaseApproval>(`/${token}/decide`, payload).then(r => r.data),
  pdfUrl: (token: string) => `/api/public/purchase-approval/${token}/pdf`,
}

/** Chyba 422 `approval_no_approver`: středisko nemá odpovědnou osobu, doklad nejde odeslat ke schválení. */
export function isApprovalNoApprover(err: unknown): boolean {
  return apiErrorCode(err) === 'approval_no_approver'
}

/**
 * Název střediska z chyby `approval_no_approver`. Smlouva tvar těla neurčuje,
 * proto se zkouší několik umístění; bez názvu zůstane obecná hláška serveru.
 */
export function approvalNoApproverDimension(err: any): string {
  const e = err?.response?.data?.error ?? {}
  if (Array.isArray(e.dimension_values) && e.dimension_values.length > 0) {
    return e.dimension_values
      .map((v: { code?: string; name?: string | null; semantic_key?: string | null }) => dimensionValuePlainLabel({ code: v.code ?? '', name: v.name ?? null, semantic_key: v.semantic_key }))
      .filter(Boolean)
      .join(', ')
  }
  const value = e.dimension_value ?? e.dimension ?? null
  const name = (typeof value === 'object' && value ? (value.name ?? value.code) : null)
    ?? e.dimension_value_name ?? e.dimension_name ?? e.name
  return typeof name === 'string' ? name : ''
}

export function approvalErrorMessage(err: unknown, t: (key: string, params?: Record<string, unknown>) => string): string {
  if (isApprovalNoApprover(err)) {
    const name = approvalNoApproverDimension(err)
    return name
      ? t('purchase_approval.no_approver', { name })
      : t('purchase_approval.no_approver_generic')
  }
  return apiErrorMessage(err)
}
