import { api } from './client'
import type { PurchaseInvoiceSubmissionStatus } from './purchaseInvoiceSubmissions'

export const clientDocumentCollectionPath = '/documents/collection'
export type DocumentCollectionState = 'pending' | 'submitted' | 'received'
export type CollectionItemState = 'missing' | 'provided' | 'not_applicable'

export interface DocumentCollectionSettings {
  enabled: boolean
  cadence_months: 1 | 3
  due_day: number
  checklist: string[]
  reminders_enabled: boolean
}

export interface DocumentCollectionSummary {
  id: number
  period_start: string
  period_end: string
  due_date: string
  state: DocumentCollectionState
  no_documents: boolean
}

export interface DocumentCollectionItem {
  id: number
  label: string
  state: CollectionItemState
  uploads: Array<{ id: number; name: string; status: PurchaseInvoiceSubmissionStatus }>
}

export interface DocumentCollection extends DocumentCollectionSummary {
  items: DocumentCollectionItem[]
}

interface DocumentCollectionPage {
  settings: DocumentCollectionSettings | null
  items: DocumentCollectionSummary[]
}

const path = '/document-collections'

export const clientDocumentCollectionsApi = {
  list: (before?: string) =>
    api.get<DocumentCollectionPage>(path, { params: before ? { before } : undefined }).then(r => r.data),
  get: (id: number) => api.get<DocumentCollection>(`${path}/${id}`).then(r => r.data),
  save: (settings: DocumentCollectionSettings) =>
    api.put<DocumentCollectionSettings>(`${path}/settings`, settings).then(r => r.data),
  setItem: (id: number, item: number, change: { state: CollectionItemState } | { submission_id: number }) =>
    api.put<DocumentCollection>(`${path}/${id}/items/${item}`, change).then(r => r.data),
  upload: (id: number, item: number, file: File) => {
    const form = new FormData()
    form.append('file', file)
    return api.post<DocumentCollection>(`${path}/${id}/items/${item}/upload`, form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },
  unlink: (id: number, item: number, submission: number) =>
    api.delete<DocumentCollection>(`${path}/${id}/items/${item}/uploads/${submission}`).then(r => r.data),
  submit: (id: number, no_documents: boolean) =>
    api.post<DocumentCollection>(`${path}/${id}/submit`, { no_documents }).then(r => r.data),
  review: (id: number, received: boolean) =>
    api.post<DocumentCollection>(`${path}/${id}/review`, { received }).then(r => r.data),
}
