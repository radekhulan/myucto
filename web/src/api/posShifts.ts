import { api } from './client'

export interface PosShift {
  id: number
  status: 'open' | 'closed'
  device_id: number | null
  cash_register_id: number
  opened_at: string
  opened_by: number
  closed_at: string | null
  closed_by: number | null
  opening_amount: string
  incoming_amount: string
  outgoing_amount: string
  expected_amount: string
  counted_amount: string | null
  difference_amount: string | null
  late_movement_count?: number
  late_net_amount?: string
  note: string | null
}

export interface PosShiftState {
  active: PosShift | null
  latest_closed: PosShift | null
  can_open: boolean
  can_move: boolean
  can_close: boolean
}

export interface PosShiftScope {
  supplierId: number
  registerId: number
  deviceId?: number
}

const headers = (supplierId: number, key?: string) => ({
  'X-Supplier-Id': String(supplierId),
  ...(key ? { 'Idempotency-Key': key } : {}),
})

const station = (target: PosShiftScope) => ({ cash_register_id: target.registerId, device_id: target.deviceId })

export const posShiftsApi = {
  status: (scope: PosShiftScope, signal?: AbortSignal) =>
    api.get<PosShiftState>('/pos/shifts', { headers: headers(scope.supplierId), params: station(scope), signal }).then(r => r.data),
  open: (scope: PosShiftScope, amount: string, key: string) =>
    api.post('/pos/shifts/open', { ...station(scope), opening_amount: amount }, { headers: headers(scope.supplierId, key) }),
  move: (scope: PosShiftScope, id: number, movement: { direction: 'in' | 'out', amount: string, note: string }, key: string) =>
    api.post(`/pos/shifts/${id}/movements`, movement, { headers: headers(scope.supplierId, key) }),
  close: (scope: PosShiftScope, id: number, body: { counted_amount: string, expected_amount: string, note: string }) =>
    api.post(`/pos/shifts/${id}/close`, body, { headers: headers(scope.supplierId) }),
}
