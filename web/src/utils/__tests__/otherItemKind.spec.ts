import { describe, expect, it } from 'vitest'
import type { AccountType, NormalSide } from '@/api/accounting'
import { fitsOtherItemSide } from '../otherItemKind'

/** Stejná matice jako backendový `OtherItemBalanceAccountTest`. */
const CASES: Array<[string, AccountType, NormalSide | null, 'receivable' | 'payable', boolean]> = [
  ['378', 'asset', 'debit', 'receivable', true],
  ['378', 'asset', 'debit', 'payable', false],
  ['379', 'liability', 'credit', 'payable', true],
  ['379', 'liability', 'credit', 'receivable', false],
  ['346', 'liability', null, 'receivable', true],
  ['346.100', 'liability', null, 'receivable', true],
  ['346', 'liability', null, 'payable', true],
  ['336', 'liability', null, 'receivable', true],
  ['342', 'liability', null, 'receivable', true],
  ['348', 'liability', null, 'payable', true],
  ['348', 'liability', null, 'receivable', true],
  ['373', 'asset', null, 'payable', true],
  ['345', 'liability', null, 'receivable', true],
  ['395', 'asset', null, 'payable', false],
  ['395', 'asset', null, 'receivable', true],
  ['398', 'asset', null, 'payable', false],
  ['343.100', 'liability', null, 'receivable', false],
  ['343', 'liability', null, 'payable', true],
  ['341', 'liability', null, 'receivable', false],
  ['261', 'asset', null, 'payable', false],
  ['015', 'asset', null, 'payable', false],
  ['481', 'liability', null, 'receivable', false],
  ['391', 'asset', 'credit', 'receivable', true],
  ['691', 'revenue', null, 'receivable', false],
  ['932', 'equity', null, 'payable', false],
]

describe('fitsOtherItemSide', () => {
  it.each(CASES)('%s %s / %s na straně %s → %s', (code, accountType, normalSide, side, expected) => {
    expect(fitsOtherItemSide({ account_code: code, account_type: accountType, normal_side: normalSide }, side)).toBe(expected)
  })
})
