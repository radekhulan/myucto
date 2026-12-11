import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'

/** Sestava nevyúčtovaných záloh (vydané proformy, přijaté zálohy) k datu. Jen čte. */
export type AdvanceSide = 'issued' | 'received'
export type AdvanceState =
  | 'unpaid'
  | 'paid_without_tax_document'
  | 'paid_with_tax_document'
  | 'paid'
  | 'partially_drawn'
  | 'overdrawn'
export type AdvanceSort =
  | 'number' | 'partner' | 'issue_date' | 'due_date' | 'paid_on' | 'amount' | 'paid' | 'drawn' | 'remaining' | 'age'

export interface AdvanceDocRef {
  id: number
  number: string
}

export interface UnsettledAdvanceItem {
  id: number
  side: AdvanceSide
  number: string
  internal_number: string | null
  partner_id: number | null
  partner_name: string
  payment_vs: string | null
  issue_date: string
  due_date: string | null
  currency: string
  amount: number
  paid: number
  paid_on: string | null
  unpaid: number
  tax_documents: AdvanceDocRef[]
  finals: AdvanceDocRef[]
  drawn: number
  remaining: number
  remaining_base: number | null
  remaining_vat: number | null
  remaining_on_account: number
  remaining_czk: number | null
  age_days: number
  state: AdvanceState
}

export interface UnsettledAdvanceTotal {
  currency: string
  count: number
  amount: number
  paid: number
  unpaid: number
  drawn: number
  remaining: number
  remaining_base: number
  remaining_vat: number
  remaining_on_account: number
  remaining_czk: number
}

export interface UnsettledAdvanceReconciliation {
  account_code: '324' | '314'
  balance: number
  documents_total_czk: number
  difference: number
  matches: boolean
  fx_estimate: boolean
  missing_rate_count: number
}

export interface UnsettledAdvancesReport {
  side: AdvanceSide
  as_of: string
  accounting_mode: string
  vat_payer: boolean
  page: number
  per_page: number
  total: number
  items: UnsettledAdvanceItem[]
  totals: UnsettledAdvanceTotal[]
  reconciliation: UnsettledAdvanceReconciliation | null
}

export interface UnsettledAdvancesFilter {
  side: AdvanceSide
  as_of?: string
  partner_id?: number | null
  currency?: string
  min_age?: number | null
  include_unpaid?: boolean
  sort?: AdvanceSort
  dir?: 'asc' | 'desc'
  page?: number
  per_page?: number
}

export function unsettledAdvancesQuery(f: UnsettledAdvancesFilter): Record<string, string> {
  const q: Record<string, string> = { side: f.side }
  if (f.as_of) q.as_of = f.as_of
  if (f.partner_id) q.partner_id = String(f.partner_id)
  if (f.currency) q.currency = f.currency
  if (f.min_age !== null && f.min_age !== undefined && f.min_age > 0) q.min_age = String(f.min_age)
  if (f.include_unpaid) q.include_unpaid = '1'
  if (f.sort) q.sort = f.sort
  if (f.dir) q.dir = f.dir
  if (f.page) q.page = String(f.page)
  if (f.per_page) q.per_page = String(f.per_page)
  return q
}

export const unsettledAdvancesApi = {
  async get(f: UnsettledAdvancesFilter): Promise<UnsettledAdvancesReport> {
    const { data } = await api.get<UnsettledAdvancesReport>('/accounting/reports/unsettled-advances', { params: unsettledAdvancesQuery(f) })
    return data
  },
  async exportFile(f: UnsettledAdvancesFilter, format: 'csv' | 'xlsx'): Promise<void> {
    const { page: _page, per_page: _perPage, ...rest } = f
    const query = new URLSearchParams({ ...unsettledAdvancesQuery(rest), format })
    await downloadApiFile(`/accounting/reports/unsettled-advances/export?${query.toString()}`,
      `nevyuctovane-zalohy-${f.side === 'issued' ? 'vydane' : 'prijate'}.${format}`)
  },
}
