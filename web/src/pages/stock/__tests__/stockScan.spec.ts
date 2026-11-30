import { describe, expect, it } from 'vitest'
import type { StockItemSearchResult } from '@/api/stock'
import {
  parseScanInput, scannedBaseQty, scanTarget, stepQty, formatQty, matchLocation, addTrackingScan,
  receiptLineStatus, receiptScanTarget, receiptScanCandidates, countScanTarget, addCountedQty,
} from '../stockScan'

const item = (over: Partial<StockItemSearchResult> = {}): StockItemSearchResult => ({
  id: 7, sku: 'A', name: 'Router', unit: 'ks', vat_rate_id: null, sale_price_without_vat: null, ...over,
} as StockItemSearchResult)

const line = (stock_item_id: number | null, over: Record<string, unknown> = {}) => ({
  stock_item_id, qty: '1', tracking_mode: 'none', purchase_invoice_item_id: null, ...over,
})

describe('parseScanInput', () => {
  it('reads plain code from scanner', () => {
    expect(parseScanInput(' 8599000000003 ')).toEqual({ code: '8599000000003', multiplier: 1 })
  })
  it('reads multiplier prefix', () => {
    expect(parseScanInput('3*8599000000001')).toEqual({ code: '8599000000001', multiplier: 3 })
    expect(parseScanInput('2,5x ABC-1')).toEqual({ code: 'ABC-1', multiplier: 2.5 })
  })
  it('keeps code containing star when prefix is not a number', () => {
    expect(parseScanInput('AB*12')).toEqual({ code: 'AB*12', multiplier: 1 })
  })
  it('ignores empty input', () => {
    expect(parseScanInput('   ')).toBeNull()
  })
})

describe('scannedBaseQty', () => {
  it('uses packaging ratio for packaging EAN', () => {
    const carton = item({ matched_unit: 'KT', units: [{ unit_code: 'KT', name: 'Karton', factor: '12', numerator: 12, denominator: 1, ean: '1' }] })
    expect(scannedBaseQty(carton, 2)).toBe(24)
  })
  it('counts base unit without packaging', () => {
    expect(scannedBaseQty(item(), 3)).toBe(3)
  })
})

describe('scanTarget', () => {
  it('merges repeated scan into the same untracked line', () => {
    expect(scanTarget([line(7), line(null)], 7, 'none')).toEqual({ kind: 'merge', index: 0 })
  })
  it('fills blank line, then appends', () => {
    expect(scanTarget([line(3), line(null)], 7, 'none')).toEqual({ kind: 'fill', index: 1 })
    expect(scanTarget([line(3)], 7, 'none')).toEqual({ kind: 'append', index: 1 })
  })
  it('never merges serial or lot tracked items nor purchase invoice lines', () => {
    expect(scanTarget([line(7, { tracking_mode: 'serial' })], 7, 'serial')).toEqual({ kind: 'append', index: 1 })
    expect(scanTarget([line(7, { purchase_invoice_item_id: 4 })], 7, 'none')).toEqual({ kind: 'append', index: 1 })
  })
})

describe('receipt from purchase order', () => {
  const pol = (stock_item_id: number | null, quantity: string, remaining: string) => ({ stock_item_id, quantity, remaining })

  it('rates line status against remaining quantity', () => {
    expect(receiptLineStatus(pol(7, '0', '3'))).toBe('missing')
    expect(receiptLineStatus(pol(7, '3', '3'))).toBe('complete')
    expect(receiptLineStatus(pol(7, '0', '0'))).toBe('complete')
    expect(receiptLineStatus(pol(7, '3.001', '3'))).toBe('over')
  })

  it('fills the first line of the item that is not fully received', () => {
    const lines = [pol(3, '0', '1'), pol(7, '2', '2'), pol(7, '0', '5')]
    expect(receiptScanTarget(lines, 7)).toBe(2)
  })

  it('falls back to the first line of the item when all are full, -1 outside the order', () => {
    const lines = [pol(7, '2', '2'), pol(7, '5', '5')]
    expect(receiptScanTarget(lines, 7)).toBe(0)
    expect(receiptScanTarget(lines, 9)).toBe(-1)
  })

  it('adds packaging scan in base unit of the order line', () => {
    const lines = [pol(7, '0', '24')]
    const carton = item({ matched_unit: 'KT', units: [{ unit_code: 'KT', name: 'Karton', factor: '12', numerator: 12, denominator: 1, ean: '1' }] })
    const idx = receiptScanTarget(lines, carton.id)
    lines[idx].quantity = formatQty(Number(lines[idx].quantity) + scannedBaseQty(carton, 2))
    expect(lines[idx].quantity).toBe('24')
    expect(receiptLineStatus(lines[idx])).toBe('complete')
  })

  it('keeps only scanned items that are in the order', () => {
    const lines = [pol(7, '0', '1'), pol(null, '0', '1')]
    expect(receiptScanCandidates(lines, [item({ id: 7 }), item({ id: 8 })]).map(i => i.id)).toEqual([7])
  })
})

describe('countScanTarget', () => {
  const take = (stock_item_id: number, counted_qty: string | null = null) => ({ stock_item_id, counted_qty })
  it('finds the single line of the scanned item', () => {
    expect(countScanTarget([take(3), take(7, '2')], 7)).toEqual({ kind: 'found', index: 1 })
  })
  it('reports item missing from the take', () => {
    expect(countScanTarget([take(3)], 7)).toEqual({ kind: 'missing' })
    expect(countScanTarget([], 7)).toEqual({ kind: 'missing' })
  })
  it('refuses to guess between lot or serial lines of one item', () => {
    expect(countScanTarget([take(7), take(3), take(7)], 7)).toEqual({ kind: 'ambiguous' })
  })
})

describe('addCountedQty', () => {
  it('adds scan to counted quantity, blank counts as zero', () => {
    expect(addCountedQty(null, 1)).toBe('1')
    expect(addCountedQty('', 2)).toBe('2')
    expect(addCountedQty('4.000', 1)).toBe('5')
    expect(addCountedQty(1.5, 0.25)).toBe('1.75')
    expect(addCountedQty('x', 3)).toBe('3')
  })
})

describe('stepQty', () => {
  it('steps and stops at zero', () => {
    expect(stepQty('2', 1)).toBe('3')
    expect(stepQty('0.5', -1)).toBe('0')
    expect(stepQty('', 1)).toBe('1')
    expect(formatQty(1.2000001)).toBe('1.2')
  })
})

describe('matchLocation', () => {
  const locations = [
    { id: 1, warehouse_id: 10, code: 'A-01', is_active: true },
    { id: 2, warehouse_id: 20, code: 'A-01', is_active: true },
    { id: 3, warehouse_id: 10, code: 'OLD', is_active: false },
  ]
  it('matches active location of document warehouse case-insensitively', () => {
    expect(matchLocation(locations, 'a-01', [10])?.id).toBe(1)
    expect(matchLocation(locations, 'A-01', [20])?.id).toBe(2)
    expect(matchLocation(locations, 'OLD', [10])).toBeNull()
    expect(matchLocation(locations, 'A-01', [30])).toBeNull()
  })
})

describe('scanTarget with locations', () => {
  it('merges only the line on the same scanned location', () => {
    const lines = [line(7, { location_id: 1 }), line(7, { location_id: 2 })]
    expect(scanTarget(lines, 7, 'none', { from: 2, to: null })).toEqual({ kind: 'merge', index: 1 })
    expect(scanTarget(lines, 7, 'none', { from: null, to: null })).toEqual({ kind: 'append', index: 2 })
  })
  it('merges scanned serial into the tracked line of the item', () => {
    expect(scanTarget([line(7, { tracking_mode: 'serial' })], 7, 'serial', { from: null, to: null }, true)).toEqual({ kind: 'merge', index: 0 })
  })
})

describe('addTrackingScan', () => {
  const none = { from: null, to: null }
  it('adds serial once and counts pieces', () => {
    const allocations: Array<Record<string, any>> = []
    const serial = { tracking_type: 'serial' as const, serial_number: 'SN-1', lot_code: null, expires_on: null }
    expect(addTrackingScan(allocations as any, serial, 1, none)).toEqual({ result: 'added', total: '1' })
    expect(addTrackingScan(allocations as any, { ...serial, serial_number: 'sn-1' }, 1, none)).toEqual({ result: 'duplicate', total: '1' })
    expect(addTrackingScan(allocations as any, { ...serial, serial_number: 'SN-2' }, 1, none).total).toBe('2')
  })
  it('sums the same lot and fills lot of an unassigned allocation', () => {
    const lot = { tracking_type: 'lot' as const, serial_number: null, lot_code: 'L1', expires_on: '2027-01-31' }
    const allocations: Array<Record<string, any>> = [{ quantity: '4', lot_code: null }]
    expect(addTrackingScan(allocations as any, lot, 1, none)).toEqual({ result: 'added', total: '4' })
    expect(allocations[0]).toMatchObject({ lot_code: 'L1', expires_on: '2027-01-31' })
    expect(addTrackingScan(allocations as any, lot, 2, none)).toEqual({ result: 'merged', total: '6' })
    expect(addTrackingScan(allocations as any, { ...lot, lot_code: 'L2' }, 1, none).total).toBe('7')
  })
})
