import type { RouteLocationRaw } from 'vue-router'

export interface DocumentWorkRow {
  id: number
  number: string
  partner?: string | null
  date?: string | null
  amount?: string
  status?: string
  to?: RouteLocationRaw
}

export const documentWorkColumns = [
  { key: 'number', labelKey: 'common.document_work.number', required: true },
  { key: 'partner', labelKey: 'common.document_work.partner' },
  { key: 'date', labelKey: 'common.document_work.date' },
  { key: 'amount', labelKey: 'common.document_work.amount' },
  { key: 'status', labelKey: 'common.document_work.status' },
] as const
