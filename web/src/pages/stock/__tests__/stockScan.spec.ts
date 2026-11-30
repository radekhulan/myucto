import { describe, expect, it } from 'vitest'
import type { StockItemSearchResult } from '@/api/stock'
import { parseScanInput, scannedBaseQty, scanTarget, stepQty, formatQty } from '../stockScan'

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

describe('stepQty', () => {
  it('steps and stops at zero', () => {
    expect(stepQty('2', 1)).toBe('3')
    expect(stepQty('0.5', -1)).toBe('0')
    expect(stepQty('', 1)).toBe('1')
    expect(formatQty(1.2000001)).toBe('1.2')
  })
})
