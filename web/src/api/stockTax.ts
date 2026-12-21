import { api } from './client'

export type TaxExpenseMethod = 'nondeductible' | 'compensated' | 'qualifying_damage' | 'documented_disposal' | 'approved_norm' | 'promotional_gift'
export type TaxVatMethod = 'not_applicable' | 'documented_loss' | 'external_document' | 'section77'
export type TaxIssuePurpose = 'shortage' | 'damage' | 'disposal' | 'donation' | 'normal_loss'

export interface StockTaxIssue {
  id: number
  doc_number: string
  doc_date: string
  description: string
  warehouse_id: number
  warehouse: string
  purpose: TaxIssuePurpose
  assessment_id: number | null
  nondeductible: string | null
  vat_amount: string | null
  income_treatment: TaxExpenseMethod | null
  vat_treatment: TaxVatMethod | null
}

export interface StockTaxItem {
  id: number
  stock_item_id: number
  unit: string
  sku: string
  name: string
  qty: string
  value_total: string
}

export interface StockTaxSource {
  purchase_invoice_item_id: number | null
  invoice_qty: string
  stock_qty: string
  claimed_vat: string
  deduction_until: string
  evidence_ref: string
}

export interface StockTaxProtocol {
  cause: string
  procedure: string
  place: string
  disposition: string
  responsible_person: string
  performed_on: string
  time: string
  evidence_ref: string
  restricted_goods_ref?: string
  restricted_goods: '' | 'not_present' | 'cannot_be_circulated'
}

export interface StockTaxRecovery {
  id: number
  journal_entry_id: number
  recovery_on: string
  excluded_amount: string
  prior_excluded_amount: string
  evidence_ref: string
  cancelled_at: string | null
  cancel_reason: string | null
}

export interface StockTaxVatPreview {
  vat_on: string
  vat_amount: string
  sources: {
    purchase_invoice_id: number
    purchase_invoice_item_id: number
    invoice_qty: string
    stock_qty: string
    claimed_vat: string
    claim_on: string
    deduction_until: string
    section76_provisional_percent: number | null
    section76_final_percent: number | null
  }[]
}

export interface StockTaxProof {
  id: number
  nondeductible: string
  vat_amount: string | null
  vat_on: string | null
  vat_journal_entry_id: number | null
  vat_filed?: boolean
  vat_return_filed?: boolean
  vat_external_stale?: boolean
  vat_followup?: { purchase_invoice_id: number; credit_invoice_id: number; claim_on: string; deduction_vat: number }[]
  vat_review?: {
    id: number
    original_vat_on: string
    reviewed_on: string
    amount: string
    reason: string
    evidence_ref: string
    journal_entry_id: number | null
    approved_amount: string | null
    approved_at: string | null
  } | null
  income_treatment: TaxExpenseMethod
  vat_treatment: TaxVatMethod
  proof: { reason: string; evidence_ref: string; authority_ref?: string; vat_document_ref?: string; vat_document_on?: string; vat_invoice_id?: number; gift_unit_value?: string; gift_count?: number; gift_vat_basis?: string; vat_date_reason?: string }
  protocol: StockTaxProtocol | null
  document_snapshot: { doc_number: string; doc_date: string; warehouse: string; items: StockTaxItem[]; book_cost: string }
  approved_at: string
  approved_by: number
  cancelled_at: string | null
  cancel_reason: string | null
  vat_sources: (StockTaxSource & StockTaxVatPreview['sources'][number] & {
    id: number
    original_vat?: string
    deduction_before_section76?: string
    calculation?: { invoice_unit: string; stock_unit: string; section75_percent: number | null; used_vat: string; credit: string; section74b: string }
  })[]
  recoveries: StockTaxRecovery[]
  compensation_entry_id: number | null
  compensation_amount: string | null
  norm_qty: string | null
  norm_allocations?: { stock_item_id: number; sku: string; name: string; unit: string; norm_qty: string; loss_qty: string }[]
}

export interface StockTaxGiftRevaluation {
  revaluation_on: string
  revaluation_amount: string
  previous_unit_value: string
  book_unit_value: string
  threshold_exceeded: boolean
  estimated_from_net: boolean
  prior_period: boolean
  review: { unit_value: string; deductible: number; reason: string; evidence_ref: string; prior_period_ref: string | null; vat_followup: string | null } | null
}

export interface StockTaxReclassification {
  id?: number
  fingerprint?: string
  lines: { debit: string; credit: string; amount: string }[]
  journal_entry_id?: number | null
  evidence_ref?: string
  approved_at?: string
}

export interface StockTaxIssueDetail extends Omit<StockTaxIssue, 'assessment_id' | 'income_treatment' | 'vat_treatment' | 'nondeductible' | 'vat_amount'> {
  accounting_revision: number
  status: string
  items: StockTaxItem[]
  origin?: string
  matching_norms?: StockTaxNorm[]
  norm_reclassification?: StockTaxReclassification | null
  gift_revaluations?: StockTaxGiftRevaluation[]
  book_cost: string
  history: StockTaxProof[]
  cost_adjustments?: { adjustment_id: number; journal_entry_id: number; entry_date: string; amount: string }[]
  vat_payer?: boolean
  vat_linked_sources?: { source_id: number; stock_item_id: number; qty: string }[]
  vat_candidates: { id: number; purchase_invoice_id: number; vendor_invoice_number: string; issue_date: string; sku: string; quantity: string }[]
}

export interface StockTaxNorm {
  id: number
  stock_item_id: number
  warehouse_id: number
  sku: string
  item: string
  warehouse: string
  starts_on: string
  ends_on: string
  limit_qty: string
  remaining_qty: string
  rationale: string
  evidence_ref: string
}

export interface StockTaxAllowance {
  id: number
  entry_date: string
  journal_entry_id: number
  amount: string
  reason: string
  evidence_ref: string
}

export interface StockTaxAllowanceCreate extends StockTaxAllowance {
  sku: string
  item: string
  warehouse: string
  gross_value: string
  estimated_value: string
  remaining_amount: string
}

export interface StockTaxAllowanceRelease extends StockTaxAllowance {
  creation_id: number
  stock_document_id: number | null
}

function scope(supplierId: number) {
  return { headers: { 'X-Supplier-Id': String(supplierId) } }
}

export const stockTaxApi = {
  documents: (supplier: number, from: string, to: string, offset: number, revaluedGifts = false) => api.get<{ rows: StockTaxIssue[]; has_more: boolean }>('/stock/tax', {
    ...scope(supplier), params: { from, to, offset, revalued_gifts: revaluedGifts ? 1 : undefined },
  }).then(response => response.data),
  document: (supplier: number, id: number) => api.get<StockTaxIssueDetail>(`/stock/tax/documents/${id}`, scope(supplier)).then(response => response.data),
  previewVat: (supplier: number, id: number, body: Record<string, unknown>) => api.post<StockTaxVatPreview>(`/stock/tax/documents/${id}/vat-preview`, body, scope(supplier)).then(response => response.data),
  approve: (supplier: number, id: number, body: Record<string, unknown>) => api.post<{ id: number }>(`/stock/tax/documents/${id}/approve`, { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  cancel: (supplier: number, id: number, reason: string) => api.post<{ cancelled: true }>(`/stock/tax/assessments/${id}/cancel`, { reason, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  reviewVat: (supplier: number, assessment: number, body: Record<string, unknown>) => api.post<{ id: number }>(`/stock/tax/assessments/${assessment}/vat-review`, { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  recordReclassification: (supplier: number, assessment: number, body: Record<string, unknown>) => api.post<{ id: number }>(`/stock/tax/assessments/${assessment}/norm-reclassification`, { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  recordGiftReview: (supplier: number, assessment: number, body: Record<string, unknown>) => api.post<{ id: number }>(`/stock/tax/assessments/${assessment}/gift-review`, { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  approveRecovery: (supplier: number, assessment: number, body: Record<string, unknown>) => api.post<{ id: number }>(`/stock/tax/assessments/${assessment}/recoveries`, { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  cancelRecovery: (supplier: number, id: number, reason: string) => api.post<{ cancelled: true }>(`/stock/tax/recoveries/${id}/cancel`, { reason, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  norms: (supplier: number, date: string) => api.get<StockTaxNorm[]>('/stock/tax/norms', { ...scope(supplier), params: { date } }).then(response => response.data),
  approveNorm: (supplier: number, body: Record<string, unknown>) => api.post<{ id: number }>('/stock/tax/norms', { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
  allowances: (supplier: number, date: string) => api.get<{ creations: StockTaxAllowanceCreate[]; releases: StockTaxAllowanceRelease[] }>('/stock/tax/allowances', {
    ...scope(supplier), params: { date },
  }).then(response => response.data),
  approveAllowance: (supplier: number, body: Record<string, unknown>) => api.post<{ id: number }>('/stock/tax/allowances', { ...body, supplier_id: supplier }, scope(supplier)).then(response => response.data),
}
