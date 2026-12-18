import type { DocumentListFilterParams, DocumentListInsights } from './documentList'
import { api } from './client'
import type { JournalSide, LinkableDocType, PostedDeletion } from './accounting'
import type { DimensionMap } from './dimensions'

export type InternalDocumentStatus = 'draft' | 'posted' | 'reversed'
export type InternalDocumentKind = 'other' | 'offset' | 'reclassification' | 'write_off' | 'fx_difference' | 'correction' | 'accrual'

export const INTERNAL_DOCUMENT_KINDS: InternalDocumentKind[] = [
  'offset', 'reclassification', 'write_off', 'fx_difference', 'accrual', 'correction', 'other',
]

export interface InternalDocumentLine {
  account_code: string
  side: JournalSide
  amount: number
  is_red_storno?: boolean
  cost_center?: string | null
  dimensions?: DimensionMap
}

export interface InternalDocumentLink {
  doc_type: LinkableDocType
  doc_id: number
  note?: string | null
  /** Číslo navázaného dokladu z API; při ukládání se neposílá. */
  doc_title?: string | null
}

export interface InternalDocument {
  id: number
  /** Řada z číselníku: na konceptu volba, po zaúčtování nová řada (null = řada ID). */
  number_series_id?: number | null
  kind: InternalDocumentKind
  title: string
  document_date: string
  entry_date: string
  partner_id: number | null
  partner_name: string | null
  amount: number
  note: string | null
  status: InternalDocumentStatus
  /** journal = hlavička nad existujícím ručním zápisem (zápis v deníku nejde smazat). */
  origin?: 'draft' | 'journal'
  document_no: string | null
  journal_entry_id: number | null
  reversal_entry_id: number | null
  reversal_reason: string | null
  posted_at: string | null
  reversed_at: string | null
  document_count?: number
  lines?: InternalDocumentLine[]
  document_links: InternalDocumentLink[]
  /** Jen detail zaúčtovaného dokladu: smí se smazat i se zápisem? */
  posted_deletion?: PostedDeletion
}

export interface InternalDocumentPayload {
  cloned_from_id?: number
  /** Řada z číselníku; vynechané = beze změny, null = výchozí řada interních dokladů. */
  number_series_id?: number | null
  kind: InternalDocumentKind
  title: string
  document_date: string
  entry_date: string
  partner_id: number | null
  partner_name: string | null
  note: string | null
  lines: InternalDocumentLine[]
  document_links: InternalDocumentLink[]
}

export interface InternalDocumentFilters extends DocumentListFilterParams {
  status?: InternalDocumentStatus | 'all'
  kind?: InternalDocumentKind
  partner_id?: number
  q?: string
  from?: string
  to?: string
  page?: number
  per_page?: number
  sort_by?: string
  sort_dir?: 'asc' | 'desc'
}

export interface InternalDocumentList {
  insights?: DocumentListInsights
  items: InternalDocument[]
  total: number
  page: number
  per_page: number
  totals?: { posted_amount: number }
}

/** Odkaz deníku na interní doklad (zaúčtování nebo storno). */
export interface JournalInternalDocumentRef {
  id: number
  document_no: string | null
  status: InternalDocumentStatus
  role: 'posting' | 'reversal'
}

export type ScheduleFrequency = 'monthly' | 'quarterly' | 'yearly'
export type ScheduleMode = 'draft' | 'post'

/** Šablona opakovaného dokladu: hlavička a řádky bez dat (data dává termín výskytu). */
export interface InternalDocumentTemplate {
  kind: InternalDocumentKind
  title: string
  partner_id?: number | null
  partner_name?: string | null
  note?: string | null
  lines: InternalDocumentLine[]
  /** Popis s proměnnými ({mesic}, {rok}…); bez něj se použije `title`. */
  title_template?: string | null
  /** Doplní do popisu období výskytu (např. „ 11/2026"). */
  title_sync_period?: boolean
}

export interface InternalDocumentSchedule {
  id: number
  source_document_id: number | null
  name: string
  frequency: ScheduleFrequency
  day_of_month: number
  starts_on: string
  ends_on: string | null
  mode: ScheduleMode
  status: 'active' | 'paused'
  finished: boolean
  next_on: string | null
  next_title: string | null
  amount: number
  template: InternalDocumentTemplate
  last_run_at: string | null
  last_error: string | null
  occurrence_count: number | null
  last_occurs_on: string | null
  created_by_name: string | null
  created_at: string
  occurrences?: { occurrence_index: number; occurs_on: string; internal_document_id: number; document_no: string | null; status: InternalDocumentStatus; amount: number }[]
}

export interface InternalDocumentSchedulePayload {
  source_document_id?: number | null
  /** Jen se `source_document_id`: měsíc a rok v popisu zdrojového dokladu se posouvá s datem výskytu. */
  title_sync_period?: boolean
  template?: InternalDocumentTemplate
  name?: string
  frequency: ScheduleFrequency
  day_of_month: number
  starts_on: string
  ends_on?: string | null
  mode: ScheduleMode
}

/** Návrh opakování z ručních zápisů deníku (stejné účty a podobný text ≥ 3 měsíce po sobě). */
export interface RecurringCandidate {
  signature: string
  label: string
  accounts: { side: JournalSide; account_code: string }[]
  months: string[]
  run: number
  occurrences: number
  last_entry_id: number
  last_entry_date: string
  last_description: string
  last_amount: number
  amount_varies: boolean
  day_of_month: number
  lines: InternalDocumentLine[]
}

export const internalDocumentSchedulesApi = {
  list: () => api.get<{ items: InternalDocumentSchedule[] }>('/accounting/internal-documents/schedules').then(r => r.data.items),
  get: (id: number) => api.get<InternalDocumentSchedule>(`/accounting/internal-documents/schedules/${id}`).then(r => r.data),
  create: (payload: InternalDocumentSchedulePayload) =>
    api.post<InternalDocumentSchedule>('/accounting/internal-documents/schedules', payload).then(r => r.data),
  update: (id: number, payload: Partial<Omit<InternalDocumentSchedulePayload, 'frequency' | 'starts_on' | 'source_document_id'>> & { status?: 'active' | 'paused' }) =>
    api.put<InternalDocumentSchedule>(`/accounting/internal-documents/schedules/${id}`, payload).then(r => r.data),
  remove: (id: number) => api.delete(`/accounting/internal-documents/schedules/${id}`).then(r => r.data),
  /** Vytvoří doklady všech výskytů do dneška (u režimu „zaúčtovat" je i zaúčtuje). */
  generate: (id: number) =>
    api.post<{ created_ids: number[]; posted_ids: number[]; errors: string[] }>(`/accounting/internal-documents/schedules/${id}/generate`).then(r => r.data),
  preview: (payload: { frequency: ScheduleFrequency; day_of_month: number; starts_on: string; ends_on?: string | null; title?: string; title_template?: string | null; title_sync_period?: boolean }) =>
    api.post<{ items: { date: string; title: string }[] }>('/accounting/internal-documents/schedules/preview', payload).then(r => r.data.items),
  candidates: () =>
    api.get<{ items: RecurringCandidate[]; as_of: string }>('/accounting/internal-documents/schedules/candidates').then(r => r.data.items),
  dismissCandidate: (signature: string) =>
    api.post(`/accounting/internal-documents/schedules/candidates/${signature}/dismiss`).then(r => r.data),
}

export const internalDocumentsApi = {
  list: (params: InternalDocumentFilters) =>
    api.get<InternalDocumentList>('/accounting/internal-documents', { params }).then(r => r.data),
  clonePreview: (id: number) => api.get<InternalDocumentPayload>(`/accounting/internal-documents/${id}/clone`).then(r => r.data),
  get: (id: number) => api.get<InternalDocument>(`/accounting/internal-documents/${id}`).then(r => r.data),
  create: (payload: InternalDocumentPayload) =>
    api.post<InternalDocument>('/accounting/internal-documents', payload).then(r => r.data),
  update: (id: number, payload: Partial<InternalDocumentPayload>) =>
    api.put<InternalDocument>(`/accounting/internal-documents/${id}`, payload).then(r => r.data),
  remove: (id: number) => api.delete(`/accounting/internal-documents/${id}`).then(r => r.data),
  /** Poznámka vystaveného dokladu; popis jen u zaúčtovaného (mění i popis zápisu v deníku). */
  updateText: (id: number, payload: { note?: string | null; title?: string }) =>
    api.put<InternalDocument>(`/accounting/internal-documents/${id}/text`, payload).then(r => r.data),
  /** Smaže zaúčtovaný doklad i se zápisem v deníku; `ackLocked` = potvrzený zásah do uzamčeného období. */
  removePosted: (id: number, ackLocked = false) =>
    api.delete<{ deleted: boolean; journal_entry_id: number; number_released: boolean }>(`/accounting/internal-documents/${id}/posted`, {
      params: ackLocked ? { ack_locked: 1 } : undefined,
    }).then(r => r.data),
  post: (id: number) => api.post<InternalDocument>(`/accounting/internal-documents/${id}/post`).then(r => r.data),
  reverse: (id: number, payload: { reason: string; entry_date?: string }) =>
    api.post<InternalDocument>(`/accounting/internal-documents/${id}/reverse`, payload).then(r => r.data),
  fromEntry: (entryId: number, payload: { kind?: InternalDocumentKind; title?: string; note?: string | null } = {}) =>
    api.post<InternalDocument>(`/accounting/internal-documents/from-entry/${entryId}`, payload).then(r => r.data),
  /** Cesta exportu CSV se stejnými filtry jako seznam (pro `downloadApiFile`). */
  exportPath: (params: InternalDocumentFilters) => {
    const query = new URLSearchParams()
    for (const [key, value] of Object.entries(params)) {
      if (value !== undefined && value !== null && value !== '' && key !== 'page' && key !== 'per_page') query.set(key, String(value))
    }
    const qs = query.toString()
    return `/accounting/internal-documents/export${qs ? `?${qs}` : ''}`
  },
}
