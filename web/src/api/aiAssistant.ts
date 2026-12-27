import { api } from './client'
import type { InternalDocumentKind, InternalDocumentPayload } from './internalDocuments'
import type { DimensionMap } from './dimensions'

export interface AiAssistantStatus {
  available: boolean
  reason: string | null
  provider: string | null
  model: string | null
  supports_files: boolean
  /** Výchozí model umí volat nástroje (data firmy, manuál). */
  supports_tools?: boolean
  models?: string[]
  sources?: { manual: boolean; data: boolean; attachments: boolean; rules?: boolean }
}

export const AI_CONTEXT_KINDS = [
  'invoice', 'purchase_invoice', 'bank_transaction', 'journal_entry', 'saldo', 'monthly_check',
  'vat', 'closing', 'stock', 'cash', 'general_ledger', 'trial_balance', 'income_tax', 'vat_control',
] as const

export interface AiAssistantContext {
  kind: (typeof AI_CONTEXT_KINDS)[number]
  id?: number
  ids?: number[]
  as_of?: string
  date_from?: string
  date_to?: string
  account?: string
  year?: number
  month?: number
  period_id?: number
  partner_id?: number
  period?: 'monthly' | 'quarterly'
  currency?: string
  account_match?: 'exact' | 'prefix'
  intent?: 'explain_difference' | 'explain_document' | 'diagnose' | 'procedure'
}

export interface AiVerifiedValue {
  label: string
  value: string
  url?: string | null
  source: string
}

export type AiProgressStage = 'preparing' | 'reading_data' | 'reading_manual' | 'reasoning' | 'validating' | 'complete'

export interface AiProgress {
  stage: AiProgressStage
  step: number
}

export interface AiJournalLine {
  account_code: string
  account_name: string | null
  side: 'debit' | 'credit'
  amount: number
  note: string | null
  dimensions?: DimensionMap | []
  dimension_labels?: string[]
}

export interface AiJournalEntry {
  entry_date: string
  description: string
  document_no: string | null
  lines: AiJournalLine[]
  balanced: boolean
  unknown_accounts: string[]
  dimension_problems?: string[]
}

export type AiOtherItemKind = 'other' | 'rent' | 'loan' | 'deposit' | 'insurance' | 'fee' | 'claim'

export interface AiOtherItemInstallment {
  due_on: string
  amount: number
  principal_amount?: number | null
  interest_amount?: number | null
  fee_amount?: number | null
}

/** Návrh ostatní pohledávky / závazku — zakládá se jen jako koncept. */
export interface AiOtherItem {
  side: 'receivable' | 'payable'
  kind: AiOtherItemKind
  title: string
  partner_id: number | null
  partner_name: string | null
  partner_ico: string | null
  amount: number
  currency: string
  exchange_rate?: number | null
  amount_czk?: number | null
  issued_on: string
  due_on: string
  variable_symbol: string | null
  account_code: string | null
  account_name: string | null
  counter_account_code: string | null
  counter_account_name: string | null
  note: string | null
  installments: AiOtherItemInstallment[]
  installments_valid: boolean
  unknown_accounts: string[]
}

export interface AiInternalDocumentLine {
  account_code: string
  account_name: string | null
  side: 'debit' | 'credit'
  amount: number
  /** Dimenze ve tvaru agendy: typ => hodnota. */
  dimensions: Record<string, number> | number[]
  dimension_labels: string[]
}

/**
 * Návrh interního dokladu. Zakládá se existující cestou (POST /accounting/internal-documents),
 * `problems` jsou nálezy serverové kontroly stejnými pravidly jako zaúčtování ručního dokladu.
 */
export interface AiInternalDocument {
  kind: InternalDocumentKind
  title: string
  document_date: string
  entry_date: string
  partner_id: number | null
  partner_name: string | null
  partner_ico: string | null
  note: string | null
  lines: AiInternalDocumentLine[]
  total_debit: number
  total_credit: number
  balanced: boolean
  unknown_accounts: string[]
  problems: string[]
  postable: boolean
}

export type AiAttachmentRef = { kind: 'file'; index: number } | { kind: 'document'; id: number }

export interface AiDocumentSuggestion {
  attachment: AiAttachmentRef
  folder_id: number | null
  folder_path: string | null
  new_folder_name: string | null
  title: string | null
}

export interface AiHistoryTurn {
  role: 'user' | 'assistant'
  content: string
}

/** Krok asistenta s nástrojem (manuál, data firmy) — bez obsahu výsledku. */
export interface AiToolCall {
  tool: string
  kind: 'manual' | 'data_describe' | 'data' | 'unknown' | string
  label: string
  detail: string
  status: 'ok' | 'error' | string
}

/** Oddíl manuálu, ze kterého odpověď vychází. `url` míří do /manual. */
export interface AiManualSource {
  section_id: string
  chapter: string
  title: string
  url: string
}

export interface AiManualSearchHit extends AiManualSource {
  snippet: string
}

export interface AiAskResponse {
  answer: string
  journal_entries: AiJournalEntry[]
  other_items?: AiOtherItem[]
  internal_documents?: AiInternalDocument[]
  document_suggestions: AiDocumentSuggestion[]
  warnings: string[]
  tool_calls?: AiToolCall[]
  manual_sources?: AiManualSource[]
  context?: AiAssistantContext | null
  verified?: AiVerifiedValue[]
  provider: string
  model: string
  usage: { input_tokens: number; output_tokens: number }
  /** Uložená konverzace a id uložené odpovědi (chybí, když server historii neukládá). */
  conversation_id?: number
  message_id?: number
}

export type AiAppliedKind = 'journal_entry' | 'other_item' | 'internal_document' | 'document'
/** Použité návrhy zprávy: {kind: {index: id}}. Ze serveru může dorazit i jako pole. */
export type AiApplied = Partial<Record<AiAppliedKind, Record<string, number> | number[]>>

export function appliedId(applied: AiApplied | null | undefined, kind: AiAppliedKind, index: number): number | null {
  const bucket = applied?.[kind] as Record<string, number> | number[] | undefined
  if (!bucket) return null
  const v = Array.isArray(bucket) ? bucket[index] : bucket[String(index)]
  const n = Number(v)
  return Number.isInteger(n) && n > 0 ? n : null
}

export interface AiConversationSummary {
  id: number
  title: string
  created_at: string
  updated_at: string
  question_count: number
}

export type AiStoredAttachment = { kind: 'file'; name: string } | { kind: 'document'; id: number }

export interface AiStoredMessage {
  id: number
  role: 'user' | 'assistant'
  content: string
  attachments: AiStoredAttachment[] | null
  response: {
    other_items?: AiOtherItem[]
    internal_documents?: AiInternalDocument[]
    journal_entries?: AiJournalEntry[]
    document_suggestions?: AiDocumentSuggestion[]
    warnings?: string[]
    tool_calls?: AiToolCall[]
    manual_sources?: AiManualSource[]
    context?: AiAssistantContext | null
    verified?: AiVerifiedValue[]
  } | null
  applied: AiApplied | null
  model: string | null
  created_at: string
}

export interface AiConversation {
  id: number
  title: string
  created_at: string
  updated_at: string
  messages: AiStoredMessage[]
  context?: AiAssistantContext | null
}

/** Koncept pro ruční zápis (history.state.aiDraft) — jen JSON-klonovatelná data. */
export interface AiManualDraft {
  entry_date: string
  description: string
  document_no: string
  lines: { account_code: string; side: 'debit' | 'credit'; amount: number }[]
  document_ids: number[]
}

export interface AiAskInput {
  question: string
  history: AiHistoryTurn[]
  files: File[]
  documentIds: number[]
  includeChart: boolean
  model?: string
  /** Navazující dotaz v uložené konverzaci — kontext si server vezme sám. */
  conversationId?: number | null
  context?: AiAssistantContext | null
  requestId?: string
}

export interface AiDocumentSummary {
  ai_summary_short: string | null
  ai_summary_long: string | null
  ai_summary_at: string | null
}

export interface AiDocumentAnalysis {
  detail: 'short' | 'long'
  accounting: boolean
  answer: string
  fields: { label: string; value: string }[]
  journal_entries: AiJournalEntry[]
  other_items?: AiOtherItem[]
  warnings: string[]
  provider: string | null
  model: string | null
  created_at: string | null
}

/** Tělo POST /accounting/internal-documents z návrhu AI: stejný tvar jako ruční editor. */
export function internalDocumentPayload(doc: AiInternalDocument): InternalDocumentPayload {
  return {
    kind: doc.kind,
    title: doc.title,
    document_date: doc.document_date,
    entry_date: doc.entry_date,
    partner_id: doc.partner_id,
    partner_name: doc.partner_name,
    note: doc.note,
    lines: doc.lines.map(l => {
      const dims: DimensionMap = {}
      if (!Array.isArray(l.dimensions)) {
        for (const [type, value] of Object.entries(l.dimensions ?? {})) dims[Number(type)] = Number(value)
      }
      return { account_code: l.account_code, side: l.side, amount: Number(l.amount), dimensions: dims }
    }),
    document_links: [],
  }
}

export function buildAskForm(input: AiAskInput): FormData {
  const fd = new FormData()
  fd.append('question', input.question)
  if (input.model) fd.append('model', input.model)
  if (input.context !== undefined) fd.append('context', JSON.stringify(input.context))
  if (input.requestId) fd.append('request_id', input.requestId)
  if (input.conversationId) fd.append('conversation_id', String(input.conversationId))
  else fd.append('history', JSON.stringify(input.history.slice(-10)))
  for (const f of input.files) fd.append('files[]', f, f.name)
  for (const id of input.documentIds) fd.append('document_ids[]', String(id))
  fd.append('include_chart', input.includeChart ? '1' : '0')
  return fd
}

export const aiAssistantApi = {
  status: (model?: string) => api.get<AiAssistantStatus>('/accounting/ai-assistant/status', { params: model ? { model } : undefined }).then(r => r.data),

  ask: (input: AiAskInput, signal?: AbortSignal) =>
    api.post<AiAskResponse>('/accounting/ai-assistant/ask', buildAskForm(input), {
      headers: { 'Content-Type': 'multipart/form-data' },
      signal,
    }).then(r => r.data),

  progress: (id: string, signal?: AbortSignal) =>
    api.get<AiProgress>(`/accounting/ai-assistant/progress/${id}`, { signal }).then(r => r.data),
  manual: (q: string, signal?: AbortSignal) =>
    api.get<{ items: AiManualSearchHit[] }>('/accounting/ai-assistant/manual', { params: { q }, signal }).then(r => r.data.items ?? []),

  conversations: () =>
    api.get<{ items: AiConversationSummary[] }>('/accounting/ai-assistant/conversations').then(r => r.data.items ?? []),
  conversation: (id: number) =>
    api.get<AiConversation>(`/accounting/ai-assistant/conversations/${id}`).then(r => r.data),
  deleteConversation: (id: number) =>
    api.delete<{ deleted: boolean }>(`/accounting/ai-assistant/conversations/${id}`).then(r => r.data),
  markApplied: (messageId: number, kind: AiAppliedKind, index: number, targetId: number) =>
    api.post<{ applied: AiApplied }>(`/accounting/ai-assistant/messages/${messageId}/applied`, { kind, index, target_id: targetId })
      .then(r => r.data.applied),

  documentSummary: (id: number, length: 'short' | 'long') =>
    api.post<AiDocumentSummary>(`/documents/${id}/ai/summary`, { length }).then(r => r.data),

  documentAnalysis: (id: number, detail: 'short' | 'long', accounting: boolean) =>
    api.post<{ analysis: AiDocumentAnalysis }>(`/documents/${id}/ai/analysis`, { detail, accounting })
      .then(r => r.data.analysis),
}

/** Zpráva chyby z Json::error (`error.message`), jinak záložní text. */
export function aiErrorMessage(e: unknown, fallback: string): string {
  const msg = (e as { response?: { data?: { error?: { message?: unknown } } } })?.response?.data?.error?.message
  return typeof msg === 'string' && msg.trim() !== '' ? msg : fallback
}
