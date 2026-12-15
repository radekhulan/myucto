import { api } from './client'

export type PayoutRowStatus = 'matched' | 'duplicate' | 'unmatched' | 'currency_mismatch' | 'amount_mismatch'
  | 'pending_receipt' | 'unconfirmed' | 'refund' | 'fee' | 'other'

export interface PayoutAmounts {
  gross: number
  fee: number
  net: number
}

export interface ComgatePayoutPreview {
  payout_date: string
  currency: 'CZK' | 'EUR'
  variable_symbol: string
  totals: PayoutAmounts
  statement_total_verified: boolean
  matched_count: number
  rows: Array<PayoutAmounts & {
    row: number
    transaction_id: string | null
    merchant: string | null
    status: PayoutRowStatus
    invoice_id: number | null
    invoice_number: string | null
    device_name: string | null
    recorded_amount: number | null
  }>
}

export function previewComgatePayout(
  supplierId: number, deviceId: number | null, file: File, signal: AbortSignal,
): Promise<ComgatePayoutPreview> {
  const body = new FormData()
  body.append('file', file)
  return api.post<ComgatePayoutPreview>('/pos/comgate/payout-preview', body, {
    headers: { 'X-Supplier-Id': String(supplierId), 'Content-Type': 'multipart/form-data' },
    params: { device_id: deviceId },
    signal,
  }).then(response => response.data)
}
