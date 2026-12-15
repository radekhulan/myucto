import { describe, expect, it } from 'vitest'
import type { PosLine } from './posModel'
import { displayLines, matchesPosDisplayHandshake, posDisplayMessages, posDisplayNonce, readPosDisplaySnapshot } from './posCustomerDisplayProtocol'

const nonce = '8be63362-2cb1-47d0-8090-a17b5d709fa2'

function cartLine(sourceKey: string, description: string, quantity = 1): PosLine {
  return {
    key: 'cart-row',
    sourceKey,
    description,
    code: 'INTERNAL-CODE',
    unit: 'ks',
    unitCents: 2_500,
    vatRate: 21,
    quantity,
  }
}

describe('POS customer display', () => {
  it('accepts a binding only from the associated same-origin window', () => {
    const opener = {} as Window
    const origin = 'https://ucto.local'
    const ready = { origin, source: opener, data: { type: posDisplayMessages.ready, nonce, kind: 'customer' } } as MessageEvent

    expect(posDisplayNonce('#' + nonce)).toBe(nonce)
    expect(posDisplayNonce('#token=another')).toBeNull()
    expect(matchesPosDisplayHandshake(ready, opener, origin, posDisplayMessages.ready, nonce, 'customer')).toBe(true)
    expect(matchesPosDisplayHandshake(ready, opener, origin, posDisplayMessages.ready, nonce, 'pickup')).toBe(false)
    expect(matchesPosDisplayHandshake(ready, null, origin, posDisplayMessages.ready, nonce, 'customer')).toBe(false)
    expect(matchesPosDisplayHandshake(ready, {} as Window, origin, posDisplayMessages.ready, nonce, 'customer')).toBe(false)
    expect(matchesPosDisplayHandshake(ready, opener, 'https://wrong-origin.invalid', posDisplayMessages.ready, nonce, 'customer')).toBe(false)
    expect(matchesPosDisplayHandshake(ready, opener, origin, posDisplayMessages.connect, nonce, 'customer')).toBe(false)
    expect(matchesPosDisplayHandshake(ready, opener, origin, posDisplayMessages.ready, 'different-binding', 'customer')).toBe(false)
  })

  it('publishes prices and catalog names without passing through operator descriptions or internal fields', () => {
    expect(displayLines([
      cartLine('stock:42', 'Espresso', 2),
      cartLine('price:5', 'Čaj', 0.5),
      cartLine('variable-price-operator-name', 'Write-in customer name'),
    ], 'Volná položka')).toEqual([
      { label: 'Espresso', quantity: 2, totalCents: 5_000 },
      { label: 'Čaj', quantity: 0.5, totalCents: 1_250 },
      { label: 'Volná položka', quantity: 1, totalCents: 2_500 },
    ])
  })

  it('ignores malformed snapshots on the display channel', () => {
    const snapshot = { phase: 'payment', totalCents: 2_500, lines: [{ label: 'Espresso', quantity: 1, totalCents: 2_500 }] }
    expect(readPosDisplaySnapshot(snapshot)).toEqual(snapshot)
    for (const invalid of [
      undefined,
      { ...snapshot, phase: 'refund' },
      { ...snapshot, totalCents: -1 },
      { ...snapshot, lines: [null] },
      { ...snapshot, lines: new Array(201).fill(snapshot.lines[0]) },
      { ...snapshot, lines: [{ label: 'Espresso', quantity: Infinity, totalCents: 2_500 }] },
    ]) {
      expect(readPosDisplaySnapshot(invalid)).toBeNull()
    }
  })
})
