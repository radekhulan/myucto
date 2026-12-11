import { describe, expect, it } from 'vitest'
import type { AdvanceVsPreviewRow } from '@/api/invoices'
import { ADVANCE_VS_CHUNK, chunkIds, mergeRows, summarizeRows } from '../advanceVsBulk'

const row = (id: number, over: Partial<AdvanceVsPreviewRow> = {}): AdvanceVsPreviewRow => ({
  invoice_id: id, varsymbol: null, status: 'draft', client_id: 1, client_name: 'Syntetický odběratel', currency: 'CZK',
  variable_symbol: '7700123', amount_to_pay: 100, advances: [{ id: 100 + id, varsymbol: null, issue_date: null, available: 150 }],
  advances_gross: 150, amount_to_pay_after: -50, overpayment: 50, replace_header_advance: false,
  ready: true, reason: null, message: null, other_clients: [], ...over,
})

describe('hromadné odečtení záloh podle VS po dávkách', () => {
  it('rozdělí výběr na dávky po 50 fakturách', () => {
    const ids = Array.from({ length: 120 }, (_, i) => i + 1)
    const chunks = chunkIds(ids)
    expect(ADVANCE_VS_CHUNK).toBe(50)
    expect(chunks.map(c => c.length)).toEqual([50, 50, 20])
    expect(chunks.flat()).toEqual(ids)
  })

  it('sloučí výsledky dávek a spočítá souhrn přes celý výběr', () => {
    const base = [row(1), row(2, { ready: false, reason: 'refund_not_allowed', advances: [] }), row(3, { overpayment: 0 })]
    const merged = mergeRows(base, [row(3, { overpayment: 0, applied: true }), row(1, { applied: true })])
    expect(merged.map(r => r.invoice_id)).toEqual([1, 2, 3])
    expect(summarizeRows(merged)).toEqual({ invoices: 3, ready: 2, applied: 2, skipped: 1, advances: 2, advances_gross: 300, overpayments: 1 })
  })
})
