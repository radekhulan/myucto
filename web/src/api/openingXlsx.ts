import { api } from './client'
import { invalidateSharedAccounts } from './accountsShared'
import type { OpeningBalanceRow } from './activation'
import { downloadApiFile } from '@/utils/downloadFile'

export type OpeningXlsxKind = 'balance' | 'issued' | 'purchase'

export interface OpeningXlsxIssue {
  row: number
  code: string
  value?: string
}

export interface OpeningBalanceXlsxPreview {
  rows: OpeningBalanceRow[]
  errors: OpeningXlsxIssue[]
  totals: { debit: number; credit: number; balanced: boolean }
  file_hash: string
  missing_accounts: Array<{ account_code: string; parent_id: number; name: string }>
}

export interface OpeningItemsXlsxReport {
  rows: Array<{
    row: number
    number: string
    account: string
    currency: string
    total: number
    paid: number
    remaining: number
    partner_key: string
    partner_name: string
  }>
  errors: OpeningXlsxIssue[]
  partners: Record<string, {
    company_name?: string
    ic?: string
    street?: string
    zip?: string
    city?: string
    source?: 'existing' | 'ares' | 'file' | 'ares_not_found'
    add_role?: boolean
  }>
  coverage: Array<{ account: string; opening: number; documents: number; difference: number }>
  opening_date: string
  preview_hash: string
  documents?: Array<{ id: number; row: number; number: string }>
}

const endpoints: Record<OpeningXlsxKind, string> = {
  balance: '/settings/accounting-activation/opening/xlsx',
  issued: '/invoices/opening-items-xlsx',
  purchase: '/purchase-invoices/opening-items-xlsx',
}

function upload<T>(kind: OpeningXlsxKind, file: File, previewHash?: string): Promise<T> {
  const data = new FormData()
  data.append('file', file)
  if (previewHash) {
    data.append('mode', 'apply')
    data.append('preview_hash', previewHash)
  }
  return api.post<T>(endpoints[kind], data, { headers: { 'Content-Type': 'multipart/form-data' } }).then(r => r.data)
}

export const openingXlsxApi = {
  downloadTemplate: (kind: OpeningXlsxKind) => downloadApiFile(endpoints[kind] + '/template', 'pocatecni-stavy.xlsx'),
  balancePreview: (file: File) => upload<OpeningBalanceXlsxPreview>('balance', file),
  createAnalytic: (account: OpeningBalanceXlsxPreview['missing_accounts'][number]) =>
    api.post(endpoints.balance + '/analytic', account).then(() => { invalidateSharedAccounts() }),
  itemsPreview: (kind: 'issued' | 'purchase', file: File) => upload<OpeningItemsXlsxReport>(kind, file),
  apply: (kind: 'issued' | 'purchase', file: File, previewHash: string) => upload<OpeningItemsXlsxReport>(kind, file, previewHash),
}

export function downloadOpeningXlsxReport(report: OpeningBalanceXlsxPreview | OpeningItemsXlsxReport) {
  const url = URL.createObjectURL(new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' }))
  const link = document.createElement('a')
  link.href = url
  link.download = 'pocatecni-stavy-protokol.json'
  link.click()
  URL.revokeObjectURL(url)
}
