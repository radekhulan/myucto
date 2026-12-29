import { api } from './client'
import type { EetCapabilities, EetPaymentEvent, EetRecordStatus } from './eet'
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
  client_id?: number
  consumer_sale?: true
  device_id?: number
  cash_register_id?: number
  received_amount?: string
  staff_cash_tip?: string
  payment_received?: true
  confirmed_amount?: string
  received_at?: string
  deferred_cash?: true
  offline_cash_token?: string
  stock_warehouse_token?: string
  payment_parts?: { cash: string, card_terminal: string }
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
  invoice: { id: number; number: string; pdf_url: string; is_simplified?: boolean; is_consumer_sale?: boolean } | null
  document_issue?: { code: string; message: string }
  payment: {
    amount: string
    change_amount: string | null
    staff_cash_tip?: string
    parts?: Array<{ channel: 'cash' | 'card_terminal', amount: string, eet_status: string }>
    intent: { public_id: string; status: string; bank_credit_found?: boolean; qr?: { image_data_uri?: string | null } | null } | null
  }
  states: { money: string; document: string; eet: string }
  warnings?: Array<{ message: string }>
  public_receipt_url: string | null
}

export type PosReturnChannel = 'cash' | 'card_terminal' | 'bank_transfer'

export interface PosReceiptHistoryItem {
  receipt_id: number
  invoice_id: number | null
  number: string | null
  created_at: string
  channel: PosChannel
  amount: string
  status: string
  returned_amount: string
  staff_cash_tip?: string | null
  split_payment?: boolean
}

export type PosTerminalReversalState = 'available' | 'pending' | 'confirmed' | 'rejected' | 'review' | 'blocked'

export interface PosReceiptReturn {
  invoice_id: number
  number: string | null
  status: string
  amount: string
  channel: PosReturnChannel
  cash_register_id?: number | null
  cash_document_id?: number | null
  terminal_reversal?: PosTerminalReversalState | null
  eet_status?: EetRecordStatus | null
  eet_amount?: string | null
  eet_missing?: boolean
}

export interface PosReturnHistoryItem extends PosReceiptReturn {
  receipt_id: number
  receipt_number: string | null
  receipt_date: string
}

export interface PosReceiptReturnItem {
  id: number
  description: string
  unit: string | null
  quantity: string
  available_quantity: string
  unit_price: string
}

export interface PosReceiptReturnDetail {
  receipt_id: number
  invoice_id: number | null
  thermal_printable: boolean
  number: string | null
  channel: PosChannel
  amount: string
  staff_cash_tip?: string | null
  split_payment?: boolean
  items: PosReceiptReturnItem[]
  returns: PosReceiptReturn[]
  allow_return: boolean
  cash_available: boolean
  requires_eet_device: boolean
  may_correct_eet: boolean
}

export interface PosReceiptReturnRequest {
  items: Array<{ id: number; quantity: string }>
  channel: PosReturnChannel
  cash_register_id?: number
  device_id?: number
}

export interface PosCatalogCategory {
  id: string
  name: string
}

export interface PosCatalogFilters {
  q?: string
  category?: string
  ids?: string
}

const scope = (supplierId: number, key?: string) => ({
  'X-Supplier-Id': String(supplierId),
  ...(key ? { 'Idempotency-Key': key } : {}),
})

export function normalizePosReceipt(data: PosReceipt): PosReceipt {
  return {
    receipt_id: data.receipt_id,
    invoice: data.invoice && {
      id: data.invoice.id, number: data.invoice.number, pdf_url: data.invoice.pdf_url,
      is_simplified: data.invoice.is_simplified, is_consumer_sale: data.invoice.is_consumer_sale,
    },
    payment: {
      amount: data.payment.amount,
      change_amount: data.payment.change_amount,
      staff_cash_tip: data.payment.staff_cash_tip,
      parts: data.payment.parts,
      intent: data.payment.intent ? {
        status: data.payment.intent.status,
        public_id: data.payment.intent.public_id,
        bank_credit_found: data.payment.intent.bank_credit_found,
        qr: { image_data_uri: data.payment.intent.qr?.image_data_uri },
      } : null,
    },
    states: data.states,
    document_issue: data.document_issue,
    warnings: data.warnings?.map(warning => ({ message: warning.message })),
    public_receipt_url: data.public_receipt_url,
  }
}

export const posApi = {
  receiptHistory: (id: number, params: { q?: string; device_id?: number }, signal?: AbortSignal) =>
    api.get<{ items: PosReceiptHistoryItem[] }>('/pos/receipts', { headers: scope(id), params, signal }).then(r => r.data.items),
  returnHistory: (id: number, params: { return_view: 'open' | 'paid'; q?: string; device_id?: number; before_receipt?: number; before_credit?: number }, signal?: AbortSignal) =>
    api.get<{ items: PosReturnHistoryItem[]; has_more: boolean }>('/pos/receipts', { headers: scope(id), params, signal }).then(r => r.data),
  returnDetail: (id: number, receiptId: number, signal?: AbortSignal) =>
    api.get<PosReceiptReturnDetail>(`/pos/receipts/${receiptId}/returns`, { headers: scope(id), signal }).then(r => r.data),
  prepareReturn: (id: number, receiptId: number, body: PosReceiptReturnRequest, key: string) =>
    api.post<PosReceiptReturn>(`/pos/receipts/${receiptId}/returns`, body, { headers: scope(id, key) }).then(r => r.data),
  completeReturn: (id: number, receiptId: number, invoiceId: number, deviceId?: number, terminalAction?: 'start' | 'verify') =>
    api.post<PosReceiptReturn>(`/pos/receipts/${receiptId}/returns/${invoiceId}/complete`,
      { device_id: deviceId, terminal_action: terminalAction }, { headers: scope(id) }).then(r => r.data),
  capabilities: (id: number) => api.get<PosCapabilities>('/eet/capabilities', { headers: scope(id) }).then(r => r.data),
  registers: (id: number) => api.get<CashRegister[]>('/accounting/cash-registers', { headers: scope(id) }).then(r => r.data),
  vatRates: (id: number) => api.get<VatRate[]>('/codebooks/vat-rates', { headers: scope(id), params: { country: 'CZ' } }).then(r => r.data),
  priceList: (id: number, params: PosCatalogFilters, signal?: AbortSignal) =>
    api.get<PriceListResponse>('/price-list-items/pos-picker', { headers: scope(id), params, signal }).then(r => r.data.data),
  priceListCategories: (id: number) =>
    api.get<PosCatalogCategory[]>('/price-list-items/pos-categories', { headers: scope(id) }).then(r => r.data),
  scanPriceList: (id: number, code: string) => api.get<PriceListResponse>('/price-list-items', {
    headers: scope(id), params: { code, currency: 'CZK', per_page: 2 },
  }).then(r => r.data.data),
  stock: (id: number, params: PosCatalogFilters, signal?: AbortSignal) =>
    api.get<StockItemSearchResult[]>('/stock/items/pos-picker', { headers: scope(id), params, signal }).then(r => r.data),
  stockCategories: (id: number) =>
    api.get<PosCatalogCategory[]>('/stock/items/pos-categories', { headers: scope(id) }).then(r => r.data),
  scan: (id: number, code: string, warehouseId?: number) => api.get<StockItemSearchResult[]>('/stock/items/scan', {
    headers: scope(id), params: { code, pos_weighted: 1, warehouse_id: warehouseId },
  }).then(r => r.data),
  receipt: (id: number, body: PosReceiptRequest, key: string) =>
    api.post<PosReceipt>('/mobile/receipts', body, { headers: scope(id, key) }).then(({ data }) => normalizePosReceipt(data)),
  confirmQr: (id: number, publicId: string, key: string) =>
    api.post<EetPaymentEvent>(`/eet/payment-intents/${encodeURIComponent(publicId)}/confirm`, {}, { headers: scope(id, key) }).then(r => r.data),
  cancelQr: (id: number, receiptId: number, key: string) =>
    api.post(`/mobile/receipts/${receiptId}/cancel`, {}, { headers: scope(id, key) }),
}
