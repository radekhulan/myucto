import { api } from '@/api/client'

const endpoint = '/document-messages'

const contextKinds = ['document', 'purchase_invoice', 'incoming_document', 'document_request', 'bank_transaction'] as const
export type CompanyMessageContextKind = typeof contextKinds[number]

export interface CompanyMessageContextRef {
  kind: CompanyMessageContextKind
  target_id: number
  statement_id?: number
}

export function messageContextFromQuery(kind: unknown, id: unknown): CompanyMessageContextRef | null {
  const targetId = typeof id === 'string' && /^[1-9]\d*$/.test(id) ? Number(id) : 0
  if (typeof kind !== 'string' || !(contextKinds as readonly string[]).includes(kind)
    || !Number.isSafeInteger(targetId) || targetId <= 0) return null
  return { kind: kind as CompanyMessageContextKind, target_id: targetId }
}

export const companyMessageContextApi = {
  async find(kind: CompanyMessageContextKind, id: number) {
    return (await api.get<{ topic_id: number | null; is_archived?: boolean }>(`${endpoint}/context/${kind}/${id}`)).data
  },
  async get(topicId: number) {
    return (await api.get<{ context: CompanyMessageContextRef | null }>(`${endpoint}/${topicId}/context`)).data.context
  },
  async intake(topicId: number, messageId: number) {
    return (await api.post<{ submission_id: number; duplicate: boolean }>(
      `${endpoint}/${topicId}/attachments/${messageId}/intake`,
    )).data
  },
}
