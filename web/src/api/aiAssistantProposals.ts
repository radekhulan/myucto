import { api } from './client'
import type { ManualEntryPayload } from './accounting'

export type AiProposalKind = 'journal_entry' | 'internal_document' | 'other_item'
export type AiProposalMode = 'draft' | 'post'

export interface AiProposalReference {
  messageId: number
  index: number
  kind: AiProposalKind
}

export interface AiProposalStatus {
  proposal_id: string
  revision: string
  target_kind: AiProposalKind
  target_id: number | null
  mode: AiProposalMode | null
  source_blocked: boolean
  attachment_count: number
  pending_attachment_ids: number[]
  dimension_warnings: { message: string }[]
  posting_problem: string | null
  effect?: { lines: { account_code: string | null; side: 'debit' | 'credit'; amount: number | string; pair_no?: number }[] } | null
  replayed?: boolean
}

function path({ messageId, kind, index }: AiProposalReference) {
  return `/accounting/ai-assistant/messages/${messageId}/proposals/${kind}/${index}`
}

export const aiAssistantProposalsApi = {
  preview: (proposal: AiProposalReference) => api.get<AiProposalStatus>(path(proposal)).then(r => r.data),
  apply: (proposal: AiProposalReference, revision: string, mode: AiProposalMode, journal?: ManualEntryPayload) =>
    api.post<AiProposalStatus>(path(proposal), { revision, mode, ...(journal ? { journal } : {}) }).then(r => r.data),
}
