import { describe, expect, it } from 'vitest'
import type { AccountType, NormalSide } from '@/api/accounting'
import { fitsOtherItemSide } from '../otherItemKind'

/** Stejná matice jako backendový `OtherItemBalanceAccountTest`. */
const CASES: Array<[AccountType, NormalSide | null, 'receivable' | 'payable', boolean]> = [
  ['asset', 'debit', 'receivable', true],
  ['asset', 'debit', 'payable', false],
  ['liability', 'credit', 'payable', true],
  ['liability', 'credit', 'receivable', false],
  ['liability', null, 'receivable', true],
  ['liability', null, 'payable', true],
  ['asset', null, 'payable', true],
  ['asset', null, 'receivable', true],
  ['asset', 'credit', 'receivable', true],
  ['revenue', null, 'receivable', false],
  ['equity', null, 'payable', false],
]

describe('fitsOtherItemSide', () => {
  it.each(CASES)('%s / %s na straně %s → %s', (accountType, normalSide, side, expected) => {
    expect(fitsOtherItemSide({ account_type: accountType, normal_side: normalSide }, side)).toBe(expected)
  })
})
