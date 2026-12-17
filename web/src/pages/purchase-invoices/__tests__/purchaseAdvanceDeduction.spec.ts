import { describe, expect, it } from 'vitest'
import type { PurchaseAdvanceDeduction } from '@/api/purchaseInvoices'
import {
  cachedLinesCover, deductionAmountValid, deductionExceedsInvoice, deductionExhausted, deductsByLines, defaultDeductionAmount,
  partialDeduction,
} from '../purchaseAdvanceDeduction'

// Postupné odečítání zálohy s DDKP víc konečnými fakturami: výchozí částka je zbytek
// zálohy nejvýš do částky faktury, víc než zbytek nejde, vyčerpaná záloha se nenabízí.

function info(overrides: Partial<PurchaseAdvanceDeduction> = {}): PurchaseAdvanceDeduction {
  return {
    advance_id: 7,
    opening_balance: false,
    opening_reason: null,
    tax_document: true,
    total: 100000,
    drawn: 0,
    remaining: 100000,
    amount: 100000,
    lines: [{ tax_document_id: 8, tax_document_number: 'DD-1', vat_rate_id: 1, vat_rate: 21, vat_classification_code: null, base: -82644.63, vat: -17355.37, gross: -100000 }],
    ...overrides,
  }
}

describe('purchaseAdvanceDeduction', () => {
  it('výchozí částka je zbytek zálohy, nejvýš částka faktury', () => {
    expect(defaultDeductionAmount(info(), 20000)).toBe(20000)
    expect(defaultDeductionAmount(info({ drawn: 95000, remaining: 5000 }), 20000)).toBe(5000)
    expect(defaultDeductionAmount(info(), -50)).toBe(0)
    expect(defaultDeductionAmount(info({ tax_document: false, lines: [] }), 20000)).toBe(0)
  })

  it('víc než zbytek ani nulu odečíst nejde', () => {
    const i = info({ drawn: 80000, remaining: 20000 })
    expect(deductionAmountValid(i, 20000)).toBe(true)
    expect(deductionAmountValid(i, 20000.01)).toBe(true)
    expect(deductionAmountValid(i, 20000.02)).toBe(false)
    expect(deductionAmountValid(i, 0)).toBe(false)
    expect(deductionAmountValid(i, Number.NaN)).toBe(false)
  })

  it('část zálohy nad částku faktury nejde, celý zbytek (přeplatek) ano', () => {
    const i = info({ drawn: 5000, remaining: 95000 })
    expect(deductionExceedsInvoice(i, 4998.03, 3854.83)).toBe(true)
    expect(deductionExceedsInvoice(i, 3854.83, 3854.83)).toBe(false)
    expect(deductionExceedsInvoice(i, 95000, 3854.83)).toBe(false)
    expect(deductionExceedsInvoice(info({ tax_document: false, lines: [] }), 5000, 100)).toBe(false)
  })

  it('řádky za celý zbytek se použijí jen pro celý zbytek, jinak je spočítá server', () => {
    expect(cachedLinesCover(info(), 100000)).toBe(true)
    expect(cachedLinesCover(info(), 20000)).toBe(false)
    expect(cachedLinesCover(info({ tax_document: false, opening_balance: true }), 100000)).toBe(true)
    expect(cachedLinesCover(info({ tax_document: false, opening_balance: true }), 40000)).toBe(false)
  })

  it('záloha z počátečních stavů se odečítá po částech jako záloha s DDKP', () => {
    const opening = info({ tax_document: false, opening_balance: true, opening_reason: 'before_accounting_start', drawn: 48400, remaining: 72600 })
    expect(partialDeduction(opening)).toBe(true)
    expect(deductsByLines(opening)).toBe(true)
    expect(defaultDeductionAmount(opening, 242000)).toBe(72600)
    expect(deductionAmountValid(opening, 72600.02)).toBe(false)
    expect(deductionExhausted(info({ tax_document: false, opening_balance: true, remaining: 0, lines: [] }))).toBe(true)
  })

  it('vyúčtování s přeplatkem: výchozí je celý zbytek a odpočet smí převýšit fakturu', () => {
    const i = info({ drawn: 5000, remaining: 95000 })
    expect(defaultDeductionAmount(i, 3854.83, true)).toBe(95000)
    expect(deductionExceedsInvoice(i, 4998.03, 3854.83, true)).toBe(false)
    expect(deductionExceedsInvoice(i, 4998.03, -500, true)).toBe(false)
    expect(deductionExceedsInvoice(i, 4998.03, -500)).toBe(true)
  })

  it('vyčerpaná záloha s DDKP se pozná, záloha bez DDKP se odečítá v hlavičce', () => {
    expect(deductionExhausted(info({ drawn: 100000, remaining: 0, amount: 0, lines: [] }))).toBe(true)
    expect(deductsByLines(info({ drawn: 100000, remaining: 0, amount: 0, lines: [] }))).toBe(true)
    expect(deductsByLines(info({ tax_document: false, total: 0, remaining: 0, amount: 0, lines: [] }))).toBe(false)
    expect(deductionExhausted(info({ tax_document: false, total: 0, remaining: 0, amount: 0, lines: [] }))).toBe(false)
  })
})
