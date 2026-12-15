import type { PosChannel, PosReceipt, PosReceiptRequest } from '@/api/pos'
import type { InvoiceRoundingMode } from '@/api/invoices'

export const receiptLimitCents = 1_000_000
export const maxLines = 200

export interface PosProduct {
  key: string
  description: string
  code: string
  unit: string
  unitCents: number
  vatRate: number
  stockId?: number
}
export interface PosLine extends PosProduct {
  sourceKey: string
  quantity: number
}
export interface PendingSale {
  key: string
  body: PosReceiptRequest
  receipt?: PosReceipt
  qrOperation?: 'confirm' | 'cancel'
}
export interface PosDesk {
  lines: PosLine[]
  parked: Array<{ id: string; lines: PosLine[] }>
  pending: PendingSale | null
  recent: PosReceipt[]
  deviceId?: number
  registerId?: number
  registerDeviceId?: number
}
export function emptyDesk(): PosDesk {
  return { lines: [], parked: [], pending: null, recent: [] }
}

export function lineCents(line: Pick<PosLine, 'unitCents' | 'quantity'>): number {
  return Math.round(line.unitCents * Math.round(line.quantity * 1000) / 1000)
}

export function amountDue(subtotal: number, channel: PosChannel, rounding: InvoiceRoundingMode = 'auto'): number {
  const round = rounding === 'whole_czk_card'
    || rounding === 'whole_czk_advance'
    || (rounding === 'whole_czk' && channel !== 'card_terminal')
    || (rounding === 'auto' && channel === 'cash')
  return round ? Math.round(subtotal / 100) * 100 : subtotal
}

export function moneyInput(value: string): number | null {
  const normalized = value.trim().replace(',', '.')
  if (!/^\d{1,8}(?:\.\d{1,2})?$/.test(normalized)) return null
  const [whole, fraction = ''] = normalized.split('.')
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'))
}

export function grossUnitCents(value: number | string, vatRate: number, alreadyGross: boolean): number {
  return Math.round((Number(value) + Number.EPSILON) * (alreadyGross ? 100 : 100 + vatRate))
}

export function saleRequest(lines: PosLine[], options: {
  channel: PosChannel
  amount: number
  received: number | null
  deviceId?: number
  registerId?: number
  receivedAt: string
}): PosReceiptRequest {
  const { channel, amount, received, deviceId, registerId, receivedAt } = options
  return {
    channel,
    ...(deviceId ? { device_id: deviceId } : {}),
    ...(channel === 'cash' && registerId ? { cash_register_id: registerId } : {}),
    ...(channel === 'cash' && received !== null ? { received_amount: (received / 100).toFixed(2) } : {}),
    ...(channel !== 'qr_in_person' ? {
      payment_received: true,
      confirmed_amount: (amount / 100).toFixed(2),
      received_at: receivedAt,
    } : {}),
    items: lines.map(line => ({
      ...(line.stockId ? { stock_item_id: line.stockId } : {}),
      description: line.description,
      unit: line.unit,
      quantity: String(line.quantity),
      unit_price: (line.unitCents / 100).toFixed(2),
      vat_rate: line.vatRate,
      prices_include_vat: true,
    })),
  }
}
