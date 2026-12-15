import { api } from './client'

export interface GuestProduct {
  id: number
  name: string
  unit: string
  unit_price: string
}

export interface GuestMenu {
  table: { label: string, zone: string }
  products: GuestProduct[]
  catalog_version: string
}

export type GuestOrderState = 'pending' | 'accepted' | 'dismissed'

interface GuestOrder {
  id: number
  table_id: number
  reference: string
  status: GuestOrderState
  items: Array<Omit<GuestProduct, 'id'> & { quantity: number }>
  total_amount: string
  created_at: string
  gastro_order_id: number | null
}

type Source = 'stock' | 'price_list'
interface GuestLink { id: number, expires_at: string }
interface GuestInbox { link: GuestLink | null, pending: GuestOrder[], table: { id: number, label: string, zone: string } }

const scope = (supplierId: number) => ({ 'X-Supplier-Id': String(supplierId) })
const tableUrl = (tableId: number) => `/pos/gastro/tables/${tableId}/guest-orders`

export const posGuestOrders = {
  status: (supplierId: number, tableId: number) =>
    api.get<GuestInbox>(tableUrl(tableId), { headers: scope(supplierId) }).then(response => response.data),
  catalog: (supplierId: number, q: string) =>
    api.get<{ source: Source, products: GuestProduct[] }>('/pos/gastro/guest-catalog', { headers: scope(supplierId), params: { q } })
      .then(response => response.data),
  issue: (supplierId: number, tableId: number, source: Source, itemIds: number[]) =>
    api.post<GuestLink & { url: string, qr_data_uri: string }>(tableUrl(tableId), { source, item_ids: itemIds }, { headers: scope(supplierId) })
      .then(response => response.data),
  revoke: (supplierId: number, tableId: number) =>
    api.delete<GuestInbox>(tableUrl(tableId), { headers: scope(supplierId) }).then(response => response.data),
  review: (supplierId: number, id: number, decision: 'accept' | 'dismiss') =>
    api.post<GuestOrder>(`/pos/gastro/guest-orders/${id}/${decision}`, {}, { headers: scope(supplierId) }).then(response => response.data),
}

export class GuestOrderError extends Error {
  constructor(public readonly status: number, public readonly code: string, message: string) {
    super(message)
  }
}

async function guestFetch<T>(token: string, path: 'menu' | 'submit', body?: object): Promise<T> {
  const response = await fetch(`/api/public/pos-order/${path}`, {
    method: body === undefined ? 'GET' : 'POST',
    headers: {
      Accept: 'application/json',
      'X-Pos-Guest-Link': token,
      ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
    },
    body: body === undefined ? undefined : JSON.stringify(body),
    cache: 'no-store',
    credentials: 'omit',
    referrerPolicy: 'no-referrer',
    redirect: 'error',
  })
  const json = await response.json()
  if (!response.ok) {
    throw new GuestOrderError(response.status, json.error?.code ?? '', json.error?.message ?? '')
  }
  return json as T
}

export function fetchGuestMenu(token: string): Promise<GuestMenu> {
  return guestFetch(token, 'menu')
}

export function submitGuestOrder(token: string, requestId: string, version: string, items: Array<{ id: number, quantity: number }>) {
  return guestFetch<{ status: GuestOrderState, reference: string }>(token, 'submit', {
    request_id: requestId, catalog_version: version, items,
  })
}
