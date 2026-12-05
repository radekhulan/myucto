import { api } from '@/api/client'

const endpoint = '/document-messages'

const contextKinds = ['document', 'purchase_invoice', 'incoming_document', 'document_request', 'bank_transaction', 'sales_invoice'] as const
export type CompanyMessageContextKind = typeof contextKinds[number]

export interface CompanyMessageContextRef {
  kind: CompanyMessageContextKind
  target_id: number
  statement_id?: number
}

export interface CompanyMessageContext extends CompanyMessageContextRef {
  invoice?: {
    number: string | null
    vendor_number: string | null
    payment_vs: string | null
    vendor_name: string | null
    customer_name: string | null
    issue_date: string | null
    total: string
    currency: string
    has_original_pdf: boolean
  }
}

export function messageContextFromQuery(kind: unknown, id: unknown): CompanyMessageContextRef | null {
  const targetId = typeof id === 'string' && /^[1-9]\d*$/.test(id) ? Number(id) : 0
  if (typeof kind !== 'string' || !(contextKinds as readonly string[]).includes(kind)
    || !Number.isSafeInteger(targetId) || targetId <= 0) return null
  return { kind: kind as CompanyMessageContextKind, target_id: targetId }
}

export const companyMessageContextApi = {
  async find(kind: CompanyMessageContextKind, id: number) {
    return (await api.get<{ topic_id: number | null; is_archived?: boolean; context: CompanyMessageContext }>(`${endpoint}/context/${kind}/${id}`)).data
  },
  async get(topicId: number) {
    return (await api.get<{ context: CompanyMessageContext | null }>(`${endpoint}/${topicId}/context`)).data.context
  },
  async intake(topicId: number, messageId: number) {
    return (await api.post<{ submission_id: number; duplicate: boolean }>(
      `${endpoint}/${topicId}/attachments/${messageId}/intake`,
    )).data
  },
}
