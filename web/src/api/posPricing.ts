import { api } from './client'
import { normalizePosReceipt, type PosReceipt, type PosReceiptRequest } from './pos'

export interface PosPriceLevel {
  id: number
  code: string
  name: string
  campaign_name?: string | null
  campaign_from?: string | null
  campaign_to?: string | null
}

export interface PosPricingLineInput {
  key: string
  stock_item_id: number
  quantity: string
}

export interface PosPricingLine extends PosPricingLineInput {
  description: string
  unit: string
  unit_price: string
  list_unit_price: string | null
  vat_rate: string
  price_source: string
}

export interface PosPriceQuote {
  token: string
  expires_at: string
  price_level_id: number
  price_level_name: string
  campaign_name?: string | null
  client_id: number | null
  items: PosPricingLine[]
}

export interface PosPriceApproval {
  channel: 'cash' | 'card_terminal'
  consumer_sale?: boolean
  amount: string
  approved_at: string
  expires_at: string
  server_at: string
}

const scope = (company: number) => ({ 'X-Supplier-Id': String(company) })

export const posPricingApi = {
  levels: (company: number, signal?: AbortSignal) =>
    api.get<PosPriceLevel[]>('/stock/pos-pricing/levels', { headers: scope(company), signal }).then(response => response.data),
  quote: (company: number, level: number, lines: PosPricingLineInput[], buyer: number | undefined, signal: AbortSignal) =>
    api.post<PosPriceQuote>('/stock/pos-pricing/quotes', { price_level_id: level, client_id: buyer, items: lines },
      { headers: scope(company), signal }).then(response => response.data),
  authorize: (company: number, quote: string, method: 'cash' | 'card_terminal', device?: number, register?: number, consumerSale?: true) =>
    api.post<PosPriceApproval>(`/stock/pos-pricing/quotes/${quote}/authorize`, {
      channel: method, device_id: device, cash_register_id: register,
      ...(consumerSale ? { consumer_sale: true } : {}),
    }, { headers: scope(company) }).then(response => response.data),
  complete: (company: number, quote: string, body: PosReceiptRequest) =>
    api.post<PosReceipt>(`/pos/pricing/quotes/${quote}/complete`, {
      received_at: body.received_at,
      received_amount: body.received_amount,
      staff_cash_tip: body.staff_cash_tip,
      resume_receipt_id: body.resume_receipt_id,
    }, { headers: scope(company) }).then(response => normalizePosReceipt(response.data)),
}
