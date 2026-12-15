import { api } from './client'
import type { PosReceipt, PosReceiptRequest } from './pos'

export type PosTerminalStatus = 'starting' | 'unknown' | 'pending' | 'paid' | 'cancelled' | 'completed'

export interface PosTerminalAttempt {
  key: string
  status: PosTerminalStatus
  amount_cents: number
  transaction_id: string | null
  requires_payment_time?: boolean
  receipt?: PosReceipt
}

function headers(supplierId: number, key?: string) {
  return { 'X-Supplier-Id': String(supplierId), ...(key ? { 'Idempotency-Key': key } : {}) }
}

export const posTerminalApi = {
  available: (id: number, deviceId: number, signal?: AbortSignal) =>
    api.get<{ available: boolean }>('/pos/terminal', { headers: headers(id), params: { device_id: deviceId }, signal })
      .then(response => response.data.available),
  start: (id: number, body: PosReceiptRequest, key: string) =>
    api.post<PosTerminalAttempt>('/pos/terminal/attempts', body, { headers: headers(id, key) }).then(response => response.data),
  sync: (id: number, key: string, transactionId?: string, receivedAt?: string) =>
    api.post<PosTerminalAttempt>(`/pos/terminal/attempts/${encodeURIComponent(key)}/sync`,
      { transaction_id: transactionId, received_at: receivedAt }, { headers: headers(id) }).then(response => response.data),
}
