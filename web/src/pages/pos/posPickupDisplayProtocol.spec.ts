import { describe, expect, it } from 'vitest'
import { readPosPickupSnapshot } from './posPickupDisplayProtocol'

describe('pickup display', () => {
  it('only carries approved ticket numbers', () => {
    expect(readPosPickupSnapshot({
      available: true, waiting: [1, 2, 1], ready: [3, 2, 3], guest: 'Private', table: 'Private', price: 99,
    })).toEqual({ available: true, waiting: [1], ready: [3, 2] })
  })

  it('clears unavailable queues and rejects bad numbers', () => {
    expect(readPosPickupSnapshot({ available: false, waiting: [1], ready: [3] })).toEqual({
      available: false, waiting: [], ready: [],
    })
    for (const waiting of [[1.1], [0], ['2'], new Array(101).fill(1)]) {
      expect(readPosPickupSnapshot({ available: true, waiting, ready: [] })).toBeNull()
    }
  })
})
