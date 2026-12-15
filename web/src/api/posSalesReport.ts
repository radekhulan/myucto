import { api } from './client'
import type { PosChannel } from './pos'
import type { StockFifoSummary } from './stock'

export type PosReportChannel = PosChannel | 'bank_transfer'

interface PosReportTotals {
  sales_count: number
  return_count: number
  sales_total: string
  returns_total: string
  net_total: string
}

interface PosReportStation {
  device_id: number | null
  device_name: string | null
  unit_id: number | null
  unit_name: string | null
}

export type PosReportItemChannel = PosReportChannel | 'split'

export interface PosReportFilters {
  from: string
  to: string
  device_id?: number
  unit_id?: number
  warehouse_id?: number
}

export interface PosSalesReportData {
  filters: { from: string, to: string, device_id: number | null, unit_id: number | null, warehouse_id?: number | null }
  totals: PosReportTotals
  channels: Array<PosReportTotals & { channel: PosReportChannel | null }>
  stations: Array<PosReportTotals & PosReportStation>
  items: Array<PosReportStation & {
    kind: 'sale' | 'return'
    receipt_id: number
    invoice_id: number
    number: string | null
    date: string
    channel: PosReportItemChannel | null
    amount: string
  }>
  pagination: { page: number, per_page: number, total: number, pages: number }
  lookups: {
    devices: Array<{ id: number, code: string, name: string, unit_id: number }>
    units: Array<{ id: number, name: string }>
    warehouses?: Array<{ id: number, name: string }>
  }
  can_read_margin: boolean
  can_preview_payout?: boolean
  margin: null | {
    state: 'complete' | 'partial' | 'unavailable'
    reason: 'fifo_disabled' | 'no_costs' | 'partial_costs' | null
    summary: StockFifoSummary | null
    nonstock_lines: number
  }
}

export function fetchPosSalesReport(
  supplierId: number,
  filters: PosReportFilters,
  page: number,
  includeMargin: boolean,
  signal: AbortSignal,
): Promise<PosSalesReportData> {
  return api.get<PosSalesReportData>('/pos/sales-report', {
    headers: { 'X-Supplier-Id': String(supplierId) },
    params: { ...filters, page, per_page: 25, include_margin: includeMargin ? 1 : undefined },
    signal,
  }).then(response => response.data)
}
