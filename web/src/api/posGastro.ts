import { api } from './client'
import { normalizePosReceipt, type PosReceipt, type PosReceiptRequest } from './pos'

export interface GastroTable {
  id: number
  zone: string
  label: string
  order_id: number | null
  order_status: 'open' | 'ready' | null
  order_version: number | null
  item_count: number
  guest_pending_count: number
}

export const gastroCourses = ['starter', 'soup', 'main', 'dessert', 'drinks'] as const
export const gastroModifiers = ['no_onion', 'no_sauce', 'sauce_on_side', 'no_side', 'no_ice'] as const
export type GastroCourse = typeof gastroCourses[number]
export type GastroModifier = typeof gastroModifiers[number]
export type GastroCourseScope = GastroCourse | 'unassigned'
export interface GastroKitchenInstructions {
  course?: GastroCourse
  modifiers?: GastroModifier[]
}

export interface GastroOrderLine extends GastroKitchenInstructions {
  id: string
  description: string
  unit: string
  quantity: string
  unit_price: string
  vat_rate: string
  stock_item_id: number | null
  kitchen_note: string
  sent_quantity: string
}

export type GastroDraftLine = Omit<GastroOrderLine, 'sent_quantity'>
export type GastroMode = 'here' | 'takeaway'

export interface GastroOrder {
  id: number
  table_id: number
  version: number
  status: 'open' | 'ready' | 'paid' | 'cancelled' | 'merged'
  order_mode: GastroMode
  items: GastroOrderLine[]
  updated_at: string
}

export interface GastroClaim {
  orderId: number
  version: number
  claimKey: string
  itemIds?: string[]
}

export interface GastroTicket {
  id: number
  order_id: number
  order_mode: GastroMode
  zone: string
  label: string
  sent_at: string
  items: Array<GastroKitchenInstructions & { description: string, quantity: string, unit: string, note: string }>
}

export interface GastroPickupBoard {
  waiting: number[]
  ready: number[]
}

const headers = (supplierId: number) => ({ 'X-Supplier-Id': String(supplierId) })
const root = '/pos/gastro'

const paymentRoute = (claim: GastroClaim, action: string) => root + '/orders/' + claim.orderId + '/payment/' + action
const claimBody = (claim: GastroClaim) => ({ version: claim.version, claim_key: claim.claimKey })

export const posGastroApi = {
  async tables(company: number, signal?: AbortSignal) {
    return (await api.get<{ tables: GastroTable[] }>(root, { headers: headers(company), signal })).data.tables
  },
  async addTable(company: number, zone: string, label: string) {
    return (await api.post<GastroTable>(root + '/tables', { zone, label }, { headers: headers(company) })).data
  },
  async open(company: number, table: number) {
    return (await api.post<GastroOrder>(root + '/tables/' + table + '/order', {}, { headers: headers(company) })).data
  },
  async order(company: number, order: number, signal?: AbortSignal) {
    return (await api.get<GastroOrder>(root + '/orders/' + order, { headers: headers(company), signal })).data
  },
  async append(company: number, order: GastroOrder, items: GastroDraftLine[]) {
    return (await api.post<GastroOrder>(root + '/orders/' + order.id + '/items', { version: order.version, items },
      { headers: headers(company) })).data
  },
  async edit(company: number, order: GastroOrder, data: { order_mode: GastroMode } | { item_id: string, quantity: string, kitchen_note: string, course?: GastroCourse | null, modifiers?: GastroModifier[] }) {
    return (await api.put<GastroOrder>(root + '/orders/' + order.id, { version: order.version, ...data },
      { headers: headers(company) })).data
  },
  async command(company: number, order: GastroOrder, command: 'send' | 'ready' | 'reopen' | 'cancel' | 'move' | 'merge',
    options: { target_table_id?: number, target_order_id?: number, target_version?: number, course?: GastroCourseScope } = {}) {
    return (await api.post<GastroOrder>(root + '/orders/' + order.id + '/' + command, { version: order.version, ...options },
      { headers: headers(company) })).data
  },
  async split(company: number, order: GastroOrder, table: number, items: string[]) {
    return (await api.post<{ source: GastroOrder, target: GastroOrder }>(root + '/orders/' + order.id + '/split',
      { version: order.version, target_table_id: table, item_ids: items }, { headers: headers(company) })).data
  },
  async reserve(company: number, claim: GastroClaim) {
    return (await api.post<GastroOrder>(paymentRoute(claim, 'reserve'),
      { ...claimBody(claim), ...(claim.itemIds ? { item_ids: claim.itemIds } : {}) }, { headers: headers(company) })).data
  },
  async release(company: number, claim: GastroClaim) {
    await api.post(paymentRoute(claim, 'release'), claimBody(claim), { headers: headers(company) })
  },
  async settle(company: number, claim: GastroClaim, receipt: PosReceiptRequest) {
    const { channel, device_id, cash_register_id, received_amount, staff_cash_tip, payment_received, confirmed_amount, received_at, payment_parts } = receipt
    const payment = { channel, device_id, cash_register_id, received_amount, staff_cash_tip, payment_received, confirmed_amount, received_at, payment_parts }
    return normalizePosReceipt((await api.post<PosReceipt>(paymentRoute(claim, 'settle'), { ...claimBody(claim), payment },
      { headers: headers(company) })).data)
  },
  async recover(company: number, claim: GastroClaim) {
    return normalizePosReceipt((await api.post<PosReceipt>(paymentRoute(claim, 'recover'), claimBody(claim),
      { headers: headers(company) })).data)
  },
  async kitchen(company: number, signal?: AbortSignal) {
    return (await api.get<{ tickets: GastroTicket[] }>(root + '/kitchen', { headers: headers(company), signal })).data.tickets
  },
  async pickup(company: number, signal?: AbortSignal) {
    return (await api.get<GastroPickupBoard>(root + '/kitchen/pickup', { headers: headers(company), signal })).data
  },
  async kitchenReady(company: number, ticket: number) {
    return (await api.post<{ id: number, status: 'ready' }>(root + '/kitchen/' + ticket + '/ready', {},
      { headers: headers(company) })).data
  },
}
