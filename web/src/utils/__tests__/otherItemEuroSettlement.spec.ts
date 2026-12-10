import { describe, expect, it } from 'vitest'
import { evaluateEuroSettlement, seedFromCandidate, settlementRow, type EuroSettlementSeed } from '../otherItemEuroSettlement'
import type { MatchCandidate } from '@/api/bank'

const seed = (itemId: number, payable: number, extra: Partial<EuroSettlementSeed> = {}): EuroSettlementSeed =>
  ({ itemId, label: `OP-${itemId}`, payable, requiresComponents: false, allowsComponents: true, ...extra })

describe('rozdělení pohybu mezi EUR položky', () => {
  it('eurový pohyb celý jedné položce pošle bez částky, víc položkám s částkou každé', () => {
    const single = evaluateEuroSettlement([settlementRow(seed(1, 100), 100)], -100, 'EUR')
    expect(single).toMatchObject({ valid: true, payload: undefined, unallocatedEur: 0, impliedRate: null })

    const rows = [settlementRow(seed(1, 100), 130), settlementRow(seed(2, 30), 30)]
    expect(rows.map(row => row.amount)).toEqual([100, 30])
    const split = evaluateEuroSettlement(rows, -130, 'EUR')
    expect(split.valid).toBe(true)
    expect(split.payload).toEqual({ foreign_amount: 100, items: [{ other_item_id: 2, foreign_amount: 30 }] })
  })

  it('eurový pohyb musí jít celý, jinak hlásí, kolik zbývá rozdělit', () => {
    const rows = [settlementRow(seed(1, 100), 130), settlementRow(seed(2, 20), 30)]
    const result = evaluateEuroSettlement(rows, -130, 'EUR')
    expect(result).toMatchObject({ valid: false, payload: undefined, unallocatedEur: 10 })
  })

  it('korunový pohyb chce částku v EUR i u jediné položky a spočítá kurz banky', () => {
    const row = settlementRow(seed(1, 100), null)
    expect(row.amount).toBe(100)
    row.amount = 50
    const result = evaluateEuroSettlement([row], -1310, 'CZK')
    expect(result).toMatchObject({ valid: true, payload: { foreign_amount: 50 }, impliedRate: 26.2, unallocatedEur: null })
  })

  it('částka nad zbytek položky nebo mimo centy neprojde, složky ano včetně úroku', () => {
    const over = settlementRow(seed(1, 100), null)
    over.amount = 120
    expect(evaluateEuroSettlement([over], -3000, 'CZK').rowErrors).toEqual(['amount_over_remaining'])
    over.amount = 10.005
    expect(evaluateEuroSettlement([over], -3000, 'CZK').rowErrors).toEqual(['amount_invalid'])

    const loan = settlementRow(seed(1, 100, { requiresComponents: true }), 120)
    expect(loan.split).toBe(true)
    loan.components = { principal_amount: 100, interest_amount: 19, fee_amount: 1 }
    const result = evaluateEuroSettlement([loan], -120, 'EUR')
    expect(result.valid).toBe(true)
    expect(result.payload).toEqual({ principal_amount: 100, interest_amount: 19, fee_amount: 1 })
    loan.components = { principal_amount: 101, interest_amount: 18, fee_amount: 1 }
    expect(evaluateEuroSettlement([loan], -120, 'EUR').rowErrors).toEqual(['components_invalid'])
  })

  it('položka se splátkovým kalendářem složky nepřijme', () => {
    const row = settlementRow(seed(1, 100, { allowsComponents: false }), 100)
    row.split = true
    row.components = { principal_amount: 100, interest_amount: 0, fee_amount: 0 }
    expect(evaluateEuroSettlement([row], -100, 'EUR').rowErrors).toEqual(['components_invalid'])
  })

  it('kandidáta z dialogu banky převezme se zbytkem a povolenými složkami', () => {
    const candidate = { type: 'other_item', id: 7, ref: null, amount: 55.5, currency: 'EUR',
      requires_payment_components: false, allows_payment_components: true, requires_foreign_amount: true } as unknown as MatchCandidate
    expect(seedFromCandidate(candidate)).toEqual({ itemId: 7, label: '#7', payable: 55.5, requiresComponents: false, allowsComponents: true })
  })
})
