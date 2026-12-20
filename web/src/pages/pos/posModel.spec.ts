import { describe, expect, it } from 'vitest'
import { amountDue, cateringBasicRateHint, grossUnitCents, lineCents, moneyInput, saleRequest, storeUnitPrice } from './posModel'

describe('částka na dotykové pokladně', () => {
  it('přepočte netto ceník na hrubou cenu a u desetinného množství zaokrouhlí celý řádek', () => {
    expect(grossUnitCents(10, 21, false)).toBe(1210)
    expect(grossUnitCents(10, 21, true)).toBe(1000)
    expect(lineCents({ unitCents: 106, quantity: 0.125 })).toBe(13)
  })

  it('platbu zaokrouhlí podle účtování firmy a typu platby', () => {
    expect(amountDue(14950, 'cash')).toBe(15000)
    expect(amountDue(14950, 'card_terminal')).toBe(14950)
    expect(amountDue(14950, 'card_terminal', 'whole_czk')).toBe(14950)
    expect(amountDue(14950, 'card_terminal', 'whole_czk_card')).toBe(15000)
    expect(amountDue(14950, 'qr_in_person', 'whole_czk')).toBe(15000)
    expect(amountDue(14950, 'cash', 'none')).toBe(14950)
  })

  it('ověří zadání peněz s českou čárkou a odmítne nepřesné nebo záporné hodnoty', () => {
    expect(moneyInput('300,09')).toBe(30009)
    expect(moneyInput('300.1')).toBe(30010)
    expect(moneyInput('300.001')).toBeNull()
    expect(moneyInput('-100')).toBeNull()
    expect(moneyInput('100Kč')).toBeNull()
  })
})

describe('předání prodeje MyÚčtu', () => {
  const lines = [{ key: 'cart-row', sourceKey: 'stock:12', description: 'Testovací položka',
    code: 'TEST', unit: 'ks', unitCents: 1550, vatRate: 21, stockId: 12, quantity: 1 }]
  const options = { amount: 1600, received: 2000, deviceId: 2, registerId: 3, receivedAt: '2026-12-15T10:00:00Z' }

  it('oddělí částku prodeje od přijaté bankovky a uchová okamžik platby', () => {
    const body = saleRequest(lines, { ...options, channel: 'cash' })
    expect(body).toMatchObject({ cash_register_id: 3, device_id: 2, payment_received: true,
      received_amount: '20.00', confirmed_amount: '16.00', received_at: options.receivedAt })
    expect(body.items[0]).toMatchObject({ stock_item_id: 12, unit_price: '15.50', prices_include_vat: true })
  })

  it('odesílá přesnou cenu za gram, zaokrouhluje až částku řádku', () => {
    const row = { ...lines[0]!, unit: 'g', quantity: 375, ...storeUnitPrice('0.145') }
    expect(lineCents(row)).toBe(5438)
    const body = saleRequest([row], { ...options, channel: 'card_terminal', amount: lineCents(row) })
    expect(body.items[0]).toMatchObject({ unit: 'g', quantity: '375', unit_price: '0.145' })
    expect(body.confirmed_amount).toBe('54.38')
    expect(lineCents({ ...row, quantity: 500 })).toBe(7250)
    expect(lineCents({ ...row, ...storeUnitPrice('0.001234'), quantity: 375 })).toBe(46)
  })

  it('vytvoření QR záměru nikdy nevydává za potvrzenou platbu', () => {
    const body = saleRequest(lines, { ...options, channel: 'qr_in_person' })
    expect(body).not.toHaveProperty('payment_received')
    expect(body).not.toHaveProperty('confirmed_amount')
    expect(body).not.toHaveProperty('received_amount')
    expect(body).not.toHaveProperty('cash_register_id')
  })
})

describe('sazba u nealkoholických nápojů ve stravovací službě od 2027', () => {
  const items = [{ vat_rate: '12' }, { vat_rate: '21.00' }]
  it('upozorní jen u účtu na místě s položkou 21 % od 1. 1. 2027', () => {
    expect(cateringBasicRateHint({ order_mode: 'here', items }, '2027-01-01')).toBe(true)
    expect(cateringBasicRateHint({ order_mode: 'here', items }, '2026-12-31')).toBe(false)
    expect(cateringBasicRateHint({ order_mode: 'takeaway', items }, '2027-03-01')).toBe(false)
    expect(cateringBasicRateHint({ order_mode: 'here', items: [{ vat_rate: 12 }] }, '2027-03-01')).toBe(false)
  })
})
