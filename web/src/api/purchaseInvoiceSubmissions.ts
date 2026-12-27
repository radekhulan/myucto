import { requestSupplierId } from '@/workspace/supplierContext'
import { api } from './client'
import type { PdfPagePlan, PdfSplitResult } from './purchasePdfSplit'

export type PurchaseInvoiceSubmissionStatus =
  | 'submitted'
  | 'processing'
  | 'needs_information'
  | 'processed'
  | 'rejected'

export type PurchaseInvoiceSubmissionKindHint =
  | 'invoice'
  | 'receipt'
  | 'credit_note'
  | 'advance'
  | 'tax_document'
  | 'other'

export interface PurchaseInvoiceSubmission {
  id: number
  supplier_id: number
  document_id: number
  bank_transaction_id: number | null
  supersedes_submission_id: number | null
  replacement_submission_id: number | null
  submitted_by: number | null
  submitted_via: 'portal' | 'document_request' | 'staff' | 'email' | 'cloud' | 'folder'
  note: string | null
  document_kind_hint: PurchaseInvoiceSubmissionKindHint | null
  status: PurchaseInvoiceSubmissionStatus
  status_reason: string | null
  purchase_invoice_id: number | null
  processed_at: string | null
  created_at: string
  updated_at: string
  original_name: string
  mime_type: string
  doc_type: 'pdf' | 'image' | 'xml' | 'other'
  size_bytes: number
  submitted_by_name: string | null
  vendor_invoice_number: string | null
  purchase_invoice_varsymbol: string | null
  vendor_name: string | null
  request_count: number
  /** Dimenze zvolené při nahrání (typ → hodnota), propíšou se do hlavičky vytěženého dokladu. */
  dimensions?: Record<number, number>
  duplicate?: boolean
  can_delete?: boolean
  /**
   * Interní diagnostika zpracování — servíruje ji jen účetní fronta.
   * V odpovědi klientského portálu tyhle klíče nejsou, viz
   * PortalPurchaseInvoiceSubmissionAction::portalView().
   */
  extraction_status?: 'not_started' | 'running' | 'succeeded' | 'failed'
  extraction_source?: string | null
  extraction_error?: string | null
  /** Evidovaná faktura se stejným číslem a datem, ale jinými částkami (opravená verze). */
  conflict_purchase_invoice_id?: number | null
  conflict_invoice_status?: string | null
  conflict_invoice_number?: string | null
  /** Vytěžení se nedokončilo (přerušený požadavek); podání jde vytěžit znovu nebo smazat. */
  processing_stale?: boolean
  split_parent_id?: number | null
  intake_parent_id?: number | null
  intake_attachment_count?: number
  document_sha256?: string
  thumb_status?: string
  processed_by?: number | null
  processed_by_name?: string | null
  processing_started_at?: string | null
  /** Odběratel přečtený vytěžením (ISDOC/AI); podle něj fronta navrhuje přesun. */
  detected_buyer_ic?: string | null
  detected_buyer_dic?: string | null
  /** Firma, které doklad podle odběratele patří a do které ho uživatel smí přesunout. */
  move_suggestion?: { supplier_id: number; supplier_name: string } | null
  /** Při rozděleném nahrání: název firmy, kam doklad odešel (null = aktivní firma). */
  target_supplier_name?: string | null
}

export interface SubmissionMoveTargets {
  targets: Array<{ id: number; name: string; ic: string | null; dic: string | null }>
  suggestion: { supplier_id: number; matched_by: string | null } | null
  /** Proč doklad přesunout nejde; null = jde. */
  blocked_reason: string | null
}

export interface PurchaseInvoiceSubmissionPage {
  items: PurchaseInvoiceSubmission[]
  total: number
  managed_intake?: boolean
}

export interface SubmissionUploadResult {
  items: PurchaseInvoiceSubmission[]
  created: number
  duplicates: number
  errors: Array<{ filename: string; code: string; message: string }>
}

/**
 * Přímá navigace v prohlížeči (iframe/img/`<a href>`) neposílá hlavičku
 * `X-Supplier-Id` z axios interceptoru — aktivní firma musí jít v query paramu,
 * jinak server spadne na fallback MIN(supplier.id) a doklad jiné firmy nenajde.
 */
function fileUrl(path: string): string {
  const sid = requestSupplierId()
  const params = new URLSearchParams()
  if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
  const qs = params.toString()
  return `/api${path}${qs ? '?' + qs : ''}`
}

function uploadForm(
  files: File[],
  note: string,
  documentKindHint: PurchaseInvoiceSubmissionKindHint | null,
  dimensions: Record<number, number | null> = {},
  distribute = false,
  intakeBatch?: string,
): FormData {
  const fd = new FormData()
  for (const file of files) fd.append('file[]', file, file.name)
  if (distribute) fd.append('distribute', '1')
  if (intakeBatch) fd.append('intake_batch', intakeBatch)
  if (note.trim()) fd.append('note', note.trim())
  if (documentKindHint) fd.append('document_kind_hint', documentKindHint)
  for (const [typeId, valueId] of Object.entries(dimensions)) {
    if (valueId) fd.append(`dimensions[${typeId}]`, String(valueId))
  }
  return fd
}

/** Hodnoty dimenze, které smí zvolit klient na portálu (jen aktivní střediska firmy). */
export interface PortalDimensionChoiceType {
  id: number
  name: string
  values: Array<{ id: number; code: string; name: string; parent_id: number | null }>
}

export const portalPurchaseInvoiceSubmissionsApi = {
  list: (status?: PurchaseInvoiceSubmissionStatus) =>
    api.get<PurchaseInvoiceSubmissionPage>('/portal/purchase-invoice-submissions', {
      params: status ? { status } : undefined,
    }).then(r => r.data),
  dimensions: () =>
    api.get<{ types: PortalDimensionChoiceType[] }>('/portal/purchase-invoice-submissions/dimensions').then(r => r.data.types),
  upload: (files: File[], note: string, documentKindHint: PurchaseInvoiceSubmissionKindHint | null, dimensions: Record<number, number | null> = {}) =>
    api.post<SubmissionUploadResult>(
      '/portal/purchase-invoice-submissions',
      uploadForm(files, note, documentKindHint, dimensions),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data),
  resubmit: (id: number, file: File, note: string) =>
    api.post<SubmissionUploadResult>(
      `/portal/purchase-invoice-submissions/${id}/resubmit`,
      uploadForm([file], note, null),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data),
  remove: (id: number) =>
    api.delete<{ ok: boolean; document_id: number }>(`/portal/purchase-invoice-submissions/${id}`).then(r => r.data),
  previewUrl: (id: number) => fileUrl(`/portal/purchase-invoice-submissions/${id}/preview`),
  downloadUrl: (id: number) => fileUrl(`/portal/purchase-invoice-submissions/${id}/download`),
}

export type PurchaseInvoiceSubmissionSource = PurchaseInvoiceSubmission['submitted_via']

export interface EmailIntakeAccount {
  id: number
  name: string
  enabled: boolean
  ingest_pdf_invoices: boolean
  ingest_pdf_statements: boolean
  distribute_to_suppliers: boolean
  last_scan_at: string | null
  last_scan_status: 'ok' | 'error' | null
  last_scan_message: string | null
}

/** Zpráva, kterou skener schránky kvůli velikosti nestáhl; zpracuje se ručně. */
export interface EmailOversizedMessage {
  id: number
  imap_account_id: number | null
  imap_account_name: string | null
  imap_uid: number | null
  message_size: number | null
  message_date: string | null
  sender: string | null
  subject: string | null
  processed_at: string
}

export interface EmailIntakeStatus {
  accounts: EmailIntakeAccount[]
  active: boolean
  days: number
  received: number
  waiting: number
  oversized_messages: EmailOversizedMessage[]
  oversized_limit_mb: number
}

export const purchaseInvoiceSubmissionsApi = {
  list: (status?: PurchaseInvoiceSubmissionStatus, via?: PurchaseInvoiceSubmissionSource) =>
    api.get<PurchaseInvoiceSubmissionPage>('/purchase-invoice-submissions', {
      params: status || via ? { ...(status ? { status } : {}), ...(via ? { via } : {}) } : undefined,
    }).then(r => r.data),
  emailStatus: () =>
    api.get<EmailIntakeStatus>('/purchase-invoice-submissions/email-status').then(r => r.data),
  dismissOversizedEmail: (id: number) =>
    api.post<{ dismissed: boolean }>(`/purchase-invoice-submissions/email-oversized/${id}/dismiss`, {}).then(r => r.data),
  /**
   * Doklad, který přišel mimo portál (e-mailem, papírově) — účetní ho vloží do fronty sama.
   * `distribute` pošle každý soubor do firmy podle odběratele (jen firmy s právem na příchozí doklady).
   */
  upload: (files: File[], note: string, documentKindHint: PurchaseInvoiceSubmissionKindHint | null, dimensions: Record<number, number | null> = {}, distribute = false, intakeBatch?: string) =>
    api.post<SubmissionUploadResult>(
      '/purchase-invoice-submissions',
      uploadForm(files, note, documentKindHint, dimensions, distribute, intakeBatch),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data),
  get: (id: number) =>
    api.get<PurchaseInvoiceSubmission>(`/purchase-invoice-submissions/${id}`).then(r => r.data),
  extract: (id: number, withoutItems = false, requireReview = false) =>
    api.post<PurchaseInvoiceSubmission>(`/purchase-invoice-submissions/${id}/extract`,
      { ...(withoutItems ? { without_items: true } : {}), ...(requireReview ? { require_review: true } : {}) }).then(r => r.data),
  planPdfExtraction: (id: number, aiPlan = false) =>
    api.post<PdfPagePlan>(`/purchase-invoice-submissions/${id}/extract`,
      aiPlan ? { pdf_page_plan: true, pdf_page_ai: true } : { pdf_page_plan: true }).then(r => r.data),
  extractPdfParts: (id: number, withoutItems: boolean, ranges: string[], requireReview = false) =>
    api.post<PdfSplitResult>(`/purchase-invoice-submissions/${id}/extract`,
      { pdf_page_ranges: ranges, without_items: withoutItems, ...(requireReview ? { require_review: true } : {}) }).then(r => r.data),
  needsInformation: (id: number, reason: string) =>
    api.post<PurchaseInvoiceSubmission>(`/purchase-invoice-submissions/${id}/needs-information`, { reason }).then(r => r.data),
  reject: (id: number, reason: string) =>
    api.post<PurchaseInvoiceSubmission>(`/purchase-invoice-submissions/${id}/reject`, { reason }).then(r => r.data),
  /** Doplní dimenze vybraným podáním; zvolené typy přepíše, ostatní nechá. */
  bulkDimensions: (ids: number[], dimensions: Record<number, number | null>) =>
    api.post<{ updated: number[]; skipped: number[] }>('/purchase-invoice-submissions/dimensions', { ids, dimensions }).then(r => r.data),
  /** Vyřadí podání z fronty a originál pošle do koše Dokumentů (documents.inbox.delete). */
  remove: (id: number) =>
    api.delete<{ ok: boolean; document_id: number }>(`/purchase-invoice-submissions/${id}`).then(r => r.data),
  /** Firmy, do kterých jde doklad přesunout, a návrh podle odběratele. */
  moveTargets: (id: number) =>
    api.get<SubmissionMoveTargets>(`/purchase-invoice-submissions/${id}/move-targets`).then(r => r.data),
  /** Přesune doklad do příchozích dokladů jiné firmy; ve zdrojové firmě jde originál do koše. */
  move: (id: number, targetSupplierId: number) =>
    api.post<{ target_supplier_id: number; submission_id: number; duplicate: boolean }>(
      `/purchase-invoice-submissions/${id}/move`,
      { target_supplier_id: targetSupplierId },
    ).then(r => r.data),
  previewUrl: (id: number) => fileUrl(`/purchase-invoice-submissions/${id}/preview`),
  downloadUrl: (id: number) => fileUrl(`/purchase-invoice-submissions/${id}/download`),
}
