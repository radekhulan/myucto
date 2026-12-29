import type { PosChannel, PosReceipt, PosReceiptRequest } from '@/api/pos'
import type { GastroClaim } from '@/api/posGastro'
import type { PosPriceApproval, PosPriceQuote } from '@/api/posPricing'
import type { InvoiceRoundingMode } from '@/api/invoices'
import type { PosTerminalStatus } from '@/api/posTerminal'

import { UNIT_PRICE_DECIMALS, roundUnitPrice, unitPriceText } from '@/utils/unitPrice'

export const receiptLimitCents = 1_000_000
export const maxLines = 200

export interface PosProduct {
  key: string
  description: string
  code: string
  unit: string
  unitCents: number
  preciseUnitPrice?: string
  listUnitPrice?: string
  vatRate: number
  stockId?: number
  stockIsStocked?: boolean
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
  terminal?: { status?: PosTerminalStatus, transactionId?: string, requiresPaymentTime?: boolean }
  gastroRecovery?: boolean
  priceQuoteToken?: string
}
export interface PosQueuedSale extends PendingSale {
  id: string
  queuedAt: string
  error?: string
}
export interface GastroCheckout extends GastroClaim {
  tableLabel: string
  loaded: boolean
}

export interface PosPricingState {
  quote: PosPriceQuote
  cart: string
  buyerLabel?: string
  approval?: PosPriceApproval & { observedAt: number }
}

export function priceCartKey(lines: PosLine[]): string {
  return JSON.stringify(lines.map(line => [line.key, line.stockId, line.quantity]))
}

export interface PosDesk {
  pricing?: PosPricingState
  gastro?: GastroCheckout
  lines: PosLine[]
  parked: Array<{ id: string; lines: PosLine[] }>
  pending: PendingSale | null
  recent: PosReceipt[]
  outbox?: PosQueuedSale[]
  deviceId?: number
  registerId?: number
  registerDeviceId?: number
}
export function emptyDesk(): PosDesk {
  return { lines: [], parked: [], pending: null, recent: [] }
}

export const posOutboxLimit = 50

export function consumerSaleChannel(channel: PosChannel): boolean {
  return channel === 'cash' || channel === 'card_terminal'
}

export function consumerSaleItems(lines: Pick<PosLine, 'description' | 'vatRate'>[]): boolean {
  return lines.length > 0 && lines.every(({ description, vatRate }) => {
    const name = description.trim().normalize().toLowerCase()
    return !!name && name !== 'volná položka' && name !== 'open-price item' && (vatRate === 12 || vatRate === 21)
  })
}

export function queueCashSale(desk: PosDesk, key: string, body: PosReceiptRequest): PosDesk | null {
  const outbox = desk.outbox ?? []
  if (desk.pending || desk.pricing || body.consumer_sale || !desk.lines.length || outbox.length >= posOutboxLimit
      || body.channel !== 'cash' || !body.cash_register_id || !body.device_id
      || body.payment_received !== true || !body.received_at || !body.deferred_cash) return null
  return { ...desk, lines: [], outbox: [...outbox, { id: key, key, body, queuedAt: body.received_at }] }
}

export function recordQueuedReceipt(desk: PosDesk, sale: PosQueuedSale, receipt: PosReceipt): PosDesk {
  const outbox = desk.outbox ?? []
  const current = outbox.find(entry => entry.id === sale.id)
  if (current?.key !== sale.key) return desk
  if (receipt.document_issue || !receipt.invoice || receipt.states.money !== 'settled') {
    return { ...desk, outbox: outbox.map(entry => entry.id === sale.id
      ? { ...sale, receipt, error: receipt.document_issue?.message }
      : entry) }
  }
  return {
    ...desk,
    outbox: outbox.filter(entry => entry.id !== sale.id),
    recent: [receipt, ...desk.recent.filter(item => item.receipt_id !== receipt.receipt_id)].slice(0, 20),
  }
}

export function lineCents(line: Pick<PosLine, 'unitCents' | 'preciseUnitPrice' | 'quantity'>): number {
  const quantityMilli = Math.round(line.quantity * 1000)
  if (line.preciseUnitPrice === undefined) return Math.round(line.unitCents * quantityMilli / 1000)
  const priceMillionths = Math.round(Number(line.preciseUnitPrice) * 10 ** UNIT_PRICE_DECIMALS)
  return Math.round(priceMillionths * quantityMilli / 10 ** (UNIT_PRICE_DECIMALS + 1))
}

export function unitPriceForSale(product: Pick<PosProduct, 'unitCents' | 'preciseUnitPrice'>): string {
  return product.preciseUnitPrice ?? (product.unitCents / 100).toFixed(2)
}

export function storeUnitPrice(grossPrice: number | string): Pick<PosProduct, 'unitCents' | 'preciseUnitPrice'> {
  const price = roundUnitPrice(Number(grossPrice))
  const unitCents = grossUnitCents(price, 0, true)
  return unitCents / 100 === price ? { unitCents } : { unitCents, preciseUnitPrice: String(unitPriceText(price)) }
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
      unit_price: unitPriceForSale(line),
      vat_rate: line.vatRate,
      prices_include_vat: true,
    })),
  }
}

/** Od 1. 1. 2027 patří podávání nealkoholických nápojů ve stravovací službě do 12 % (příloha č. 2 ZDPH, položka 56). */
export const cateringSoftDrinksReducedFrom = '2027-01-01'

/**
 * Nezávazné upozornění u účtu „na místě": po 1. 1. 2027 obsahuje položku v základní sazbě 21 %.
 * Alkoholické nápoje v ní zůstávají, sazba se proto nikdy nemění sama, jen se připomene kontrola
 * nealkoholických nápojů. S sebou je dodání zboží, tam stravovací služba není.
 */
export function cateringBasicRateHint(order: { order_mode: string, items: Array<{ vat_rate: string | number }> }, today: string): boolean {
  return order.order_mode === 'here'
    && today >= cateringSoftDrinksReducedFrom
    && order.items.some(item => Number(item.vat_rate) === 21)
}
