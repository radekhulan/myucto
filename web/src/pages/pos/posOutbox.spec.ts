import { describe, expect, it } from 'vitest'
import type { PosReceipt } from '@/api/pos'
import { emptyDesk, queueCashSale, recordQueuedReceipt, saleRequest, type PosLine } from './posModel'

const line: PosLine = {
  sourceKey: 'coffee', key: 'one', description: 'Káva', code: '0001', unit: 'ks', unitCents: 5500, vatRate: 21, quantity: 1,
}
const body = {
  ...saleRequest([line], {
    channel: 'cash', amount: 5500, received: 10_000, deviceId: 2, registerId: 3, receivedAt: '2026-12-15T12:17:00Z',
  }),
  deferred_cash: true as const,
}
const paid: PosReceipt = {
  receipt_id: 15,
  invoice: { id: 33, number: '33', pdf_url: '/api/invoices/33/pdf' },
  payment: { amount: '55.00', change_amount: '45.00', intent: null },
  states: { money: 'settled', document: 'paid', eet: 'pending' },
  public_receipt_url: null,
}

describe('Offline POS sales', () => {
  it('moves a cash cart into the durable outbox and keeps the accepted payment and existing saved carts', () => {
    const desk = { ...emptyDesk(), lines: [line], parked: [{ id: 'later', lines: [line] }] }
    const saved = queueCashSale(desk, 'offline-1', body)!
    expect(saved.lines).toEqual([])
    expect(saved.parked).toEqual(desk.parked)
    expect(saved.outbox?.[0]).toEqual({ id: 'offline-1', key: 'offline-1', queuedAt: body.received_at, body })
    expect(desk.lines).toHaveLength(1)
  })

  it('refuses other channels, a cash sale lacking its station, and a pending online checkout', () => {
    const desk = { ...emptyDesk(), lines: [line] }
    expect(queueCashSale(desk, 'card', { ...body, channel: 'card_terminal' })).toBeNull()
    expect(queueCashSale(desk, 'consumer', { ...body, consumer_sale: true })).toBeNull()
    expect(queueCashSale(desk, 'missing-device', { ...body, device_id: undefined })).toBeNull()
    expect(queueCashSale({ ...desk, pending: { key: 'online', body } }, 'pending', body)).toBeNull()
  })

  it('preserves a payment to resolve and ignores an outdated response for a superseded request', () => {
    const desk = queueCashSale({ ...emptyDesk(), lines: [line] }, 'offline-1', body)!
    const sale = desk.outbox![0]!
    const pending = { ...paid, invoice: null, document_issue: { code: 'period_closed', message: 'Období je uzavřené.' } }
    const unresolved = recordQueuedReceipt(desk, sale, pending)
    expect(unresolved.outbox?.[0]?.receipt).toEqual(pending)
    expect(unresolved.recent).toEqual([])
    expect(recordQueuedReceipt(unresolved, { ...sale, key: 'previous-attempt' }, paid)).toBe(unresolved)
    const result = recordQueuedReceipt(unresolved, sale, paid)
    expect(result.outbox).toEqual([])
    expect(result.recent).toEqual([paid])
  })
})
