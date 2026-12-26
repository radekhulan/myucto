import { describe, expect, it } from 'vitest'
import { eetActiveOn, remotePaymentContext } from '@/pages/invoices/invoiceBulkMarkPaid'

describe('okolnosti úhrady podle formy na faktuře', () => {
  it.each([
    ['bank_transfer', 'bank_transfer'],
    ['direct_debit', 'bank_transfer'],
    ['card_online', 'card_online'],
    ['cash_on_delivery', 'cash_on_delivery'],
  ] as const)('forma %s se dá potvrdit jako platba na dálku', (method, channel) => {
    expect(remotePaymentContext(method)).toEqual({ channel, contact_context: 'remote' })
  })

  it.each(['cash', 'card', 'offset', 'other', null, undefined] as const)('forma %s se hromadně potvrdit nedá', method => {
    expect(remotePaymentContext(method)).toBeNull()
  })
})

describe('eviduje firma tržby k danému dni', () => {
  const caps = { enabled: true, regime: 'standard' as const, active_from: '2027-01-01' }

  it('až ode dne zahájení evidence', () => {
    expect(eetActiveOn(caps, '2026-12-31')).toBe(false)
    expect(eetActiveOn(caps, '2027-01-01')).toBe(true)
    const ended = { ...caps, active_to: '2027-01-31' }
    expect(eetActiveOn(ended, '2027-01-31')).toBe(true)
    expect(eetActiveOn(ended, '2027-02-01')).toBe(false)
    expect(eetActiveOn({ ...caps, active_from: null }, '2026-12-31')).toBe(true)
  })

  it('ne bez načtených možností, s vypnutou evidencí ani ve vyňatém režimu', () => {
    expect(eetActiveOn(null, '2027-01-01')).toBe(false)
    expect(eetActiveOn({ ...caps, enabled: false }, '2027-01-01')).toBe(false)
    expect(eetActiveOn({ ...caps, regime: 'exempt' }, '2027-01-01')).toBe(false)
    expect(eetActiveOn({ ...caps, regime: 'eet_off' }, '2027-01-01')).toBe(false)
  })
})
