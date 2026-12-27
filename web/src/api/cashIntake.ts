import { api } from './client'

export interface CashIntakeSettings {
  mode: 'invoice' | 'receipt' | 'auto'
  cash_register_id: number | null
  settle_invoices: boolean
  suggest_accounts: boolean
  suggest_dimensions: boolean
  auto_issue: boolean
}

export type CashIntakeAction = 'receipt' | 'settle' | 'keep'
export interface CashIntakeRequest {
  invoice_id: number
  action: CashIntakeAction | 'suggest'
  cash_register_id?: number
  date?: string
  expense_account_code?: string | null
  dimensions?: Record<number, number>
  from_cash?: boolean
  issue: boolean
}
export interface CashIntakePreview {
  invoice_id: number
  number: string
  vendor: string
  amount: number
  total_czk: number
  currency: string
  date: string
  issue_date: string
  kind: 'cash_receipt' | 'cash_invoice' | 'card' | 'bank' | 'employee' | 'refund' | 'unknown'
  duplicate: boolean
  reason: string | null
  expense_account_code: string | null
  dimensions: Record<number, number>
  has_original: boolean
  action: CashIntakeAction
  cash_register_id: number | null
  token: string
  blocked: string | null
  status: string
  auto_ready: boolean
}
export interface CashIntakeResult {
  status: 'draft' | 'issued' | 'approval' | 'kept' | 'already_done'
  cash_document_id: number | null
}

const path = '/purchase-invoices/cash-intake'
export const cashIntakeApi = {
  settings: () => api.get<CashIntakeSettings>(path + '/settings').then(r => r.data),
  save: (settings: CashIntakeSettings) => api.put<CashIntakeSettings>(path + '/settings', settings).then(r => r.data),
  preview: (request: CashIntakeRequest) => api.post<CashIntakePreview>(path + '/preview', request).then(r => r.data),
  process: (request: CashIntakeRequest & { token: string; automatic?: boolean }) =>
    api.post<CashIntakeResult>(path + '/process', request).then(r => r.data),
}
