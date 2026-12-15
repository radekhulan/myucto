import { api } from './client'
import type { EetCapabilities, EetPaymentEvent } from './eet'
import type { CashRegister } from './cash'
import type { PriceListResponse } from './priceList'
import type { StockItemSearchResult } from './stock'
import type { VatRate } from './codebooks'

export type PosChannel = 'cash' | 'card_terminal' | 'qr_in_person' | 'stored_value'

export type PosCapabilities = EetCapabilities & {
  mobile_receipt_channels: PosChannel[]
  mobile_receipt_cancel: boolean
}

export interface PosReceiptRequest {
  channel: PosChannel
  device_id?: number
  cash_register_id?: number
  received_amount?: string
  payment_received?: true
  confirmed_amount?: string
  received_at?: string
  resume_receipt_id?: number
  items: Array<{
    stock_item_id?: number
    description: string
    unit: string
    quantity: string
    unit_price: string
    vat_rate: number
    prices_include_vat: true
  }>
}

export interface PosReceipt {
  receipt_id: number
  invoice: { id: number; number: string; pdf_url: string } | null
  document_issue?: { code: string; message: string }
  payment: {
    amount: string
    change_amount: string | null
    intent: { public_id: string; status: string; qr?: { image_data_uri?: string | null } | null } | null
  }
  states: { money: string; document: string; eet: string }
  warnings?: Array<{ message: string }>
  public_receipt_url: string | null
}

const scope = (supplierId: number, key?: string) => ({
  'X-Supplier-Id': String(supplierId),
  ...(key ? { 'Idempotency-Key': key } : {}),
})

export const posApi = {
  capabilities: (id: number) => api.get<PosCapabilities>('/eet/capabilities', { headers: scope(id) }).then(r => r.data),
  registers: (id: number) => api.get<CashRegister[]>('/accounting/cash-registers', { headers: scope(id) }).then(r => r.data),
  vatRates: (id: number) => api.get<VatRate[]>('/codebooks/vat-rates', { headers: scope(id), params: { country: 'CZ' } }).then(r => r.data),
  priceList: (id: number, q: string) => api.get<PriceListResponse>('/price-list-items', {
    headers: scope(id), params: { q, currency: 'CZK', per_page: 48 },
  }).then(r => r.data.data),
  stock: (id: number, q: string) => api.get<StockItemSearchResult[]>('/stock/items/search', {
    headers: scope(id), params: { q, limit: 48 },
  }).then(r => r.data),
  scan: (id: number, code: string) => api.get<StockItemSearchResult[]>('/stock/items/scan', {
    headers: scope(id), params: { code },
  }).then(r => r.data),
  receipt: (id: number, body: PosReceiptRequest, key: string) =>
    api.post<PosReceipt>('/mobile/receipts', body, { headers: scope(id, key) }).then(({ data }) => ({
      receipt_id: data.receipt_id,
      invoice: data.invoice && { id: data.invoice.id, number: data.invoice.number, pdf_url: data.invoice.pdf_url },
      payment: {
        amount: data.payment.amount,
        change_amount: data.payment.change_amount,
        intent: data.payment.intent ? {
          status: data.payment.intent.status,
          public_id: data.payment.intent.public_id,
          qr: { image_data_uri: data.payment.intent.qr?.image_data_uri },
        } : null,
      },
      states: data.states,
      document_issue: data.document_issue,
      warnings: data.warnings?.map(warning => ({ message: warning.message })),
      public_receipt_url: data.public_receipt_url,
    })),
  confirmQr: (id: number, publicId: string, key: string) =>
    api.post<EetPaymentEvent>(`/eet/payment-intents/${encodeURIComponent(publicId)}/confirm`, {}, { headers: scope(id, key) }).then(r => r.data),
  cancelQr: (id: number, receiptId: number, key: string) =>
    api.post(`/mobile/receipts/${receiptId}/cancel`, {}, { headers: scope(id, key) }),
}
