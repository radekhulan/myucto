import type { LocationQuery } from 'vue-router'

export const DOCUMENT_WORK_MODES = ['table', 'split', 'form'] as const
export type DocumentWorkMode = typeof DOCUMENT_WORK_MODES[number]

export function documentWorkMode(value: unknown): DocumentWorkMode {
  return DOCUMENT_WORK_MODES.find(mode => mode === value) ?? 'table'
}

export function documentWorkQuery(query: LocationQuery) {
  const view = DOCUMENT_WORK_MODES.find(mode => mode === query.work_view)
  const document = typeof query.work_document === 'string' ? query.work_document : undefined
  return { work_view: view, work_document: view === 'table' ? undefined : document }
}

export function documentWorkId(query: LocationQuery): number | null {
  const document = documentWorkQuery(query).work_document
  if (!document || !/^[1-9]\d*$/.test(document)) return null
  const id = Number(document)
  return Number.isSafeInteger(id) ? id : null
}

export function withoutDocumentWorkQuery(query: LocationQuery): LocationQuery {
  const { work_view: _view, work_document: _document, ...filters } = query
  return filters
}

interface DocumentAppearanceAgenda {
  key: string
  labelKey: string
  work?: string
  editor?: string
  detail?: string
  shared?: string
}

export const DOCUMENT_APPEARANCE_AGENDAS: readonly DocumentAppearanceAgenda[] = [
  { key: 'invoices', labelKey: 'nav.invoices', work: 'invoices', editor: 'sales-editor', detail: 'sales-detail' },
  { key: 'purchase-invoices', labelKey: 'nav.purchase_invoices', work: 'purchase-invoices', editor: 'purchase-editor', detail: 'purchase-detail' },
  { key: 'cash', labelKey: 'cash.title', work: 'cash', editor: 'cash-editor', detail: 'cash-detail' },
  { key: 'internal-documents', labelKey: 'nav.internal_documents', work: 'internal-documents', editor: 'internal-editor', detail: 'internal-detail' },
  { key: 'bank-statement', labelKey: 'display_prefs.document_appearance_bank_statement', work: 'bank-statement', detail: 'bank-statement' },
  { key: 'bank-movements-all', labelKey: 'bank.posting.tab_all', work: 'bank-movements-all', shared: 'bank-movement' },
  { key: 'bank-movements-unposted', labelKey: 'display_prefs.document_appearance_bank_posting', work: 'bank-movements-unposted' },
  { key: 'journal', labelKey: 'nav.accounting_journal', work: 'journal', editor: 'journal-editor', detail: 'journal-detail' },
  { key: 'stock-item', labelKey: 'nav.stock_items', shared: 'stock-item' },
]
