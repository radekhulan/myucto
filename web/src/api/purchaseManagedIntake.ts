import { api } from './client'
import type { PurchaseInvoiceSubmissionSource } from './purchaseInvoiceSubmissions'

export const purchaseIntakeSources = ['portal', 'document_request', 'staff', 'email', 'cloud', 'folder'] as const
export type PurchaseIntakeSource = typeof purchaseIntakeSources[number]
export type IntakeAttachmentKind = 'supporting' | 'representation'

export interface IntakeCandidate {
  id: number
  original_name: string
}

export interface IntakeEvidence {
  submission_id: number
  original_name: string
  submitted_via: PurchaseInvoiceSubmissionSource
  created_at: string
  extraction_source: string | null
  split_parent_id: number | null
  split_page_range: string | null
  parent_id: number | null
  deliveries: {
    id: number
    source: PurchaseIntakeSource
    original_name: string
    duplicate: boolean
    received_at: string
  }[]
  related: IntakeCandidate[]
  attachments: (IntakeCandidate & { kind: IntakeAttachmentKind; warning: string | null })[]
}

export interface PurchaseIntakeAiSettings {
  permitted_sources: PurchaseIntakeSource[]
  monthly_limit: number | null
  month_start: string
  attempts: number
}

const endpoint = '/purchase-invoice-submissions'

export const purchaseManagedIntakeApi = {
  evidence: (id: number) => api.get<IntakeEvidence>(`${endpoint}/${id}/intake`).then(r => r.data),
  invoiceEvidence: (id: number) => api.get<{ cases: IntakeEvidence[] }>(`${endpoint}/intake/purchase-invoice/${id}`).then(r => r.data.cases),
  attachment: (id: number, attachmentId: number, kind: IntakeAttachmentKind | null) =>
    api.put<IntakeEvidence>(`${endpoint}/${id}/intake/attachments/${attachmentId}`, { kind }).then(r => r.data),
  getSettings: () => api.get<PurchaseIntakeAiSettings>(`${endpoint}/intake/settings`).then(r => r.data),
  saveSettings: (settings: Pick<PurchaseIntakeAiSettings, 'permitted_sources' | 'monthly_limit'>) =>
    api.put<PurchaseIntakeAiSettings>(`${endpoint}/intake/settings`, settings).then(r => r.data),
}
